# mobile/ — NativePHP (Laravel) triage app

Laravel 12 app packaged as a native iOS app with **NativePHP Mobile 3**. The PHP app runs on the device; the UI is server-rendered Blade in a webview. Used once a day to triage `PENDING` pages from the backend (see root [CLAUDE.md](../CLAUDE.md) for the API contract).

## Running

- Setup: copy `.env.example` → `.env`, `composer install`, `php artisan native:install` (needs Xcode, CocoaPods, Watchman on macOS).
- Simulator with hot reload: `php artisan native:run --watch`. On a device: `php artisan native:run ios` (free Apple dev account → redeploy every 7 days).
- `./native <cmd>` is a shortcut for `php artisan native:<cmd>`.
- `npm run build` / `npm run dev` exist (Vite + Tailwind 4 from the skeleton) but the views use inline `<style>`, not Tailwind.
- [Makefile](Makefile) wraps the above: `make install`, `make run`, `make run-ios`, `make test`, `make linter` (Pint), `make audit`. Runs on the host (no Docker).
- Tests: `composer test` / `php artisan test` — only the Laravel example tests exist. Linter: `laravel/pint` (no custom config).

## Architecture (small — everything is in a few files)

- [routes/web.php](routes/web.php): all logic lives in route closures.
  - `/` → redirect to `review` or `login`.
  - `GET/POST /login` — form with server URL, email, password; calls backend, stores URL + token.
  - `GET /review` — shows the first pending page.
  - `POST /review/discard` → `DISCARDED`, `/review/manual` → `TO_READ`, `/review/to-summarize` → `TO_SUMMARIZE`; each redirects back to `/review`.
  - `POST /logout` — clears stored credentials.
- [app/Services/BackendClient.php](app/Services/BackendClient.php): the only HTTP client (Laravel `Http`). Sends JSON-LD headers, merge-patch for PATCH, Bearer token. Maps HTTP errors to user-facing `RuntimeException` messages; 401 → "Session expired".
  - `getOldestPendingItem()` takes `member[0]` of `GET /api/pages?status=PENDING` (no explicit ordering; server paginates 5/page) and does an extra `GET` on the feed IRI to get the feed name.
- [app/Services/AuthStore.php](app/Services/AuthStore.php): persists `{serverUrl, userToken}` as JSON in `storage/app/auth_session.json` (app sandbox). Not encrypted.
- [app/Models/Page.php](app/Models/Page.php): readonly DTO (not Eloquent).
- Views: `resources/views/layouts/app.blade.php`, `resources/views/livewire/login.blade.php`, `resources/views/livewire/review.blade.php`. Despite the folder name and `livewire/volt` being installed, these are **plain Blade views with classic form POSTs** — no Livewire components are used. They're rendered with `view('login')` / `view('review')`.
- Default DB/migrations are the untouched Laravel skeleton; the app stores nothing locally besides the auth file.

## Conventions / gotchas

- `declare(strict_types=1);` in app classes; typed constants (`private const string`).
- Review view renders `title` and `description` **unescaped** (`{!! !!}`) — this relies on the server's HtmlSanitizer. Keep it that way on the server, or escape here.
- Login form has dev defaults pre-filled (`http://localhost`, `foo@bar.com` — the server fixture user).
- iOS safe-area handling is done in the layout CSS; inputs use 16px font to prevent iOS zoom.
- `nativephp/` contains generated native build files (iOS Podfile, build logs) — don't edit by hand.
