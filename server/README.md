# GoSummarize: the back-end app

[![Symfony](https://github.com/ecourtial/go-summarize/actions/workflows/symfony.yaml/badge.svg)](https://github.com/ecourtial/go-summarize/actions/workflows/symfony.yaml)

- Developed with _ApiPlatform 4_.
- PHP 8.5.
- PHPUnit.
- PHPStan.
- Docker (with compose).

## Setting up your dev environment

- Copy the _.env.dist_ file at the root of the folder to a _.env_ one and change what needs to be changed.
- Do the same thing with the _app/.env.dist_ file.
- Run ``Make install``.

Notes
- Fixtures are included. You can see them (including the default user credentials) in the _src/DataFixtures/AppFixtures.php_ file.
- There is and _Adminer_ container. You can connect to the _mysql_ host with the credentials defined in the _docker-compose.yaml_ file.
- Run ``Make help`` to see the various commands available.
- API documentation is available like any standard ApiPlatform project.
- See the _src/Console_ folder to see the various commands available. 
  - In production, some of them will be run on a regular basis using _Messenger_ and a scheduler.
    - Fetching the feeds (every 8 hours: 03:00, 11:00, 19:00).
    - Deleting outdated ApiTokens.
    - Deleting old pages.
    - Auto-summarization, when enabled (see below).
  - The last one is used to create new users.


## Deploying into production

There is almost nothing specific: it just like deploying the standard Symfony application.
However, you need to define a recurring task (using _Supervisor_ is recommended) to run the schedule that will run all the asynchronous tasks, and the worker handling the asynchronous messages (content extraction): ``bin/console messenger:consume scheduler_default async --env=prod --memory-limit=256M``

## Auto-summarization (optional)

When enabled, the server summarizes by itself the pages marked `TO_SUMMARIZE`, using the [OpenAI Batch API](https://platform.openai.com/docs/guides/batch) (cheaper, results within 24h).

| Env var | Default | Description |
|---|---|---|
| `SUMMARIZER_ENABLED` | `false` | Feature flag. |
| `SUMMARIZER_PROVIDER` | `openai` | The "summarizing third party". Only `openai` is implemented. |
| `OPENAI_API_KEY` | _(empty)_ | Required when enabled. Billing is attached to the key's project: set a spending limit in the OpenAI dashboard. |
| `OPENAI_MODEL` | `gpt-5-mini` | Model used for the summaries. |
| `OPENAI_PROJECT` | _(empty)_ | Optional, sent as the `OpenAI-Project` header. |
| `MESSENGER_TRANSPORT_DSN` | `doctrine://default?auto_setup=0` | Queue for the content extraction messages (MySQL table `messenger_messages`, created by a migration). |

Workflow (statuses of a page):

1. `TO_SUMMARIZE` (set by the user) → `PENDING_CONTENT_EXTRACTION`: `app:summarizer:queue-extraction`, every 10 minutes, sends one message per page to the `async` transport.
2. → `CONTENT_EXTRACTED`: the Messenger worker fetches the page and extracts the article with [Readability](https://github.com/fivefilters/readability.php) (no menus, footers, ads...), plus the reader comments when they are in the HTML (comments loaded with JavaScript, such as Disqus, cannot be extracted).
3. → `PENDING_SUMMARY`: `app:summarizer:submit-batch`, every 15 minutes, sends all the extracted pages to OpenAI in one batch.
4. → `DONE`: `app:summarizer:check-batches`, every 30 minutes, checks the pending batches and stores the summaries (`summary` field of the page, Markdown, in French or in English if the article is in English).

Once a batch is finished and its results are stored, its files (input with the page contents, output, errors) are deleted from the OpenAI storage. A deletion failure is only logged.

On error, a page goes back one step and is retried. After 3 failures it gets the `SUMMARY_FAILED` status; the reason is in its `lastError` field. Logs: `var/log/summarizer.log`.

When the feature is disabled, the commands do nothing and the `TO_SUMMARIZE` pages are left untouched (for external tooling).

### Summary digest email (optional)

`app:summarizer:send-digest`, every day at 07:00 and 12:00, emails the summaries not sent yet: one block per page with its title, URL and summary (HTML rendered from the Markdown, plus a plain-text version). The `TO_READ` pages are listed (title and URL) in a separate "To read" section, even if there is no new summary. At most 50 pages per section; several emails are sent if needed. Once the email is sent, its summaries are marked as sent (`summaryEmailedAt`) and its `TO_READ` pages become `DONE`, so a failed send is retried on the next run. Summaries existing before this feature was deployed are not sent.

| Env var | Default | Description |
|---|---|---|
| `SUMMARY_DIGEST_RECIPIENT` | _(empty)_ | Recipient of the digest. Empty = feature disabled. |
| `MAILER_FROM` | _(empty)_ | Sender address. Required when enabled. |
| `MAILER_DSN` | `null://null` | [Symfony Mailer DSN](https://symfony.com/doc/current/mailer.html#transport-setup), e.g. `smtp://user:pass@smtp.example.com:587`. |

## Security

- The application is only accessible through the API.
- Prompt injection: extracted pages are treated as untrusted data. The summarization instructions are kept separate from the page (system vs user message), the page is enclosed in markers with a random boundary it cannot forge, the model is told never to follow instructions found in it (and to flag them), it has no tools at all, and its output is only stored as plain text (size-capped). Clients displaying `summary` should render it as plain text or sanitized Markdown.
- Feeds and articles are fetched with SSRF protections: only `http`/`https` URLs, private/internal networks blocked (including after redirects), limited redirects and duration, 5 MB maximum per response. If the server uses an outgoing HTTP proxy, the proxy resolves the hosts itself and must block internal destinations on its own.
- There is no admin interface.
- A user might have many API tokens.
- Each token is hashed.
- Each time you authenticate using the login endpoint, a new token is created.
