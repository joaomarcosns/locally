# Backend

The backend is one Laravel 13 application (PHP 8.3+) serving both the Inertia web app and the JSON API.

## Layers

**Implemented pattern**, extended by the plan.

```mermaid
flowchart LR
    req[HTTP request] --> mw[Middleware<br/>auth, team membership,<br/>rate limit, request id]
    mw --> ctrl[Controller]
    ctrl --> fr[Form Request<br/>validation]
    ctrl --> pol[Policy<br/>authorization]
    ctrl --> act[Action]
    act --> model[Model]
    act --> audit[AuditRecorder]
    act --> job[Job]
    ctrl --> res[Inertia response<br/>or API Resource]
```

| Layer        | Lives in               | Does                                                            | Never does                                                                                                                                             |
| ------------ | ---------------------- | --------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Middleware   | `app/Http/Middleware`  | Resolve the team, check membership, attach request id.          | Business rules. One existing exception: `EnsureTeamMembership` switches the user's `current_team_id`, which is session bookkeeping and is not audited. |
| Form Request | `app/Http/Requests`    | Validate and normalise input.                                   | Touch the database except for existence checks.                                                                                                        |
| Policy       | `app/Policies`         | Decide whether the actor may do this to this resource.          | Modify data.                                                                                                                                           |
| Controller   | `app/Http/Controllers` | Glue: validate, authorize, call one Action, shape the response. | Contain business logic or write models.                                                                                                                |
| Action       | `app/Actions`          | One use case: rules, writes, audit event, transaction.          | Read the request or return HTTP responses.                                                                                                             |
| Model        | `app/Models`           | Persistence, casts, relationships, query scopes.                | Write audit events or call other Actions.                                                                                                              |
| Job          | `app/Jobs`             | Long or retryable work (imports, exports, mail). Calls Actions. | Write models directly.                                                                                                                                 |

