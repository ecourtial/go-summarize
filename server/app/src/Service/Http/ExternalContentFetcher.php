<?php

declare(strict_types=1);

namespace App\Service\Http;

use App\Exception\UnsafeHttpRequestException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The only way to fetch third-party content (feeds, articles): their URLs come from feeds and API users, so they
 * must be considered hostile (SSRF).
 *
 * - Only http(s) URLs with a host and without credentials are accepted (checked again on the final URL).
 * - Private, loopback, link-local (cloud metadata) and reserved networks are blocked, for the initial request and
 *   for every redirect, using Symfony's NoPrivateNetworkHttpClient (DNS resolved and checked before connecting).
 *   Behind an outgoing HTTP proxy, the proxy resolves hosts itself and must enforce this on its own.
 * - Redirects are limited, and so is the duration of the request.
 * - The (decompressed) body is streamed and aborted as soon as it exceeds $maxBytes.
 */
final readonly class ExternalContentFetcher
{
    private const array ALLOWED_SCHEMES = ['http', 'https'];

    private HttpClientInterface $client;

    public function __construct(
        HttpClientInterface $httpClient,
        #[Autowire(param: 'app.http.block_private_networks')]
        bool $blockPrivateNetworks,
    ) {
        $this->client = true === $blockPrivateNetworks ? new NoPrivateNetworkHttpClient($httpClient) : $httpClient;
    }

    /**
     * @param array<string, string> $headers
     *
     * @throws UnsafeHttpRequestException|HttpClientExceptionInterface
     */
    public function fetch(
        string $url,
        array $headers,
        int $maxBytes,
        int $maxRedirects,
        float $timeout,
        float $maxDuration,
    ): FetchedDocument {
        self::assertAllowedUrl($url);

        $response = $this->client->request('GET', $url, [
            'headers' => $headers,
            'timeout' => $timeout,
            'max_duration' => $maxDuration,
            'max_redirects' => $maxRedirects,
            'buffer' => false,
        ]);

        try {
            $responseHeaders = $response->getHeaders(); // Throws on 3xx (too many redirects), 4xx and 5xx.

            $finalUrl = $response->getInfo('url');
            if (is_string($finalUrl)) {
                self::assertAllowedUrl($finalUrl);
            }

            $contentLength = $responseHeaders['content-length'][0] ?? null;
            if (null !== $contentLength && (int) $contentLength > $maxBytes) {
                throw self::tooLarge($maxBytes);
            }

            // Count the decoded bytes: a small compressed response may expand a lot.
            $content = '';
            foreach ($this->client->stream($response) as $chunk) {
                $content .= $chunk->getContent();
                if (strlen($content) > $maxBytes) {
                    throw self::tooLarge($maxBytes);
                }
            }

            return new FetchedDocument($content, strtolower($responseHeaders['content-type'][0] ?? ''));
        } catch (UnsafeHttpRequestException $exception) {
            $response->cancel();

            throw $exception;
        }
    }

    private static function assertAllowedUrl(string $url): void
    {
        $parts = parse_url($url);
        if (false === $parts
            || !in_array(strtolower($parts['scheme'] ?? ''), self::ALLOWED_SCHEMES, true)
            || '' === ($parts['host'] ?? '')
        ) {
            throw new UnsafeHttpRequestException(sprintf('URL "%s" is not allowed: only http(s) URLs with a host are accepted.', $url));
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeHttpRequestException('URLs containing credentials are not allowed.');
        }
    }

    private static function tooLarge(int $maxBytes): UnsafeHttpRequestException
    {
        return new UnsafeHttpRequestException(sprintf('Response body exceeds the limit of %d bytes.', $maxBytes));
    }
}
