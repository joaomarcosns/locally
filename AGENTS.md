# Working on Locally

Locally is an open source translation management system built with Laravel for Go, Inertia 3, React 19,
TypeScript, and MongoDB. This file is the working agreement for anyone changing the code, human or AI agent.
The design lives in [`docs/`](docs/README.md); read the relevant page before changing behaviour.

## Current state

The repository is the Laravel for Go scaffold running entirely on MongoDB (users, sessions, cache, queue) through
`github.com/reusserdesign/laravel-go-mongodb`. There is no SQL driver. Everything in `docs/` marked **Planned**
is not built yet, including login and registration pages, teams, and all translation features. See
[decision 0003](docs/decisions/0003-laravel-for-go.md) for the known gaps.

## Commands

| Task | Command |
|---|---|
| Start MongoDB (single-node replica set) and Mailpit | `docker compose up -d --wait` |
| Read emails sent by the app locally | Open `http://localhost:8026` (Mailpit, `MAIL_MAILER=smtp`) |
| Run MongoDB migrations | `laravel mongodb:migrate` (status: `laravel mongodb:migrate:status`) |
| Run app, queue worker, and Vite together | `npm run dev` |
| Run app commands | `laravel <command>` (e.g. `laravel route:list`), or `go run . <command>` |
| Tests, in-memory MongoDB | `go test ./...` (filter: `go test ./tests/feature -run Name`) |
| Tests against the local MongoDB (what CI runs) | `LARAVEL_GO_MONGODB_TEST_URI="mongodb://127.0.0.1:27017/?replicaSet=rs0" go test ./...` |
| Vet and format Go | `go vet ./...`, `gofmt -w .` |
| Frontend type check | `npm run types:check` |
| Frontend lint and format | `npm run check` / `npm run check:fix` |
| Build frontend assets | `npm run build` |

Before declaring a change done, run what CI runs (`.github/workflows/tests.yml`): `gofmt -l .` (no output),
`go vet ./...`, `go test ./...` against MongoDB, `npm run types:check`, `npm run check`.

## Rules

1. **MongoDB only.** Never register a SQL driver or use `laravel migrate`. Read and write with the `document`
   package; add indexes in a migration listed in `database/migrations/migrations.go`. Factories only build
   structs (`Make`); store them with `document.Create`. See [backend](docs/architecture/backend.md#mongodb-integration).
2. **Business logic lives in actions**, in domain packages. Handlers validate, authorize, call one action, and
   return a response. See [backend layers](docs/architecture/backend.md#layers).
3. **Every action that changes data records an audit event** in the same transaction, and its test asserts the
   event. Never write to `audit_events` anywhere else, and never update or delete an audit event. See
   [audit log](docs/architecture/audit.md).
4. **Writes to edited documents are version-checked.** Use the document's `version`; return a conflict instead
   of overwriting. See [concurrency](docs/architecture/data-model.md#concurrency).
5. **Actions take an explicit actor.** Do not call `models.CurrentUser` inside an action.
6. **Shape props and API responses explicitly.** Do not send raw documents with secrets to the browser or API
   clients; mark secret fields `json:"-"`.
7. **Keep docs in step.** When you build a Planned item, change its marker to Implemented and correct any detail
   that changed. When you make a decision the docs leave open, record it where the open question was.
8. **Ask instead of guessing** when the docs mark something as an open question and your change depends on it.
9. **No secrets in the repository.** Use placeholders in docs and `.env.example`.
10. **English** for code, comments, commit messages, and documentation.

## Laravel for Go conventions

- Never guess framework APIs from Laravel PHP or other Go frameworks. Use the `writing-laravel-go-apps` skill
  to read the docs for the installed `go.laravel.com` version.
- Match sibling files. Organize by domain; keep a model's policy next to the model.
- Keep handlers resource-oriented with standard verbs (`Index`, `Show`, `Create`, `Store`, `Edit`, `Update`,
  `Destroy`). An operation that does not fit becomes a sub-resource handler package.
- Write direct, idiomatic Go: clear domain names, short functions, no speculative repositories or wrappers.
  Comment only a non-obvious why.
- Put every test under `tests/`, never next to the code: `tests/feature` for HTTP, `tests/<package>` for unit
  tests (external `<package>_test` packages using exported names only).
- Test app behaviour: HTTP feature tests through `tests.New(t)` with subsystem fakes (`queuetest.New`,
  `mailtest.New`), jobs and listeners tested directly. Do not test the framework.

## Skills

Load the relevant skill under `.agents/skills/` when working on these areas:

- `writing-laravel-go-apps`: framework docs, application structure, handlers, actions, Go style.
- `database-and-models`: models, queries, migrations, factories. Written for SQL; apply rule 1 on top.
- `validation-and-input`: typed request bodies (`r.Validate`), query structs, validation rules.
- `auth-and-authorization`: session auth, `models.CurrentUser`, `auth.Ability` policies.
- `queues-and-workflows`: jobs, workflows, events, listeners, schedule.
- `testing-laravel-go-apps`: feature tests, fakes, testing jobs and scheduled code.
- `inertia-frontend`: Inertia v3 + React + TypeScript pages, forms, shared props, Vite Plus.
- `upgrading-laravel-go`: upgrading `go.laravel.com`.

## Where things are

| Path | Contains |
|---|---|
| `bootstrap/app.go` | Application options: packages (MongoDB), routes, middleware, user provider, seeders, jobs. |
| `routes/` | `web.go`, `api.go`, `channels.go`. |
| `handlers/` | Request handlers, one package per resource. |
| `models/` | Document structs and `CurrentUser`. |
| `providers/` | Framework adapters: `Users`, the MongoDB auth user provider. |
| `database/migrations` | MongoDB migrations (`migrations.All`). |
| `database/seeders`, `database/factories` | Seed data; factories build structs only. |
| `mails/` | Mail transports; `SMTP` delivers to Mailpit locally. |
| `jobs/`, `events/`, `listeners/`, `commands/` | Queue, events, console commands, schedule. |
| `resources/js/pages` | Inertia pages. |
| `tests/` | Every test: `tests.New(t)`, `tests/feature` (HTTP), `tests/<package>` (unit tests of that package). |
| `compose.yaml` | Local MongoDB replica set and Mailpit. |
| `docs/` | Architecture, API contract, decisions. |
