<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\SessionExpiredException;
use App\Models\Page;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class BackendClient
{
    private const string PAGE_API_PATH = '/api/pages';

    /** At 5 items per server page: up to 20 pending pages looked at per call. */
    private const int MAX_PENDING_PAGES_SCANNED = 4;

    /** @var array<string, string> Feed IRI => feed name, cached for the request. */
    private array $feedNames = [];

    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $token,
    ) {}

    private function baseRequest(bool $patch = false): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->acceptJson()
            ->withHeaders([
                'Content-Type' => $patch === true ? 'application/merge-patch+json; charset=utf-8' : 'application/ld+json; charset=utf-8',
                'Accept' => 'application/ld+json',
            ]);
    }

    private function authedRequest(bool $patch = false): PendingRequest
    {
        if (! $this->token) {
            throw new \RuntimeException('No token set for authenticated request.');
        }

        return $this->baseRequest($patch)->withToken($this->token);
    }

    public function login(string $email, string $password): string
    {
        try {
            $resp = $this->baseRequest()->post(
                '/api/login',
                [
                    'email' => $email,
                    'password' => $password,
                ]
            );
        } catch (ConnectionException $e) {
            throw new \RuntimeException('Cannot reach server.');
        }

        $status = $resp->status();

        if ($status === 401) {
            throw new \RuntimeException('Invalid email or password.');
        }

        if ($status === 404) {
            throw new \RuntimeException('Login endpoint not found. Check server URL.');
        }

        if ($status >= 400 && $status < 500) {
            throw new \RuntimeException('Login failed (bad request).');
        }

        if ($status >= 500) {
            throw new \RuntimeException('Server error. Please try again later.');
        }

        $json = $resp->json();
        $token = $json['token'] ?? null;

        if (! is_string($token) || trim($token) === '') {
            throw new \RuntimeException('Login succeeded but no token was returned.');
        }

        return $token;
    }

    /**
     * Returns up to $limit pending pages, in the order the server returns them,
     * skipping the ids in $excludeIds (pages already on screen or whose new status
     * is still being sent: the server still sees them as PENDING).
     *
     * The server paginates (5 items per page), so several pages may be read when
     * many ids are excluded. Pages can shift between two reads (statuses change
     * meanwhile): results are de-duplicated, and an item skipped that way simply
     * shows up in a later call.
     *
     * @param  list<int>  $excludeIds
     * @return list<Page>
     */
    public function getPendingItems(int $limit, array $excludeIds = []): array
    {
        $excluded = array_fill_keys($excludeIds, true);
        $pages = [];

        for ($pageNumber = 1; $pageNumber <= self::MAX_PENDING_PAGES_SCANNED && count($pages) < $limit; $pageNumber++) {
            $resp = $this->authedRequest()->get(
                self::PAGE_API_PATH, [
                    'status' => 'PENDING',
                    'page' => $pageNumber,
                ]
            );

            $this->checkForSessionExpired($resp->status());
            $resp->throw();

            $json = $resp->json();
            $data = is_array($json) ? $json : [];
            $members = $data['member'] ?? [];

            if (is_array($members) === false || $members === []) {
                break;
            }

            foreach ($members as $item) {
                if (count($pages) >= $limit) {
                    break;
                }

                if (isset($excluded[$item['id']])) {
                    continue;
                }

                $excluded[$item['id']] = true;
                $pages[] = $this->toPage($item);
            }

            if (isset($data['view']['next']) === false) {
                break; // Last page.
            }
        }

        return $pages;
    }

    /** @param array<string, mixed> $item A page as returned by the API. */
    private function toPage(array $item): Page
    {
        return new Page(
            $item['id'],
            $item['url'],
            $this->getFeedName($item['feed']),
            $item['title'],
            $item['description'],
            new \DateTime($item['publishedAt']),
        );
    }

    public function updatePageStatus(string $id, string $status): void
    {
        $resp = $this->authedRequest(true)->patch(
            self::PAGE_API_PATH."/$id",
            ['status' => $status]
        );

        $this->checkForSessionExpired($resp->status());
        $resp->throw();
    }

    private function getFeedName(string $feedUri): string
    {
        // Both displayed pages often come from the same feed: fetch its name once.
        return $this->feedNames[$feedUri] ??= $this->fetchFeedName($feedUri);
    }

    private function fetchFeedName(string $feedUri): string
    {
        $resp = $this->authedRequest()->get($feedUri);
        $this->checkForSessionExpired($resp->status());
        $resp->throw();

        $json = $resp->json();
        $data = is_array($json) ? $json : [];
        $feedNameKey = 'name';

        return array_key_exists($feedNameKey, $data) ? $data[$feedNameKey] : 'Unknown feed';
    }

    private function checkForSessionExpired(int $httpStatusCode): void
    {
        if ($httpStatusCode === 401) {
            throw new SessionExpiredException;
        }
    }
}
