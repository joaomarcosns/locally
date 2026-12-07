# Backend

The backend is one [Laravel for Go](../decisions/0003-laravel-for-go.md) application (Go 1.27, `go.laravel.com`
v0.2) serving both the Inertia web app and the JSON API. Every collection lives in MongoDB through the
community package `github.com/reusserdesign/laravel-go-mongodb`; there is no SQL driver
([decision 0001](../decisions/0001-mongodb-only.md)).

## Layers

**Implemented** for the scaffold (routes, handlers, models), **Planned** for actions and audit.

```mermaid
flowchart LR
    req[HTTP request] --> mw[Middleware<br/>session auth, team membership,<br/>rate limit, request id]
    mw --> h[Handler]
    h --> val[r.Validate<br/>typed request body]
    h --> pol[Policy<br/>auth.Ability]
    h --> act[Action function]
    act --> doc[document package<br/>MongoDB]
    act --> audit[Audit recorder]
    act --> job[Job]
    h --> res[Inertia page<br/>or JSON]
```

| Layer | Lives in | Does | Never does |
|---|---|---|---|
| Routes | `routes/web.go`, `routes/api.go` | Map URLs to handlers and middleware groups. | Logic. |
| Middleware | `bootstrap/app.go`, domain packages | Session auth (`auth.Session[models.User]`), team membership, request id. | Business rules. |
| Handler | `handlers/<resource>` | Glue: validate with `r.Validate`, authorize, call one action, shape the response. Standard verbs only (`Index`, `Show`, `Store`, `Update`, `Destroy`). | Write documents or hold business rules. |
| Action | Domain package, e.g. `translations/` | One use case: rules, writes, audit event, transaction. | Read the request or return HTTP responses. |
| Model | `models/` | Document structs and their queries. | Write audit events or call actions. |
| Provider | `providers/` | Adapters the framework calls, such as the auth user provider `providers.Users`. | Business rules. |
| Job | `jobs/` | Long or retryable work (imports, mail). Calls actions. | Write documents directly. |

Actions receive an explicit `Actor` value (user, API token, or system) instead of reading
`models.CurrentUser(ctx)`. The same action then serves the web app, the API, queued jobs, and console
commands, and the audit event always knows who acted.

### Milestone order

1. Build the audit recorder and the `audit_events` collection.
2. Build authentication pages (login, registration, email verification) and teams on MongoDB, each write in
   an audited action.
3. Build projects, keys, the editor, and the API on top.

Auditing team changes later would mean touching every team flow twice, so the recorder comes first.

## MongoDB integration

**Implemented.** `bootstrap.Mongo()` registers the package with the application's migrations:

```go
func Mongo(configure ...func(cfg *mongodb.Config)) *mongodb.Mongo {
	return mongodb.New(append([]func(cfg *mongodb.Config){func(cfg *mongodb.Config) {
		cfg.Migrations = migrations.All
	}}, configure...)...)
}
```

### Models and documents

Models are plain structs read and written with the `document` package:

```go
user, err := document.Find[models.User](ctx, id)
user, err := document.Query[models.User]().WhereEq("email", email).First(ctx)
err := document.Create(ctx, &user)
err := document.Update(ctx, &user, mongodb.Values{"password": hash})
```

IDs are strings (ObjectId hex). `providers.Users` implements the framework's `auth.Users[User]` and
`auth.EmailVerifier[User]` interfaces on top of `document`, so session login, remember-me, password reset, and
email verification read and write MongoDB. A missing document comes back as `nil, nil` through `auth.Found`.

Factories from `database/factories` only build structs (`factories.User.Make`): their `Create` writes to SQL.
Seeders store the result with `document.Create`.

### Migrations

Migrations are Go functions listed in `database/migrations/migrations.go` (`migrations.All`). They create
collections, indexes, and validators; fields are not declared.

| Migration | Creates |
|---|---|
| `2026_12_07_000000_create_users_collection` | `users` with a unique index on `email`. |
| `2026_12_07_000001_create_session_and_cache_ttl_indexes` | TTL indexes on the session and cache collections. |

```bash
laravel mongodb:migrate
laravel mongodb:migrate:status
```

The framework's own `laravel migrate` targets SQL and is not used.

### Configuration

```dotenv
DATABASE_URL=
MONGODB_URI=mongodb://127.0.0.1:27017/locally?replicaSet=rs0

SESSION_DRIVER=mongodb
CACHE_STORE=mongodb
QUEUE_CONNECTION=mongodb
```

