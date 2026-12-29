# mobile/ — NativePHP (Laravel) triage app

Laravel 12 app packaged as a native iOS app with **NativePHP Mobile 3**. The PHP app runs on the device; the UI is server-rendered Blade in a webview. Used once a day to triage `PENDING` pages from the backend (see root [CLAUDE.md](../CLAUDE.md) for the API contract).

## Running

- Setup: copy `.env.example` → `.env`, `composer install`, `php artisan native:install` (needs Xcode, CocoaPods, Watchman on macOS).
- Simulator with hot reload: `php artisan native:run --watch`. On a device: `php artisan native:run ios` (free Apple dev account → redeploy every 7 days).
- `./native <cmd>` is a shortcut for `php artisan native:<cmd>`.
- `npm run build` / `npm run dev` exist (Vite + Tailwind 4 from the skeleton) but the views use inline `<style>`, not Tailwind.
- [Makefile](Makefile) wraps the above: `make install`, `make run`, `make run-ios`, `make test`, `make linter` (Pint), `make audit`. Runs on the host (no Docker).
- Tests: `composer test` / `php artisan test`. [tests/Feature/ReviewQueueTest.php](tests/Feature/ReviewQueueTest.php) covers the review JSON endpoints with `Http::fake()` (no backend needed) and a stub `AuthStore` bound in the container. Linter: `laravel/pint` (no custom config).
- **From Claude's sandbox** (`.env` unreadable, project not writable from Bash): `APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" VIEW_COMPILED_PATH="$TMPDIR/views" vendor/bin/phpunit --do-not-cache-result` (create `$TMPDIR/views` first). Writing project files from Bash (sed -i, python, mv, rm) is refused: use the Edit/Write tools.

## Architecture (small — everything is in a few files)

- [routes/web.php](routes/web.php): all logic lives in route closures.
  - `/` → redirect to `review` or `login`.
  - `GET/POST /login` — form with server URL, email, password; calls backend, stores URL + token.
  - `GET /review` — first render of the review screen with the first `$reviewCardsCount` (= **3**, defined once at the top of the review routes and passed to the JS as `maxCards`) pending pages.
  - `GET /review/cards?limit=N&exclude[]=ID…` (JSON `{html}`) — HTML of up to N new cards, skipping the given page ids. `limit` ≤ `$reviewCardsCount`.
  - `POST /review/pages/{id}/status` (JSON `{status}`, one of `DISCARDED`/`TO_READ`/`TO_SUMMARIZE`) → backend PATCH; 204, or JSON `{message}` with 401 (session expired) / 404 (page gone) / 422 (bad status) / 502 (other backend failure). Errors are mapped by the `$jsonError` closure.
  - `POST /logout` — clears stored credentials.
- [app/Services/BackendClient.php](app/Services/BackendClient.php): the only HTTP client (Laravel `Http`). Sends JSON-LD headers, merge-patch for PATCH, Bearer token. 401 → `App\Exceptions\SessionExpiredException`; other failures are `RuntimeException`/`RequestException`.
  - `getPendingItems(int $limit, array $excludeIds = [])` walks `GET /api/pages?status=PENDING&page=N` (server: 5 per page, follows `view.next`, at most `MAX_PENDING_PAGES_SCANNED` = 4 pages), skips/de-duplicates ids, and fetches each distinct feed name once per request.
- [app/Services/AuthStore.php](app/Services/AuthStore.php): persists `{serverUrl, userToken}` as JSON in `storage/app/auth_session.json` (app sandbox). Not encrypted.
- [app/Models/Page.php](app/Models/Page.php): readonly DTO (not Eloquent).
- Views (plain Blade — no Livewire components despite the folder name; Livewire just adds `resources/views/livewire` as a view path, hence `view('review')`):
  - `layouts/app.blade.php`, `livewire/login.blade.php` (classic form POST).
  - `livewire/review.blade.php` — review screen + its JS queue (see below).
  - `livewire/partials/review-card.blade.php` — **the single card template**, used for the first render and by `GET /review/cards`.
- Default DB/migrations are the untouched Laravel skeleton; the app stores nothing locally besides the auth file.

## Review screen queue (JS in review.blade.php)

- Tapping an action removes the card immediately, pushes `{id, status}` to an in-memory queue and shows a `⏳ N` counter next to the title. The queue sends actions **one at a time** with `fetch` (CSRF via `X-CSRF-TOKEN`); the screen never reloads.
- Whenever fewer than `MAX_CARDS` cards are shown, `refill()` asks `/review/cards`, excluding ids on screen **and** ids still queued (the backend still has them as PENDING). One refill at a time; a request made meanwhile re-runs it afterwards. Returned cards are re-checked before insertion.
- **Cards never move**: a triaged card is replaced by an empty `.slot` of the same height, and the next new card takes the first slot. Cards have a constant height (`.label` / `.description` have a fixed 2-line height); keep it that way. Slots stay while other cards are shown or a refill is running; otherwise `updateScreen()` drops them and shows the empty state.
- A failed action shows a toast at the bottom (auto-dismiss 6 s, tap to dismiss); its id leaves the queue so the page comes back on a later refill. Load failures also toast.
- The queue lives in page memory: leaving the screen drops unsent actions. Logout asks for confirmation when the queue isn't empty. The empty state's Refresh button calls `refill()` (no reload) and is disabled while loading.

## Conventions / gotchas

- `declare(strict_types=1);` in app classes; typed constants (`private const string`).
- Cards render `title` and `description` **unescaped** (`{!! !!}`) — this relies on the server's HtmlSanitizer. Keep it that way on the server, or escape here.
- Login form has dev defaults pre-filled (`http://localhost`, `foo@bar.com` — the server fixture user).
- iOS safe-area handling is done in the layout CSS; inputs use 16px font to prevent iOS zoom. The body never scrolls: `.page` is the scroll container, and its child is centered with `margin: auto` (so it top-aligns instead of being clipped when too tall).
- Review cards must stay compact (~175pt: title clamped to 2 lines and used as the article link, description clamped to 2) so three fit on an iPhone SE 2/3 (667pt). No element `id`s inside cards (they repeat): the JS uses `data-page-id` / `data-status` and event delegation on `#cards`.
- JS calls use **relative** URLs (same origin as the webview, whatever host NativePHP uses).
- `[hidden] { display: none !important; }` in the review CSS: needed because `.empty` sets `display: grid`.
- Pint's default (Laravel) preset rejects the Yoda comparisons used in this code — don't run `pint` on whole files without asking.
- Syntax-check the review JS: render the view with `php -r` (Blade compiler pointed at `$TMPDIR`), extract `<script>` and run `node --check`.
- `nativephp/` contains generated native build files (iOS Podfile, build logs) — don't edit by hand.
