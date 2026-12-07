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

| Layer | Lives in | Does | Never does |
|---|---|---|---|
| Middleware | `app/Http/Middleware` | Resolve the team, check membership, attach request id. | Business rules. One existing exception: `EnsureTeamMembership` switches the user's `current_team_id`, which is session bookkeeping and is not audited. |
| Form Request | `app/Http/Requests` | Validate and normalise input. | Touch the database except for existence checks. |
| Policy | `app/Policies` | Decide whether the actor may do this to this resource. | Modify data. |
| Controller | `app/Http/Controllers` | Glue: validate, authorize, call one Action, shape the response. | Contain business logic or write models. |
| Action | `app/Actions` | One use case: rules, writes, audit event, transaction. | Read the request or return HTTP responses. |
| Model | `app/Models` | Persistence, casts, relationships, query scopes. | Write audit events or call other Actions. |
| Job | `app/Jobs` | Long or retryable work (imports, exports, mail). Calls Actions. | Write models directly. |

The starter kit uses Actions only partly: `app/Actions/Teams/CreateTeam.php` and `app/Actions/Fortify/*`.
Every other team flow (update, delete, switch, leave, change or remove members, create, cancel, accept, or
decline invitations) writes models directly in `app/Http/Controllers/Teams/*`. Those writes move into Actions
during the MongoDB migration milestone, because each must record an audit event and run in a transaction.
New features follow the pattern from the start, grouped by domain: `app/Actions/Projects`,
`app/Actions/Translations`, `app/Actions/ApiTokens`.

### Milestone order

1. Build `AuditRecorder` and the `audit_events` collection.
2. Port models to MongoDB and move the team flows above into audited Actions.
3. Make the existing test suite pass on MongoDB.
4. Build projects, keys, the editor, and the API on top.

This order is the builder's call made here: auditing team changes later would mean touching every team
flow twice.

Actions receive an explicit `Actor` value (user, API token, or system) instead of reading `auth()`. The same
Action then serves the web app, the API, queued jobs, and console commands, and the audit event always knows
who acted.

## MongoDB integration

**Planned.** See [decision 0001](../decisions/0001-mongodb-only.md) for why everything moves to MongoDB.

### Packages and extensions

| Requirement | Purpose |
|---|---|
| PHP extension `mongodb` (installed with `pecl install mongodb`) | Low-level driver. Not bundled with PHP. |
| `mongodb/laravel-mongodb` (5.x, supports Laravel 12 and 13) | Eloquent models, query builder, schema builder for indexes, cache and queue drivers. |

### Models

Every model extends `MongoDB\Laravel\Eloquent\Model` instead of `Illuminate\Database\Eloquent\Model`. User
extends the package's authenticatable base so Fortify keeps working.

Starter kit code that has to change, found by reading the current models:

| Today (SQL) | In MongoDB |
|---|---|
| `Team::members()` is a `belongsToMany` through the `team_members` pivot with a `role` column, using `App\Models\Membership` as the pivot model. | `members` becomes an embedded array on the team document. `Membership` becomes an embedded model. `User::teams()` queries `teams` by `members.user_id`. |
| `$user->current_team_id` is an integer foreign key. | Stores an `ObjectId`. |
| `@property int $id` docblocks and `int` type hints on IDs. | IDs are strings (ObjectId hex) in PHP. Type hints and route model binding change accordingly. |
| SQL migrations in `database/migrations` create tables and columns. | Migrations only create collections, indexes, and validators. Columns are not declared. |
| `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` are `database` (SQL tables). | Point to MongoDB. |

**Open question:** passkeys come from the separate `laravel/passkeys` package (0.3), not from Fortify. It ships
its own `Passkey` model and a SQL migration with a JSON `credential` column and a foreign key that deletes
passkeys with their user. Whether it can run on a MongoDB model, and how that cascade is replaced, must be
verified before migrating authentication.

### Configuration

The `.env` keys below are the target shape. Values are placeholders.

```dotenv
DB_CONNECTION=mongodb
MONGODB_URI="mongodb://<user>:<password>@localhost:27017/?replicaSet=rs0"
MONGODB_DATABASE=locally

SESSION_DRIVER=mongodb
CACHE_STORE=mongodb
QUEUE_CONNECTION=mongodb
```

