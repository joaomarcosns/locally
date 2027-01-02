# Working on Locally

Locally is an open source translation management system built with Laravel 13, React 19, Inertia 3, and
MongoDB. This file is the working agreement for anyone changing the code, human or AI agent. The design lives
in [`docs/`](docs/README.md); read the relevant page before changing behaviour.

## Current state

Locally runs on MongoDB, with the cache in Redis ([decision 0001](docs/decisions/0001-mongodb-only.md)). Built on
top of the starter kit (authentication, 2FA, passkeys, teams): projects and languages, the translation editor, ICU
validation, live key presence (Reverb, off without it), the review queue with bulk review, AI suggestions and batch
translation, the glossary and translation memory, key screenshots, comments, key history, the audit log (project and
team events) with project and team-wide activity feeds, the progress chart, translation branches, fallback
languages, import with conflict choices and export (including a ZIP of every language), the public REST API under
`/api/v1`, the CLI and the JavaScript and Flutter SDKs, the delivery link with releases, webhooks and Slack channel
messages with a delivery log, GitHub pull requests with approved translations, the Figma plugin, and the daily
review e-mail. The README's [roadmap](README.md#roadmap) lists what is still open.

The `docs/` markers are the source of truth per section: **Implemented** exists in the code, **Planned** does
not. Some pages still carry an old page-level **Planned** marker; trust the section markers and the code.

## Commands

| Task                                                      | Command                                                                           |
| --------------------------------------------------------- | --------------------------------------------------------------------------------- |
| Start MongoDB (replica set), Redis, and Mailpit in Docker | `docker compose up -d --wait`                                                     |
| Create collections and indexes                            | `php artisan migrate` (needs the PHP `mongodb` extension: `pecl install mongodb`) |
| Read emails sent by the app locally                       | Open `http://localhost:8026` (Mailpit)                                            |
| Browse the generated API reference locally                | Open `http://localhost:8000/docs/api` (Scramble)                                  |
| First setup                                               | `composer run setup`                                                              |
| Run app, queue, logs, and Vite together                   | `composer run dev`                                                                |
| Backend tests only                                        | `php artisan test`                                                                |
| PHP format, static analysis, and tests                    | `composer test`                                                                   |
| Fix PHP formatting                                        | `composer lint`                                                                   |
| Frontend lint and format check                            | `npm run check`                                                                   |
| Frontend type check                                       | `npm run types:check`                                                             |
| Frontend unit tests (Vitest, `resources/js/**/*.test.ts`) | `npm test`                                                                        |
| End-to-end tests in a browser (after `npm run build`)     | `npm run e2e` (first time: `npx playwright install chromium`)                     |
| Everything CI runs                                        | `composer ci:check`                                                               |

Run `composer ci:check` before declaring a change done.

## Rules

1. **Business logic lives in Actions** (`app/Actions/<Domain>`). Controllers validate, authorize, call one
   Action, and return a response. See [backend layers](docs/architecture/backend.md#layers).
2. **Every Action that changes data records an audit event** in the same transaction, and its test asserts the
   event. Never write to `audit_events` anywhere else, and never update or delete an audit event. See
   [audit log](docs/architecture/audit.md).
3. **Writes to edited documents are version-checked.** Use the document's `version`; return a conflict instead
   of overwriting. See [concurrency](docs/architecture/data-model.md#concurrency).
4. **Actions take an explicit actor.** Do not read `auth()` inside an Action.
5. **Use generated routes in React.** Import from `@/routes` or `@/actions` (Wayfinder); never hard-code URLs.
   Do not edit generated files in `resources/js/routes` or `resources/js/actions`.
6. **Shape props and API responses with Resources.** Do not send raw models or MongoDB documents to the browser
   or API clients.
7. **Keep docs in step.** When you build a Planned item, change its marker to Implemented and correct any detail
   that changed. When you make a decision the docs leave open, record it where the open question was.
8. **Ask instead of guessing** when the docs mark something as an open question and your change depends on it.
9. **No secrets in the repository.** Use placeholders in docs and `.env.example`.
10. **MongoDB cannot nest transactions.** An action called by another action does not open its own
    `DB::transaction`; its caller does. Do not use `firstOrCreate`/`createOrFirst` inside a transaction (they open
    a nested one); query, then create. IDs are strings. See [backend: models](docs/architecture/backend.md#models).
11. **English** for code, comments, commit messages, and documentation.
12. **Translate interface text.** Write UI strings in English through `t()` (`useTranslations`) or `__()`, and add
    the Portuguese line to `lang/pt_BR.json` (or `lang/pt_BR/*.php`). See
    [interface language](docs/architecture/frontend.md#interface-language). `InterfaceTranslationsTest` fails when a
    line is missing.

## Where things are

| Path                                           | Contains                                                                                   |
| ---------------------------------------------- | ------------------------------------------------------------------------------------------ |
| `app/Actions`                                  | Use cases.                                                                                 |
| `app/Http/Controllers`                         | Web controllers; API controllers live under `Api/V1`.                                      |
| `app/Http/Middleware/EnsureTeamMembership.php` | Team access check for every `{current_team}` route and the `settings/teams/{team}` routes. |
| `app/Models`                                   | Eloquent models.                                                                           |
| `app/Enums`                                    | `TeamRole`, `TeamPermission`.                                                              |
| `resources/js/pages`                           | Inertia pages.                                                                             |
| `resources/js/components/ui`                   | shadcn/ui primitives.                                                                      |
| `routes/web.php`, `routes/settings.php`        | Web routes.                                                                                |
| `routes/api.php`                               | API routes, served under `/api/v1`.                                                        |
| `tests/Feature`, `tests/Unit`                  | PHPUnit-style test classes run by Pest.                                                    |
| `lang/`                                        | Interface translations: `pt_BR.json` keyed by English text, `pt_BR/*.php` for messages.    |
| `docs/`                                        | Architecture, API contract, decisions.                                                     |
| `packages/cli`                                 | The `locally` CLI (Node, no dependencies); its tests run in `composer ci:check`.           |
| `packages/js`                                  | `locally-js`, the runtime SDK and React hook; its tests run in `composer ci:check`.        |
| `packages/figma`                               | The Figma plugin (no build step); its tests run in `composer ci:check`.                    |
| `packages/flutter`                             | The Dart/Flutter runtime SDK; not run in CI (needs the Dart SDK).                          |