Team flows that change team content run in audited Actions in `app/Actions/Teams` (rename, delete, change or
remove members, send, cancel, or accept invitations; see [audit: team events](audit.md#team-events)). Creating
a team (`CreateTeam`) records no event yet, and leaving a team and declining an invitation still write models
directly in `app/Http/Controllers/Teams/*`; switching teams is bookkeeping and is not audited.
New features follow the pattern from the start, grouped by domain: `app/Actions/Projects`,
`app/Actions/Translations`, `app/Actions/ApiTokens`.

### Milestone order

1. Build `AuditRecorder` and the `audit_events` collection.
2. ~~Port models to MongoDB~~ (done) and move the team flows above into audited Actions (done except create,
   leave, and decline).
3. ~~Make the existing test suite pass on MongoDB~~ (done).
4. Build projects, keys, the editor, and the API on top.

This order is the builder's call made here: auditing team changes later would mean touching every team
flow twice.

**Changed:** steps 1 and 4 came first for projects, at the maintainer's request, so the translation features
could start. The team flows were ported into audited Actions afterwards, except create, leave, and decline.

Actions receive an explicit `Actor` value (user, API token, or system) instead of reading `auth()`. The same
Action then serves the web app, the API, queued jobs, and console commands, and the audit event always knows
who acted.

## MongoDB integration

**Implemented.** Every collection lives in MongoDB; see [decision 0001](../decisions/0001-mongodb-only.md). The
cache is the one exception: it lives in Redis.

### Packages and extensions

| Requirement                                                     | Purpose                                                                                                       |
| --------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------- |
| PHP extension `mongodb` (installed with `pecl install mongodb`) | Low-level driver. Not bundled with PHP.                                                                       |
| `mongodb/laravel-mongodb` (5.x)                                 | Eloquent models, query builder, schema builder for indexes, session and queue drivers.                        |
| `predis/predis`                                                 | Redis client for the cache. Pure PHP, so no second extension is needed.                                       |
| `anthropic-ai/sdk`                                              | Claude API client for the optional "Generate with AI" suggestions. Other providers use Laravel's HTTP client. |

### Models

`Team`, `Membership`, and `TeamInvitation` extend `MongoDB\Laravel\Eloquent\Model`. `User` extends
`MongoDB\Laravel\Auth\User`, so Fortify keeps working. Passkeys come from the `laravel/passkeys` package;
`App\Models\Passkey` extends its model with the `DocumentModel` trait and is registered with
`Passkeys::usePasskeyModel()` in `FortifyServiceProvider`.

What changed from the SQL starter kit:

| SQL starter kit                                                                  | MongoDB                                                                                                                                                                                                |
| -------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `Team::members()` and `User::teams()` are `belongsToMany` through a pivot table. | Memberships stay in their own `team_members` collection (`Membership` model). `members()` and `teams()` return query builders filtered by the membership IDs. `Team::addMember()` replaces `attach()`. |
| IDs are integers.                                                                | IDs are strings (ObjectId hex) in PHP and TypeScript. Foreign keys (`team_id`, `user_id`, `current_team_id`) store the same strings.                                                                   |
| `whereRaw('LOWER(email) = ?')` for case-insensitive email lookups.               | A case-insensitive anchored regex (`MongoDB\BSON\Regex`).                                                                                                                                              |
| `orderByRaw('LOWER(teams.name)')`.                                               | Sorted in PHP; a user has few teams.                                                                                                                                                                   |
| Migrations create tables and columns.                                            | Migrations only create collections and indexes.                                                                                                                                                        |
| Foreign keys cascade deletes.                                                    | No cascades. Deletes that span collections run in the action or controller, in a transaction.                                                                                                          |

**Transactions cannot nest.** MongoDB rejects a transaction started inside another. Two consequences:

- Actions that are called from other actions (`CreateTeam`) do not open their own transaction; their callers
  wrap the call in `DB::transaction`.
- `firstOrCreate` and `createOrFirst` open a nested savepoint transaction when called inside one. Check with a
  query and create instead.

### Configuration

```dotenv
DB_CONNECTION=mongodb
MONGODB_URI=mongodb://127.0.0.1:27017/?replicaSet=rs0
MONGODB_DATABASE=locally

SESSION_DRIVER=mongodb
QUEUE_CONNECTION=mongodb
CACHE_STORE=redis
REDIS_CLIENT=predis
```

**AI suggestions.** Owners and admins add AI providers in the team settings: Claude (Anthropic), OpenAI, Google
Gemini, and Mistral take an API key, encrypted with `APP_KEY` (`team_ai_providers`, Actions in `app/Actions/Ai`);
Ollama takes the address of a server the team runs. One provider is active at a time, and the New key dialog's
"Generate with AI" uses it (`App\Actions\Translations\SuggestTranslations`, route `keys.suggest`, 20 requests a
minute per user). Claude is called through the official `anthropic-ai/sdk`; the others through their HTTP APIs in
`App\Ai\AiClient`, each asked for a JSON object with one string per language. A team with no provider falls back
to `ANTHROPIC_API_KEY` (model `ANTHROPIC_MODEL`, default `claude-opus-5-5`) when the server sets it; with neither,
the button is disabled. Suggestions save nothing: they fill the dialog's empty fields, and what the person keeps is
saved as drafts that go through the review queue. Suggestions that are not valid ICU are dropped.

**Translation memory in AI requests.** **Implemented.** Every AI request, single or batch, also carries the
team's closest approved translations of the source text, next to the glossary
(`App\Support\TranslationMemory::prompt`). It reuses the key panel's lookup: approved texts only, in the same
team's projects with the same base language, for each target language, at least `MIN_SCORE` (75%) similar, and
never the key being translated. Decision: at most three examples per key and language
(`TranslationMemory::PROMPT_EXAMPLES`), strongest first (equal scores by key, so the prompt does not depend on the
query plan), so prompts stay bounded. Each example is one JSON line
(`{"language", "source", "translation"}`) under a heading that tells the model they are data, so a stored text
cannot read as an instruction. When nothing matches, the prompt is exactly what it was without memory.

**Batch AI translation.** **Implemented.** "Translate missing" in the editor fills every key with no text in one
language (`App\Actions\Translations\TranslateMissing`, queued as `App\Jobs\TranslateMissing`). Before it runs,
the dialog shows the number of keys and requests and a rough token count (`GET …/ai-translate`, 4 characters a
token plus the instructions); there is no price, since that depends on the team's provider and model. The count
measures each key's part of the prompt as the batch builds it (`SuggestTranslations::item`), so it grows with the
translation memory the requests really carry. Each request
sends 20 keys with their descriptions and `max_length`; results that are not valid ICU are skipped, and each kept
text is saved through `SaveTranslation` as a draft, only if the text is still missing, so it never replaces a
translation typed meanwhile. A run translates at most 2,000 keys and ends with a `translation.ai_batch_completed`
audit event with the counts. Members can only run it for languages they may edit.

Changing `APP_KEY` makes saved provider keys unreadable; teams then enter them again. `AI_ALLOW_OLLAMA=false`
hides Ollama, because it lets a team admin make the server call any URL; turn it off on shared, multi-tenant
installs.

The `mongodb` queue connection is defined in `config/queue.php`. Failed jobs use Laravel's `database-uuids`
store on the `mongodb` connection, which writes through the MongoDB query builder.

### Local setup

**Implemented.** MongoDB must run as a replica set because transactions (used by every audited write) need
one. A single node is enough locally. `compose.yaml` at the repository root runs:

| Service | Image                   | Host port                             | Purpose                                                                       |
| ------- | ----------------------- | ------------------------------------- | ----------------------------------------------------------------------------- |
| mongo   | `mongo:8`               | `127.0.0.1:27017`                     | Single-node replica set `rs0`, initiated on first start. Volume `mongo-data`. |
| redis   | `redis:8-alpine`        | `127.0.0.1:6379`                      | Cache store. Volume `redis-data`.                                             |
| mailpit | `axllent/mailpit:v1.27` | `127.0.0.1:1026` (SMTP), `8026` (web) | Catches every email the app sends.                                            |

```bash
docker compose up -d --wait
php artisan migrate
```

The replica set member is registered as `localhost`, because the Laravel app runs on the host, not in Docker.
To start from an empty database, `docker compose down -v` removes the containers and their volumes.

Local MongoDB has no authentication yet. **Planned:** the two database users described in
[audit log: immutability](audit.md#immutability), created by the same Compose setup.

Mailpit host ports are 1026 and 8026 rather than its defaults (1025, 8025) so Locally can run next to other
local stacks that already use them. `.env.example` points Laravel at it with `MAIL_MAILER=smtp`,
`MAIL_HOST=127.0.0.1`, `MAIL_PORT=1026`; read the caught emails at `http://localhost:8026`.

### Testing

Tests run against MongoDB in the `locally_testing` database (`phpunit.xml`). Laravel's `RefreshDatabase` does
not work: it wraps each test in a transaction, and the application's own transactions would nest inside it.
`Tests\RefreshMongoDatabase` replaces it: it runs `migrate:fresh` once per run, then empties every collection
before each test. Cache, session, and queue use the `array` and `sync` drivers in tests, so Redis is not
needed.

CI (`.github/workflows/tests.yml`) installs the `mongodb` PHP extension and starts MongoDB from `compose.yaml`
before running `composer ci:check`.

End-to-end tests (`e2e/`, Playwright, Chromium) drive the built app in a browser: log in as the seeded test user,
create a project, add a key, translate it, and approve it in the review queue. `npm run e2e` resets the
`locally_e2e` database (`migrate:fresh --seed`), serves the app with PHP's built-in server on port 8123 with
array cache, sync queue and array mail, and needs `npm run build` first. They run in their own CI job, which uploads
the Playwright report and traces when it fails. They are not part of `composer ci:check`, so a local check does not
need a browser.

## Authentication and authorization

**Implemented.**

| Caller                        | Authenticates with                            | Implemented by                                                               |
| ----------------------------- | --------------------------------------------- | ---------------------------------------------------------------------------- |
| Browser                       | Session cookie after login, 2FA, or passkey   | Laravel Fortify (starter kit)                                                |
| Machine (CLI, CI, app, agent) | `Authorization: Bearer lcl_...` project token | `AuthenticateApiToken` middleware (`api.token:<scope>`) reading `api_tokens` |

Authorization runs in two steps:

1. **Team membership.** `EnsureTeamMembership` middleware (already in the starter kit) checks that the user
   belongs to the team in the URL and, optionally, has a minimum role.
2. **Resource policy.** A Policy decides the specific action. For API tokens, the policy checks the token's
   project and scopes instead of a user role. Saving a text also checks the language:
   `ProjectPolicy::translate($user, $project, $locale)` applies the project's `locale_access` limit for members
   ([data model](data-model.md#projects)).

## Queues and jobs

**Implemented** for imports. Work that can take longer than a request or must survive a failure runs on the queue:

| Job                                  | Why queued                                                                                       |
| ------------------------------------ | ------------------------------------------------------------------------------------------------ |
| `ImportTranslations`                 | A file with thousands of keys. **Implemented**; one transaction per key.                         |
| `DeliverWebhook`                     | An HTTP call to someone else's server. **Implemented**; 5 tries with backoff.                    |
| `BuildExportArchive`                 | Every language in one ZIP. **Implemented**; 3 tries, see below.                                  |
| `SyncGitHub`                         | Commits approved texts to GitHub. **Implemented**; 5 tries, see [GitHub](#github-pull-requests). |
| Review digest mail                   | **Implemented** (`ReviewDigest`, queued), sent by `locally:review-digest` at 08:00.              |
| Team invitation mail                 | Already queued (`App\Notifications\Teams\TeamInvitation` implements `ShouldQueue`).              |
| Password reset and verification mail | Not queued today (Fortify's default notifications). **Planned:** queue them.                     |

Single exports are not queued: the web download and the API serve one locale per request, which is fast enough
with the export index.

### Archive of every language

**Implemented.** "Download all" in the editor (`POST /{team}/projects/{project}/archives` with a `format`, for
anyone who can view the project) queues `BuildExportArchive`. The job builds one ZIP with an entry per project
language, each exactly what the single download returns (`ExportTranslations::file`: same export states, fallback
languages, sources and length report), named `{project}-{locale}.{ext}` through `TranslationFile::fileName`,
which turns anything but letters, digits, `.`, `-` and `_` into a dash. Building an archive records no audit
event: it changes no data, like the single download.

**Decided** (RF-04), where the open question was:

- **Storage.** A private disk, `filesystems.archives` (`ARCHIVES_DISK`, default `local`), at
  `archives/{project_id}/{uuid}.zip`. The queue worker and the app must both reach it, so a deployment with
  separate machines points it at a shared disk or a private bucket.
- **Only complete archives.** The ZIP is written to a temporary file and stored only after every language is in
  it. A failure on any language stores nothing and sends nothing; each of the 3 tries rebuilds the whole archive
  under the same id, and after the last one `failed()` deletes anything stored.
- **Link.** The requester gets an e-mail (`ExportArchiveReady`) with a temporary signed link to
  `GET /{team}/projects/{project}/archives/{uuid}?format=…`, valid for 24 hours. The `signed` middleware rejects
  an expired or altered link; the team middleware and `ProjectPolicy::view` check the person again on download, so
  the link stops working for someone who left the team, and it never works for someone outside it. The job also
  builds nothing when the requester lost access while it waited. The e-mail reports how many texts exceed their
  platform's length limit; they are exported as they are.
- **Cleanup.** `locally:prune-archives`, scheduled hourly, deletes archives older than 24 hours.

Jobs call Actions and pass `Actor::system()` or the user who started them. Failed jobs land in
`failed_jobs` and can be retried with `php artisan queue:retry`.

## Webhooks

**Implemented.** Owners and admins add webhooks in project settings → Webhooks: an address and the event
groups it wants (`translation`, `key`, `import`, `project`, matched on the action before the dot). Each
`AuditRecorder::record` for a project queues `DeliverWebhook` for every matching webhook, after the transaction
commits, so a rolled-back change is never announced. The body is the audit event without its request context:

```json
{
    "id": "6b27…",
    "action": "translation.updated",
    "occurred_at": "2026-12-20T08:00:00Z",
    "project_id": "665f…",
    "actor": { "type": "user", "display": "Ana" },
    "subject": {
        "type": "translation_key",
        "id": "665f…",
        "label": "checkout:button.pay",
        "locale": "pt-BR"
    },
    "changes": { "value": { "before": "Pagar", "after": "Pagar agora" } }
}
```

Headers: `Locally-Event` (the action) and `Locally-Signature: t=<unix time>,v1=<hex>`, where `<hex>` is the
HMAC-SHA256 of `<t>.<raw body>` with the webhook's secret (`whsec_…`, shown once, stored encrypted). Receivers
should check the signature and reject old `t` values. Outside local development, addresses must be `https://`
and resolve to public IPs when saved. Redirects are not followed: any response other than `2xx`, a `3xx`
included, is a failed attempt and is retried.

Every delivery attempt is logged in `webhook_deliveries` (event, attempt number, success, response status or
connection error, duration), and the Webhooks page lists the newest 20 per webhook. It is an operational log
like `failed_jobs`, written by the job and not audited; a TTL index removes entries after 30 days.

### Slack channel

**Implemented** (RF-18). The same page connects a Slack channel: a channel name, the channel's Slack
[incoming webhook](https://api.slack.com/messaging/webhooks) address, and the same event groups. It is a
`webhooks` document with `type: "slack"`, `channel` (`#name`, for display) and no `url`; the generic payload,
signature and address rules above are unchanged for every other webhook. `DeliverWebhook` posts Slack a message
instead of the audit event, after the same commit:

```text
*Checkout* · `translation.updated` · <https://…/review?locale=pt-BR|checkout:button.pay (pt-BR)> by Ana
```

- **Links.** `translation.*` events with a language link to the review queue for that language, `key.*` events
  to the editor searching for the key, anything else to the project. Project name, action, key label, language
  and actor are escaped for Slack (`&`, `<`, `>`), so a key or name cannot mention `@here` or forge a link.
- **The address is a credential.** It is kept in the encrypted `secret` field, accepted only as
  `https://hooks.slack.com/services/…` (so the server posts nowhere else), never sent to the browser, never in
  the audit event (the subject label is `Slack #name`; changes list `channel` and `events`) and never flashed
  back to the form after a failed validation. The delivery log and the job's exceptions (which reach
  `failed_jobs` and error reporting) carry only the status, `HTTP <status>` or `Connection failed`.
- **Retries.** A try for an event this channel already received successfully sends nothing, so Slack shows each
  event once. A `429` releases the job for Slack's `Retry-After` (30 seconds without one). `403`, `404` and
  `410` mean the webhook was removed or the channel archived: the job fails at once instead of retrying. Other
  failures retry with the usual backoff.
- **Disconnect.** Deleting the Slack row removes the address; deliveries still queued find nothing and send
  nothing.

**Decided** (RF-18): incoming webhooks rather than a Slack app with a bot token. The channel is fixed when the
webhook is created in Slack, so the channel name stored here is a label and is not sent; choosing channels from a
list would need a Slack app with OAuth, which nothing else needs yet.

## GitHub pull requests

**Implemented** (RF-10). A project connects one GitHub repository, base branch and file layout (Settings →
GitHub pull requests). Approved translations then go to one pull request against the base branch, kept up to
date by Locally until someone merges or closes it; the next approval after that opens a new one. It is the
reverse of `locally pull` in CI. Off until the server has a GitHub App (`GITHUB_APP_*` in `.env.example`).

**Setup, done once by whoever runs the server.** Create a GitHub App with repository permissions _Contents:
read and write_ and _Pull requests: read and write_, and the callback URL `APP_URL/github/callback`. Put its ID,
slug, private key and OAuth client ID and secret in `GITHUB_APP_*`. Install it on the repositories that should
receive pull requests. Automated tests use a fake GitHub (`tests/Support/FakeGitHub.php`); nothing here has
been run against github.com by the test suite.

**Connecting** (`GitHubController`, `ConnectGitHub`). The form takes `owner/name`, a base branch, a path with
`{locale}` once (`lang/{locale}.json`) and an export format. The server checks them, then sends the person to
GitHub's sign-in with a one-time `state` kept in their session. The callback exchanges the code for the
person's token, asks GitHub which app installations that person can reach, and binds the one through which
that person can push to the repository; then it checks the base branch through the installation. So nobody
can bind a repository they cannot write to on GitHub, even if the app is installed there. The person's token is used for that check
only and is never stored. `github_connections` keeps the installation ID, never a token: each sync asks for a
one-hour installation token signed with the app's private key. `github.connected` and `github.disconnected`
record the repository, branch, path and format.

- **Layout.** Letters, digits, `.`, `_`, `-` and `/` only. No empty, `.`, `..` or `.git` parts, and no
  leading `/`. The path is checked again after `{locale}` is filled in, so no language file is written outside
  the layout.
- **What is written.** One file per target language with at least one approved text (`approved` or `outdated`,
  `ExportTranslations::approvedFile`), main only, without fallback texts. Drafts, reviewed texts and branch work
  never reach the repository. The base language file belongs to the developers, so Locally never writes it.
- **Batching and order.** `ApproveTranslation` queues `SyncGitHub` once its transaction commits, with a delay of
  `GITHUB_BATCH_SECONDS` (60). The job is unique per connection until it starts (`ShouldBeUniqueUntilProcessing`),
  so the approvals of that window go into one commit. An approval during a run queues the next run.
  `WithoutOverlapping` per connection means two runs never push at once.
- **Reconciling** (`SyncGitHubPullRequest`). Every run starts from what GitHub holds now, not from what an earlier
  run did. It looks for the open pull request from `locally/<project slug>` into the base branch. It compares
  each file's git blob SHA with that branch (the base branch when no pull request is open). It commits only the
  files that differ, in one commit. With no difference it does nothing, so repeated or retried runs repeat
  nothing. With no open pull request, it starts the branch again from the base branch and opens one. An open
  pull request gets a fast-forward commit, so commits others pushed to it are kept. A pull request GitHub opened
  without Locally recording it (a run that failed halfway) is adopted, not opened twice.
- **Audit.** `github.pull_request_opened` (the number before and after, and the files) and
  `github.pull_request_updated` (the files), by the `system` actor.
- **Failures.** GitHub errors retry with backoff (30 s, 2, 10 and 30 minutes). The connection's `last_error`, shown
  in settings, holds only the step and HTTP status. A removed installation (`404` when asking for a token) or a
  suspended one (`403` saying so) marks the connection `revoked` and records `github.revoked` once. Nothing is sent
  after that, and approvals stop queueing syncs until someone disconnects and connects again. A `401` (the
  app's key was rejected) and other `403`s (rate limits) are failures that retry; they do not end the connection.
- **Disconnect.** Deletes the connection; an open pull request stays on GitHub.

**Decided** (RF-10): a GitHub App with a sign-in check rather than personal access tokens. No credential is stored
per project, and the binding is limited to repositories the connecting person can reach. The pull request carries
whole files rendered like an export rather than line patches. Texts edited in the repository are overwritten by
the next sync of that file, because Locally is the source of the target languages.

The daily review digest goes to each team's owners and admins, listing the projects with translations waiting
for review (`draft`, `reviewed`, `outdated`). Teams with nothing waiting get no e-mail. Each person can turn
it off in profile settings or with the signed one-click link in the e-mail (`users.review_digest = false`; a
personal preference, so not audited). Mention e-mails work the same way (`users.mention_emails = false`, link `mentions.unsubscribe`); see
[comments](data-model.md#comments).

## Errors

| Situation                   | Web (Inertia)                              | API                         |
| --------------------------- | ------------------------------------------ | --------------------------- |
| Validation failed           | Redirect back with errors under each field | `422` with field errors     |
| Not a member or not allowed | `403` page                                 | `403`                       |
| Version conflict            | Editor shows both values                   | `409` with current document |
| Not found or soft-deleted   | `404` page                                 | `404`                       |
| Rate limited                | Not applied                                | `429` with `Retry-After`    |

API error bodies follow [the API docs](../api/README.md#errors).