**Open question:** confirm the exact session, cache, and queue driver names the package registers for the
version installed, and adjust the `.env` keys above in the same change.

### Local setup

**Implemented.** MongoDB must run as a replica set because transactions (used by every audited write) need
one. A single node is enough locally. `compose.yaml` at the repository root runs MongoDB 8 as the
single-node replica set `rs0`, initiates it on first start, and keeps data in the `mongo-data` volume:

```bash
docker compose up -d --wait
```

It listens on `127.0.0.1:27017` only. The local connection string is
`mongodb://localhost:27017/locally?replicaSet=rs0`. The replica set member is registered as `localhost`,
because the Laravel app runs on the host, not in Docker.

Local MongoDB has no authentication yet. **Planned:** the two database users described in
[audit log: immutability](audit.md#immutability), created by the same Compose setup.

To start from an empty database, `docker compose down -v` removes the container and its volume.

The same Compose file runs **Mailpit**, which catches every email the app sends (invitations, password resets,
verification) so nothing reaches a real inbox. `.env.example` points Laravel at it with `MAIL_MAILER=smtp`,
`MAIL_HOST=127.0.0.1`, `MAIL_PORT=1026`. Read the caught emails at `http://localhost:8026`. Host ports are
1026 and 8026 rather than Mailpit's defaults (1025, 8025) so Locally can run next to other local stacks that
already use them. Tests are unaffected: `phpunit.xml` sets `MAIL_MAILER=array`.

### Testing

Laravel's `RefreshDatabase` trait wraps each test in a SQL transaction, which does not apply to MongoDB. Tests
use a dedicated database (`MONGODB_DATABASE=locally_testing`) and clear collections between tests.

The existing tests are PHPUnit-style classes (`public function test_...`) run by the Pest runner, and each
class declares `use RefreshDatabase` itself. Replacing the trait means editing every test class, not only
`tests/Pest.php`.

**Open question:** `DatabaseTruncation`, dropping the database per test class, or a custom trait. Pick
the fastest one that keeps tests independent, and document it here.

The existing starter kit tests (94 at the time of writing) are the safety net for the migration: they must
pass against MongoDB before any new feature is built on top.

## Authentication and authorization

**Implemented** (web), **Planned** (API).

| Caller | Authenticates with | Implemented by |
|---|---|---|
| Browser | Session cookie after login, 2FA, or passkey | Laravel Fortify (starter kit) |
| Machine (CLI, CI, app, agent) | `Authorization: Bearer lcl_...` project token | Custom guard reading `api_tokens` |

Authorization runs in two steps:

1. **Team membership.** `EnsureTeamMembership` middleware (already in the starter kit) checks that the user
   belongs to the team in the URL and, optionally, has a minimum role.
2. **Resource policy.** A Policy decides the specific action. For API tokens, the policy checks the token's
   project and scopes instead of a user role.

## Queues and jobs

**Planned.** Work that can take longer than a request or must survive a failure runs on the queue:

| Job | Why queued |
|---|---|
| `ImportTranslations` | A file with thousands of keys; runs in batches with per-batch transactions. |
| Team invitation mail | Already queued (`App\Notifications\Teams\TeamInvitation` implements `ShouldQueue`). |
| Password reset and verification mail | Not queued today (Fortify's default notifications). **Planned:** queue them. |

Exports are not queued: the API serves one locale per request, which is fast enough with the export index.
**Open question:** a bulk "download all locales as an archive" feature, which would need a job and a place
to keep the file.

Jobs call Actions and pass `Actor::system()` or the user who started them. Failed jobs land in
`failed_jobs` and can be retried with `php artisan queue:retry`.

## Errors

| Situation | Web (Inertia) | API |
|---|---|---|
| Validation failed | Redirect back with errors under each field | `422` with field errors |
| Not a member or not allowed | `403` page | `403` |
| Version conflict | Editor shows both values | `409` with current document |
| Not found or soft-deleted | `404` page | `404` |
| Rate limited | Not applied | `429` with `Retry-After` |

API error bodies follow [the API docs](../api/README.md#errors).
