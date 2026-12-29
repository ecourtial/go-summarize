# server/ — Symfony + API Platform backend

Layout: `server/` holds Docker (`docker-compose.yaml`, `docker/`) and the host-side `Makefile`; the Symfony app is in `server/app/`. All paths below are relative to `server/app/` unless stated.

## Running things

Everything runs inside the `php` container (`docker compose exec php ...`). From `server/`:

- `make install` — first-time: start stack + reset dev DB (drop/create, migrate, load fixtures).
- `make start` / `make stop` / `make php` (shell in container).
- `make test` — resets test DB, then PHPUnit with HTML coverage into `app/phpunit-report/`.
- `make linter` — php-cs-fixer **fix** (rules: `@Symfony`). CI runs it in `--dry-run`.
- `make stan` — PHPStan level **max** + strict/deprecation/doctrine rules; regenerates `phpstan-baseline.neon`.
- `make generate-migration` — `doctrine:migrations:diff`. Never hand-edit the schema without a migration.
- `app/Makefile` holds the `internal_*` DB targets meant to run *inside* the container (also used by CI).

Services: nginx (`HTTP_PORT`, default 80), MySQL 8 (`MYSQL_PORT`, root/root, DB `go-summarize`), Adminer (8080).

## Domain

- `Feed` (`feeds`): `name` (unique), `url` (unique), `lastFetchedAt`. One-to-many `pages` (orphanRemoval).
- `Page` (`pages`): `feed`, `url` (unique), `title` (unique), `description`, `publishedAt`, `status` (`PageStatus` enum, DB ENUM, indexed), `processedAt` (nullable column). `PAGE_LIMIT_AGE = 90` days. Auto-summarization fields: `content` (extracted text, hidden from the API), `summary` (Markdown, read-only in the API), `processingAttempts`, `lastError` (read-only), `summaryBatch` (hidden). `recordProcessingFailure()` sends the page back one step, or to `SUMMARY_FAILED` after `MAX_PROCESSING_ATTEMPTS = 3`.
- `SummaryBatch` (`summary_batches`): one batch sent to the summarizer provider (`provider`, `providerBatchId`, `inputFileId`, raw provider `status`, `pageCount`, `finishedAt`). Old finished batches are deleted by `app:delete-old-pages`.
- `User` (`users`): email identifier, hashed password, roles (always includes `ROLE_USER`), many `ApiToken`.
- `ApiToken` (`api_token`): HMAC-SHA512 hash of the plain token peppered with `APP_TOKEN_PEPPER`; valid `TOKEN_MAX_VALIDITY_DAYS = 90`. Plain tokens look like `tk_<64 hex>`.
- Feeds and pages are **global** (no user ownership): any authenticated user sees/edits everything. Effectively single-tenant.
- `DatedResourceTrait` adds `createdAt` / `updatedAt` / `loadedAt` via lifecycle callbacks — the entity **must** have `#[ORM\HasLifecycleCallbacks]`.

## API

- API Platform resources: `Feed` and `Page`, full CRUD (`Get`, `GetCollection`, `Post`, `Patch`, `Delete`), all `is_granted("ROLE_USER")`. Stateless. **Pagination: 5 items/page.** PATCH uses `application/merge-patch+json`; default format JSON-LD.
- `Page` filters: `status` (search), `processedAt` (date + exists).
- `POST /api/login` ([src/Controller/ApiLoginController.php](app/src/Controller/ApiLoginController.php)) via `json_login`; **every login creates a new token**. Login throttling: 3 attempts (99 in test).
- Bearer auth via `access_token` + [src/Security/AccessTokenHandler.php](app/src/Security/AccessTokenHandler.php) → `UserRepository::findOneByValidToken`.
- `/api/login` is documented manually in OpenAPI through [src/Api/OpenApiFactoryDecorator.php](app/src/Api/OpenApiFactoryDecorator.php) + `src/Api/User/OpenApiFactoryData.php`.
- `/api/docs` is blocked in `prod` by `ApiDocsAccessListener`.
- `GET /` returns a hello JSON. No admin UI, no Twig pages.

## Outgoing HTTP (SSRF protection)

