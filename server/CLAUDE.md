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
- `Page` (`pages`): `feed`, `url` (unique), `title` (unique), `description`, `publishedAt`, `status` (`PageStatus` enum, DB ENUM), `processedAt` (nullable column). `PAGE_LIMIT_AGE = 90` days.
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

## Feed ingestion

- [src/Service/RssIngestService.php](app/src/Service/RssIngestService.php): handles RSS 2.0, Atom, and an `//item` XPath fallback (RDF). HTTP timeout 5s, 1 redirect. Titles/descriptions are sanitized (`HtmlSanitizer`), truncated to 255 chars, and **blanked if they contain `<img`**. Entries older than `feed.lastFetchedAt` are skipped unless `--force`; duplicates detected by URL. Logs to the `feed` Monolog channel (`var/log/feed.log`).
- A feed is fetched at most once per day unless forced (`FeedRepository::findFeedsToFetchForNews`).

## Console commands & scheduling (`src/Console/`)

| Command | Cron (`#[AsCronTask]`) |
|---|---|
| `app:feed:ingest [--force] [feedId]` | 03:00 daily |
| `app:delete-old-pages` (createdAt > 90 days) | 05:00 daily |
| `app:delete-outdated-api-tokens` (> 90 days) | 06:00 daily |
| `app:create-user [email] [password]` | manual |

Production runs the scheduler with `bin/console messenger:consume scheduler_default` (under Supervisor). `src/Schedule.php` is stateful (cache) and replays only the last missed run.

## Tests

- PHPUnit 12, all **functional**: `tests/Functional/Api/*` (`ApiTestCase`) and `tests/Functional/Console/*` (`KernelTestCase` + `CommandTester`; HTTP mocked by replacing `HttpClientInterface` with `MockHttpClient` in the container).
- DB isolation via `dama/doctrine-test-bundle` (each test rolled back). Tests rely on fixtures in [src/DataFixtures/AppFixtures.php](app/src/DataFixtures/AppFixtures.php) (user `foo@bar.com`, fixed token `AppFixtures::FIXTURE_USER_TOKEN`, 2 feeds, 4 pages with known IDs).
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
