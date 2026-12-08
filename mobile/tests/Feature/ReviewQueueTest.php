<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The JSON endpoints used by the review screen queue (background actions + refill).
 * The backend is faked with Http::fake(); no real server is needed.
 */
class ReviewQueueTest extends TestCase
{
    private const string BACKEND = 'https://backend.test';

    protected function setUp(): void
    {
        parent::setUp();

        // Logged-in user, without touching the auth file on disk.
        $this->app->instance(AuthStore::class, new class extends AuthStore
        {
            public function isLoggedIn(): bool
            {
                return true;
            }

            public function getServerUrl(): ?string
            {
                return 'https://backend.test';
            }

            public function getToken(): ?string
            {
                return 'tk_test';
            }
        });
    }

    /**
     * Fakes GET /api/pages?status=PENDING&page=N with the given pages of ids
     * (5 per page on the real server), the feed and the PATCH endpoint.
     *
     * @param  list<list<int>>  $pendingIdsPerPage
     */
    private function fakeBackend(array $pendingIdsPerPage, int $patchStatus = 200): void
    {
        Http::fake(function (Request $request) use ($pendingIdsPerPage, $patchStatus) {
            $url = parse_url($request->url());

            if ($request->method() === 'PATCH') {
                return Http::response([], $patchStatus);
            }

            if ($url['path'] === '/api/feeds/1') {
                return Http::response(['name' => 'My feed']);
            }

            parse_str($url['query'] ?? '', $query);
            $pageNumber = (int) ($query['page'] ?? 1);
            $ids = $pendingIdsPerPage[$pageNumber - 1] ?? [];

            $body = ['member' => array_map(fn (int $id) => [
                'id' => $id,
                'url' => "https://example.test/$id",
                'feed' => '/api/feeds/1',
                'title' => "Title $id",
                'description' => "Description $id",
                'publishedAt' => '2026-01-01T00:00:00+00:00',
            ], $ids)];

            if ($pageNumber < count($pendingIdsPerPage)) {
                $body['view'] = ['next' => '/api/pages?status=PENDING&page='.($pageNumber + 1)];
            }

            return Http::response($body);
        });
    }

    public function test_review_screen_shows_three_cards(): void
    {
        $this->fakeBackend([[1, 2, 3, 4, 5]]);

        $response = $this->get('/review');

        $response->assertOk();
        $response->assertSee('data-page-id="1"', false);
        $response->assertSee('data-page-id="3"', false);
        $response->assertDontSee('data-page-id="4"', false);
        $response->assertSee('const MAX_CARDS = 3;', false);
    }

    public function test_cards_endpoint_skips_excluded_ids(): void
    {
        $this->fakeBackend([[1, 2, 3, 4, 5]]);

        $response = $this->getJson('/review/cards?limit=2&exclude[]=1&exclude[]=2');

        $response->assertOk();
        $html = $response->json('html');
        $this->assertStringContainsString('data-page-id="3"', $html);
        $this->assertStringContainsString('data-page-id="4"', $html);
        $this->assertStringNotContainsString('data-page-id="1"', $html);
        $this->assertStringNotContainsString('data-page-id="5"', $html);
    }

    public function test_cards_endpoint_reads_next_server_pages_when_first_one_is_excluded(): void
    {
        $this->fakeBackend([[1, 2, 3, 4, 5], [6, 7]]);

        $response = $this->getJson('/review/cards?limit=3&'.http_build_query(['exclude' => [1, 2, 3, 4, 5]]));

        $response->assertOk();
        $html = $response->json('html');
        $this->assertSame(2, substr_count($html, 'class="card"'));
        $this->assertStringContainsString('data-page-id="6"', $html);
        $this->assertStringContainsString('data-page-id="7"', $html);
    }

    public function test_cards_endpoint_returns_empty_html_when_nothing_is_pending(): void
    {
        $this->fakeBackend([[]]);

        $this->getJson('/review/cards?limit=3')->assertOk()->assertJson(['html' => '']);
    }

    public function test_cards_endpoint_rejects_a_limit_above_the_screen_size(): void
    {
        $this->fakeBackend([[1]]);

        $this->getJson('/review/cards?limit=4')->assertStatus(422);
    }

    public function test_status_endpoint_forwards_the_action_to_the_backend(): void
    {
        $this->fakeBackend([[1]]);

        $this->postJson('/review/pages/12/status', ['status' => 'TO_READ'])->assertNoContent();

        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && self::BACKEND.'/api/pages/12' === $request->url()
            && $request['status'] === 'TO_READ');
    }

    public function test_status_endpoint_rejects_an_unknown_status(): void
    {
        $this->fakeBackend([[1]]);

        $this->postJson('/review/pages/12/status', ['status' => 'DONE'])->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_status_endpoint_reports_an_expired_session(): void
    {
        $this->fakeBackend([[1]], 401);

        $this->postJson('/review/pages/12/status', ['status' => 'DISCARDED'])
            ->assertStatus(401)
            ->assertJson(['message' => 'Session expired. Please sign in again.']);
    }

    public function test_status_endpoint_reports_a_missing_page(): void
    {
        $this->fakeBackend([[1]], 404);

        $this->postJson('/review/pages/12/status', ['status' => 'DISCARDED'])
            ->assertStatus(404)
            ->assertJson(['message' => 'This page no longer exists on the server.']);
    }

    public function test_status_endpoint_reports_a_server_error(): void
    {
        $this->fakeBackend([[1]], 500);

        $this->postJson('/review/pages/12/status', ['status' => 'DISCARDED'])->assertStatus(502);
    }
}