`DATABASE_URL` stays empty: the framework then boots without a SQL database.

**Open question:** failed jobs are kept by the framework's failed-job store, which is SQL. With no SQL driver,
a job that fails for good is not stored. Either the package grows a MongoDB failed-job store or Locally adds
one.

### Local setup

**Implemented.** MongoDB must run as a replica set because transactions (used by every audited write) need
one. `compose.yaml` runs MongoDB 8 as the single-node replica set `rs0`, initiates it on first start, and keeps
data in the `mongo-data` volume:

```bash
docker compose up -d --wait
```

It listens on `127.0.0.1:27017` only. The replica set member is registered as `localhost`, because the app runs
on the host, not in Docker. To start from an empty database, `docker compose down -v` removes the container and
its volume.

Local MongoDB has no authentication yet. **Planned:** the two database users described in
[audit log: immutability](audit.md#immutability), created by the same Compose setup.

The same Compose file runs **Mailpit**, which catches every email the app sends so nothing reaches a real
inbox (SMTP on `127.0.0.1:1026`, inbox at `http://localhost:8026`). Laravel for Go ships `log`, `resend`, and
`ses` mailers but no SMTP one, so Locally adds `mails.SMTP` and registers it as the `smtp` mailer in
`bootstrap/app.go`. `.env.example` selects it with `MAIL_MAILER=smtp`, `MAIL_HOST=127.0.0.1`,
`MAIL_PORT=1026`. It sends without authentication or TLS: fit for Mailpit only. Tests use `MAIL_MAILER=log`.

### Testing

`tests.New(t)` boots the application with `bootstrap.Mongo(mongodbtest.Database(t))`: each test gets its own
fresh database, in memory by default. Every test lives under `tests/`: HTTP feature tests in `tests/feature`,
unit tests in a folder named after the package they test (`tests/providers`), using `mongodbtest.Context(t)`
directly. Tests use only exported names, so they never need to sit next to the code.

To run against a real server (what CI does), set the test URI; each test still gets its own database:

```bash
LARAVEL_GO_MONGODB_TEST_URI="mongodb://127.0.0.1:27017/?replicaSet=rs0" go test ./...
```

Use the real server for anything that depends on transactions or index behaviour.

## Continuous integration

**Implemented.** `.github/workflows/tests.yml` runs on pushes to `main` and on pull requests. It starts
MongoDB from `compose.yaml` (`docker compose up -d --wait mongo`), then runs `gofmt`, `go vet ./...`,
`go test ./...` against that server, `npm run types:check`, and `npm run check`.

## Authentication and authorization

**Partly implemented.** Session authentication and the MongoDB user provider are in place; the login,
registration, and verification pages are **Planned**. Two-factor authentication, passkeys, and teams, which
the PHP starter kit provided, are **Planned** and must be rebuilt.

| Caller | Authenticates with | Implemented by |
|---|---|---|
| Browser | Session cookie after login | `auth.Session[models.User]` middleware, `providers.Users` provider |
| Machine (CLI, CI, app, agent) | `Authorization: Bearer lcl_...` project token | Planned: custom middleware reading `api_tokens` |

Authorization runs in two steps:

1. **Team membership.** Middleware checks that the user belongs to the team in the URL and, optionally, has a
   minimum role.
2. **Resource policy.** An `auth.Ability` decides the specific action. For API tokens, the policy checks the
   token's project and scopes instead of a user role.

## Queues and jobs

**Planned.** Work that can take longer than a request or must survive a failure runs on the queue
(`QUEUE_CONNECTION=mongodb`):

| Job | Why queued |
|---|---|
| Import translations | A file with thousands of keys; runs in batches with per-batch transactions. |
| Invitation, password reset, and verification mail | Keeps requests fast; retries on provider errors. |

Exports are not queued: the API serves one locale per request, which is fast enough with the export index.
**Open question:** a bulk "download all locales as an archive" feature, which would need a job and a place
to keep the file.

Jobs call actions and pass the system actor or the user who started them.

## Errors

| Situation | Web (Inertia) | API |
|---|---|---|
| Validation failed | Redirect back with errors under each field | `422` with field errors |
| Not a member or not allowed | `403` page | `403` |
| Version conflict | Editor shows both values | `409` with current document |
| Not found or soft-deleted | `404` page | `404` |
| Rate limited | Not applied | `429` with `Retry-After` |

API error bodies follow [the API docs](../api/README.md#errors).
