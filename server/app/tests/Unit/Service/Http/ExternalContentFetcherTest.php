<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Http;

use App\Exception\UnsafeHttpRequestException;
use App\Service\Http\ExternalContentFetcher;
use App\Service\Http\FetchedDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * IP literals only (no DNS resolution needed). 93.184.215.14 is a public address.
 */
class ExternalContentFetcherTest extends TestCase
{
    private const string PUBLIC_URL = 'http://93.184.215.14/feed.xml';

    public function testFetch(): void
    {
        $fetcher = $this->createFetcher([
            new MockResponse('<rss/>', ['response_headers' => ['content-type' => 'Application/RSS+XML']]),
        ]);

        $document = $this->fetch($fetcher, self::PUBLIC_URL);

        static::assertSame('<rss/>', $document->content);
        static::assertSame('application/rss+xml', $document->contentType);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forbiddenUrlProvider(): iterable
    {
        yield 'file scheme' => ['file:///etc/passwd'];
        yield 'ftp scheme' => ['ftp://93.184.215.14/file'];
        yield 'gopher scheme' => ['gopher://93.184.215.14:70/_test'];
        yield 'no scheme' => ['//93.184.215.14/'];
        yield 'no host' => ['http:///etc/passwd'];
        yield 'credentials' => ['http://user:password@93.184.215.14/'];
    }

    #[DataProvider('forbiddenUrlProvider')]
    public function testForbiddenUrl(string $url): void
    {
        $fetcher = $this->createFetcher([]); // Any HTTP call would make the test fail.

        $this->expectException(UnsafeHttpRequestException::class);
        $this->fetch($fetcher, $url);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function privateNetworkUrlProvider(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1/'];
        yield 'loopback IPv6' => ['http://[::1]/'];
        yield 'private 10/8' => ['http://10.0.0.5/'];
        yield 'private 172.16/12 (Docker)' => ['http://172.18.0.2:3306/'];
        yield 'private 192.168/16' => ['https://192.168.1.1/admin'];
        yield 'link-local (cloud metadata)' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'unspecified' => ['http://0.0.0.0/'];
    }

    #[DataProvider('privateNetworkUrlProvider')]
    public function testPrivateNetworkIsBlocked(string $url): void
    {
        $fetcher = $this->createFetcher([]); // Any HTTP call would make the test fail.

        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessageMatches('~is blocked~');
        $this->fetch($fetcher, $url);
    }

    public function testRedirectToPrivateNetworkIsBlocked(): void
    {
        $requestedUrls = [];
        $fetcher = $this->createFetcher(function (string $method, string $url) use (&$requestedUrls): MockResponse {
            $requestedUrls[] = $url;

            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'http://169.254.169.254/latest/meta-data/']]);
        });

        try {
            $this->fetch($fetcher, self::PUBLIC_URL);
            static::fail('The redirect to a private network should have been blocked.');
        } catch (TransportExceptionInterface $exception) {
            static::assertStringContainsString('is blocked', $exception->getMessage());
        }

        static::assertSame([self::PUBLIC_URL], $requestedUrls);
    }

    public function testTooManyRedirects(): void
    {
        $fetcher = $this->createFetcher(fn (): MockResponse => new MockResponse('', [
            'http_code' => 302,
            'response_headers' => ['location' => self::PUBLIC_URL],
        ]));

        $this->expectException(RedirectionExceptionInterface::class);
        $this->fetch($fetcher, self::PUBLIC_URL, maxRedirects: 2);
    }

    public function testTooLargeWithContentLength(): void
    {
        $fetcher = $this->createFetcher([
            new MockResponse(str_repeat('a', 100), ['response_headers' => ['content-length' => '100']]),
        ]);

        $this->expectException(UnsafeHttpRequestException::class);
        $this->expectExceptionMessage('Response body exceeds the limit of 50 bytes.');
        $this->fetch($fetcher, self::PUBLIC_URL, maxBytes: 50);
    }

    public function testTooLargeWithoutContentLength(): void
    {
        // Streamed body (like chunked transfer encoding): no Content-Length header.
        $fetcher = $this->createFetcher([
            new MockResponse((static function (): \Generator {
                for ($i = 0; $i < 10; ++$i) {
                    yield str_repeat('a', 20);
                }
            })()),
        ]);

        $this->expectException(UnsafeHttpRequestException::class);
        $this->expectExceptionMessage('Response body exceeds the limit of 50 bytes.');
        $this->fetch($fetcher, self::PUBLIC_URL, maxBytes: 50);
    }

    /**
     * @param callable|list<MockResponse> $responses
     */
    private function createFetcher(callable|array $responses): ExternalContentFetcher
    {
        return new ExternalContentFetcher(new MockHttpClient($responses), true);
    }

    private function fetch(ExternalContentFetcher $fetcher, string $url, int $maxBytes = 1000, int $maxRedirects = 5): FetchedDocument
    {
        return $fetcher->fetch($url, [], $maxBytes, $maxRedirects, 5, 5);
    }
}
