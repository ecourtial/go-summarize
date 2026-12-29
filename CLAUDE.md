# GoSummarize — monorepo

Personal RSS triage tool. Two **independent** projects, each with its own `composer.json`, `vendor/`, tooling and `CLAUDE.md`:

| Folder | What | Stack |
|---|---|---|
| [server/](server/) | Backend: fetches RSS/Atom feeds daily, stores new pages, exposes a REST API | Symfony 7.4 + API Platform 4, Doctrine ORM 3, MySQL 8, PHP 8.5 (Docker) |
| [mobile/](mobile/) | Phone client used for daily triage of pending pages | Laravel 12 + NativePHP Mobile 3, PHP 8.4, iOS (Android untested) |

Read the project-level `CLAUDE.md` before touching code in a folder: [server/CLAUDE.md](server/CLAUDE.md), [mobile/CLAUDE.md](mobile/CLAUDE.md).

## How the two talk

- Mobile → server over HTTP only. Login: `POST /api/login` `{email, password}` → `{id, user, email, token}`.
- Then `Authorization: Bearer <token>` on every call.
- The mobile app reads `GET /api/pages?status=PENDING` (JSON-LD, `member` array), `GET /api/feeds/{id}` for the feed name, and `PATCH /api/pages/{id}` (`application/merge-patch+json`) with `{status}`.
- Page status values (server enum `App\Enum\PageStatus`): `PENDING` (enum case `WAITING_FOR_DECISION`), `DISCARDED`, `TO_READ`, `TO_SUMMARIZE`, `DONE`. Mobile buttons map to `DISCARDED` / `TO_READ` / `TO_SUMMARIZE`. `DONE` is set either by external tooling or, when `SUMMARIZER_ENABLED` is on, by the server's own auto-summarization (OpenAI Batch API), which also uses the internal statuses `PENDING_CONTENT_EXTRACTION`, `CONTENT_EXTRACTED`, `PENDING_SUMMARY`, `SUMMARY_FAILED`. The mobile app only reads `PENDING` and ignores summaries.
- If you change the API contract (paths, field names, status values), update both sides — [mobile/app/Services/BackendClient.php](mobile/app/Services/BackendClient.php) is the only client.

## Repo-wide notes

- CI: [.github/workflows/symfony.yaml](.github/workflows/symfony.yaml) covers **server only** (php-cs-fixer dry-run, PHPStan, migrations + fixtures, PHPUnit against MySQL 8). No CI for mobile.
- Secrets: `.env*` files and `secrets/` are denied to Claude by `.claude/settings.json` (sandbox + permissions). Don't try to read them; ask the user for values if needed. `.claude/` itself is not writable by Claude.
- Sandbox limits seen in practice: Docker socket is unreachable (so server PHPUnit/PHPStan can't be run by Claude — ask the user to run `make test` / `make stan`); `git` fails because `~/.gitconfig` is unreadable; files whose name contains `Token` can't be created/renamed/deleted from Bash (the Write tool works for creating). Host PHP 8.4 is available for `php -l` and `vendor/bin/php-cs-fixer fix --dry-run --allow-unsupported-php-version=yes` (from `server/app/`).
- `.claude/agents/code-reviewer.md` exists; `.claude/skills/run-tests/SKILL.md` is currently **empty**.
- Stray `.DS_Store` files are untracked; don't commit them.
- Commit message style so far: `(CI): add Github actions configuration` — short, scope prefix in parentheses.