- **All third-party fetches (feeds, articles) must go through [src/Service/Http/ExternalContentFetcher.php](app/src/Service/Http/ExternalContentFetcher.php)**, never `HttpClientInterface` directly. It only accepts `http`/`https` URLs with a host and no credentials (also checked on the final URL), wraps the client in `NoPrivateNetworkHttpClient` (private/loopback/link-local/reserved IPs blocked, re-checked at every redirect), limits redirects and duration, and streams the decoded body with a byte limit. Refusals throw `UnsafeHttpRequestException` (implements HttpClient's `TransportExceptionInterface`).
- The private-network block is controlled by the `app.http.block_private_networks` parameter, `false` only in `when@test` (fake hosts, no DNS). It is covered by `tests/Unit/Service/Http/ExternalContentFetcherTest.php` (IP literals; runnable on the host: `vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php tests/Unit`).
- Calls to the OpenAI API use `HttpClientInterface` directly (fixed, trusted host).
- `Feed::$url` and `Page::$url` are validated as `http(s)` URLs with a TLD (`Assert\Url`) on API writes.

## Feed ingestion

- [src/Service/RssIngestService.php](app/src/Service/RssIngestService.php): handles RSS 2.0, Atom, and an `//item` XPath fallback (RDF). HTTP timeout 5s, 1 redirect, 5 MB max. Titles/descriptions are sanitized (`HtmlSanitizer`), truncated to 255 chars, and **blanked if they contain `<img`**. Entries older than `feed.lastFetchedAt` are skipped unless `--force`; duplicates detected by URL. Logs to the `feed` Monolog channel (`var/log/feed.log`).
- Feeds are fetched every 8 hours; a feed fetched less than `Feed::MIN_HOURS_BETWEEN_FETCHES` (7) hours ago is skipped unless forced (`FeedRepository::findFeedsToFetchForNews`).

## Auto-summarization (`src/Service/Summarizer/`)

- Off unless `SUMMARIZER_ENABLED=true`; env defaults live in `config/services.yaml` `parameters` (`.env*` can't be read by Claude). Provider picked by `SUMMARIZER_PROVIDER` among services implementing `SummarizerProviderInterface` (autoconfigured tag, matched on `getName()`); only `OpenAiProvider` (Batch API over Symfony HttpClient, `/v1/chat/completions`, `custom_id = page-<id>`). `SummarizerSettings::getProvider()` throws `SummarizerException` when misconfigured.
- Status flow (orchestrated by `SummarizationWorkflow`): `TO_SUMMARIZE` → `PENDING_CONTENT_EXTRACTION` (command + `ExtractPageContent` message on the `async` Doctrine transport) → `CONTENT_EXTRACTED` (`ExtractPageContentHandler` → `ContentExtractor`: fivefilters/readability.php v4 on `\Dom\HTMLDocument` + CSS-selector extraction of reader comments) → `PENDING_SUMMARY` (batch submitted) → `DONE` (`summary`, `processedAt` set). Failed extraction → back to `TO_SUMMARIZE`; failed summary → back to `CONTENT_EXTRACTED`. Pages stuck in `PENDING_CONTENT_EXTRACTION` for > 1h are re-queued. Once a finished batch's results are flushed, its provider files (input + output + error) are deleted via `deleteFile()` (404 = already gone; failures only logged, no retry).
- Digest email: `SummaryDigestMailer` (Symfony Mailer, `message_bus: false` so it sends synchronously; Twig templates `templates/email/summary_digest.{html,txt}.twig`) emails the `DONE` pages with a `summary` and a null `summaryEmailedAt` (hidden from the API), then, in a "To read" section, the `TO_READ` pages, at most 50 per section and email. Once sent, it sets `summaryEmailedAt` on the former and moves the latter to `DONE` (with `processedAt`, no `summary`). Disabled while `SUMMARY_DIGEST_RECIPIENT` is empty; `MAILER_FROM` required. Markdown → HTML with `league/commonmark` (`html_input: escape`, `allow_unsafe_links: false`); the page URL is only linked when it is http(s).
- Prompt: `SummaryPrompt` (French, or English for English articles; executive summary, key points, reader opinions, notable facts). Logs: `summarizer` channel (`var/log/summarizer.log`).
- **Prompt injection — keep these invariants:** page data (title, URL, content, comments) is untrusted. Instructions only in the system message (`SummaryPrompt::SYSTEM`); the page only in the user message, between `<<<UNTRUSTED_PAGE_<random 128-bit hex>` / `UNTRUSTED_PAGE_<same>>>>` markers (fresh boundary per request). **Never give the model tools/functions**, never execute or interpret its output (stored as plain text, capped at 20k chars; output tokens capped via `max_completion_tokens`; only rendered as escaped Markdown in the digest email). Results are only applied to pages of the batch being checked. Covered by `tests/Unit/Service/Summarizer/` (host-runnable).

## Console commands & scheduling (`src/Console/`)

| Command | Cron (`#[AsCronTask]`) |
|---|---|
| `app:feed:ingest [--force] [feedId]` | 03:00, 11:00, 19:00 |
| `app:delete-old-pages` (createdAt > 90 days) | 05:00 daily |
| `app:delete-outdated-api-tokens` (> 90 days) | 06:00 daily |
| `app:create-user [email] [password]` | manual |
| `app:summarizer:queue-extraction` | every 10 min |
| `app:summarizer:submit-batch` | every 15 min |
| `app:summarizer:check-batches` | every 30 min |
| `app:summarizer:send-digest` | 07:00, 12:00 |

Production runs the scheduler and the worker with `bin/console messenger:consume scheduler_default async` (under Supervisor). `src/Schedule.php` is stateful (cache) and replays only the last missed run.

## Tests

- PHPUnit 12, all **functional**: `tests/Functional/Api/*` (`ApiTestCase`) and `tests/Functional/Console/*` (`KernelTestCase` + `CommandTester`; HTTP mocked by replacing `HttpClientInterface` with `MockHttpClient` in the container).
- DB isolation via `dama/doctrine-test-bundle` (each test rolled back). Tests rely on fixtures in [src/DataFixtures/AppFixtures.php](app/src/DataFixtures/AppFixtures.php) (user `foo@bar.com`, fixed token `AppFixtures::FIXTURE_USER_TOKEN`, 2 feeds, 4 pages with known IDs).
- `phpunit.dist.xml` forces `SUMMARIZER_ENABLED=true`, a fake `OPENAI_API_KEY`, `MAILER_DSN=null://null` and digest sender/recipient (assert with `assertEmailCount()` / `getMailerMessage()`); a test overrides one with `$_ENV[...]` before `bootKernel()` (and unsets it in `tearDown()`). The `async` transport is `in-memory://` in test (`messenger.transport.async`).
- `tests/Tools/FunctionalTestingToolTrait.php` provides auth headers (`getStandardHeaders()`, `getPatchHeaders()`) and `createExpiredUserApiToken()`.
- `failOnDeprecation`, `failOnNotice`, `failOnWarning` are on — any deprecation fails the suite.
- Test classes set `static::$alwaysBootKernel = false` (marked TODO for API Platform 5).

## Conventions

- `declare(strict_types=1);` everywhere; `final`/`readonly` classes where possible.
- Entities use **public properties with PHP 8.4 property hooks** (e.g. immutable `id`) rather than getters/setters on `Feed`/`Page`; `User`/`ApiToken` use classic accessors.
- Repositories expose `save(entity, bool $flush = false)`.
- Explicit comparisons (`true === $x`, `null !== $y`) — Yoda style, matching `@Symfony` + PHPStan strict rules.
- Keep PHPStan at max without adding to the baseline when possible.

## Intentional quirks (don't "fix")

- `Page::$processedAt` is typed non-nullable `\DateTime` while the column is nullable **on purpose**: Doctrine leaves a null value uninitialized, so API Platform omits `processedAt` from the output until it is set. `PageTest` asserts that absence.
- Test files must end in `Test.php` or PHPUnit silently skips them.

## Known issues (open)

- `FeedRepository::findFeedsToFetchForNews` loads everything despite `toIterable()` (marked TODO).
