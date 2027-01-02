<div align="center">

<img src="public/favicon.svg" alt="Locally" width="56" height="56">

# Locally

**Translations, close to your code.**

An open source translation management system. Keep your app's strings in one place,<br>
translate them per locale, review them, and ship them to your apps through one API.

[![tests](https://github.com/joaomarcosns/locally/actions/workflows/tests.yml/badge.svg)](https://github.com/joaomarcosns/locally/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![React 19](https://img.shields.io/badge/React-19-61DAFB?logo=react&logoColor=black)
![MongoDB](https://img.shields.io/badge/MongoDB-8-47A248?logo=mongodb&logoColor=white)

[Features](#features) · [Quick start](#quick-start) · [Documentation](docs/README.md) · [Roadmap](#roadmap)

<br>

<img src="docs/images/editor.png" alt="The translation editor: keys, base text, the target language and each translation's review state" width="900">

</div>

> [!NOTE]
> Locally is in early development. The web app, the public API and the CLI work end to end; see the
> [roadmap](#roadmap) for what comes next.

## Features

- **Translation editor.** One table per target language with search, tag chips and filters by state
  (missing, draft, reviewed, approved, outdated) and namespace. Edit inline with <kbd>Enter</kbd> to save,
  <kbd>Esc</kbd> to cancel and <kbd>Tab</kbd> to go on to the next language. Cursor pages and a virtualised
  table keep projects with tens of thousands of keys fast. Project cards show each language's progress.
- **Key panel.** Click a key to see its description, tags and maximum length (one for every platform, or
  separate iOS, Android and web limits), its full history with
  "Restore this text", the glossary terms its text uses, and translation memory: approved translations of
  the same or a similar text elsewhere in the team, with a match score, usable with one click.
- **Quality checks.** Warnings for texts longer than the key's strictest length limit (naming the platforms;
  Apple, Android and JSON exports report texts over their platform's limit), for leading or trailing
  spaces, end punctuation, HTML or Markdown tags, numbers and links that differ from the base text, and for
  doubled spaces.
- **ICU messages.** Variables, plurals and selects such as `{count, plural, one {# item} other {# items}}`
  are validated on save, and each key shows the variables it expects. For plurals, the editor lists the forms
  each language needs (Russian has four, Japanese one) and can insert a template with all of them.
- **Review workflow.** Base-language saves are approved; other saves become drafts. A review queue per
  language lets reviewers approve or edit them, oldest first, one at a time or a selection at once, and
  return a selection to its translators for correction. When the base text changes, translations
  become outdated. Review can be required or optional per project. API tokens can mark drafts `reviewed`
  for a second pass, and a daily e-mail tells reviewers what is waiting.
- **Language access per member.** Owners and admins can limit a member to some of a project's languages.
- **AI suggestions.** "Generate with AI" fills the empty languages of a new key from its base text. A team
  owner picks the provider: Claude, OpenAI, Google Gemini, Mistral, or a self-hosted Ollama server.
  Keys are stored encrypted and never sent back to the browser. "Translate missing" fills every empty text
  of a language in bulk, after showing how many keys and roughly how many tokens it will use. AI output is
  always saved as drafts, so it goes through review like anything else.
- **Screenshots.** Attach pictures of where a text appears, so translators see the context in the key's
  side panel, by hand or from your app in development with `locally-js`.
- **Comments.** Ask and answer questions on a key, and mention teammates with `@` so they get an e-mail
  (each person can turn mention e-mails off).
- **Glossary.** Terms with an agreed translation per language (or "keep as is"). Translators see them next
  to each key, and every AI request follows them.
- **Import and export.** Bring in the files you already have (JSON, flat JSON, Android XML, Apple
  `.strings`, XLIFF, Flutter ARB, gettext PO) without overwriting existing texts unless you ask to, preview what a file would
  create, change and reject before running it, and choose a side where the file and Locally both changed a
  text since the last import. Download any language in the same formats, or every language as a ZIP sent by
  e-mail.
- **Public REST API.** `/api/v1` for apps, CLIs, CI pipelines and agents: pull translations with ETags,
  push keys, update texts with version checks, run imports, and delete or restore keys. Project tokens
  carry only the scopes they need and can be revoked at once.
- **CLI.** `locally pull` and `locally push` sync your repository's language files with a project, in one
  line each in CI, and `locally scan` fails a pull request whose code uses a key the project lacks. See [`packages/cli`](packages/cli/README.md).
- **Delivery link (over the air).** A public, read-only URL per language that apps fetch at runtime, so
  approved texts reach users without a new release. No token in the app; the link can be replaced or turned
  off at any time. Freeze named versions (`?release=v2.3`) so an older app keeps the texts it shipped with.
  SDKs for [JavaScript and React](packages/js/README.md) and [Flutter](packages/flutter/README.md) add caching
  and offline fallback.
- **Translation branches.** Keys added on a feature branch stay apart from the main set: switch branches in
  the editor or with `--branch` in the CLI, merge into main with a choice per conflict, or delete a branch.
- **Fallback languages.** Map a language to another (`pt-PT` to `pt-BR`); export, the delivery link and the
  SDKs fill missing texts from it, and the editor shows which texts come from the fallback.
- **Live presence.** See who else has a key open while you edit it (needs a Laravel Reverb server; off
  without one).
- **Progress over time.** A weekly chart per language of translated and approved texts, with the period's
  contributors, built from the audit log.
- **GitHub pull requests.** Connect a repository and Locally opens or updates one pull request with the
  changed language files when translations are approved.
- **Figma plugin.** Import a frame's texts as keys, and apply each language to a copy of the frame. See
  [`packages/figma`](packages/figma).
- **Webhooks and Slack.** Signed HTTPS calls to your services, or a Slack channel message linking to the key or the review queue, when texts, keys, imports or project settings change.
- **Audit log and activity feed.** Every change records who made it (a person or an API token), when, and
  what it was before and after, for project and team changes. Events are insert-only; each project has a
  filterable activity feed, and owners and admins see a team-wide one.
- **Safe concurrent editing.** Every edited document carries a version. If two people edit the same
  translation, the second save gets a conflict instead of overwriting the first.
- **Teams and roles.** Owners, admins and members, invitations by email, and one workspace per team.
- **Account security.** Two-factor authentication, passkeys, and email verification.
- **English and Brazilian Portuguese interface.** The language follows the browser.

## Screenshots

<table>
  <tr>
    <td width="50%"><img src="docs/images/new-key.png" alt="The New key dialog with namespace, key, base text, context and the target languages"></td>
    <td width="50%"><img src="docs/images/review.png" alt="The review queue with drafts to approve per language"></td>
  </tr>
  <tr>
    <td align="center"><b>New key</b>: base text, context, and the other languages in one step</td>
    <td align="center"><b>Review queue</b>: approve or edit drafts per language</td>
  </tr>
  <tr>
    <td width="50%"><img src="docs/images/ai-providers.png" alt="Team settings listing the AI providers Claude, OpenAI, Google Gemini, Mistral and Ollama"></td>
    <td width="50%"><img src="docs/images/dashboard.png" alt="The team dashboard with projects and setup steps"></td>
  </tr>
  <tr>
    <td align="center"><b>AI providers</b>: one per team, set up by an owner or admin</td>
    <td align="center"><b>Dashboard</b>: the team's projects at a glance</td>
  </tr>
  <tr>
    <td width="50%"><img src="docs/images/import.png" alt="The Import and export page with file, format, language, namespace and the existing-texts option"></td>
    <td width="50%"><img src="docs/images/activity.png" alt="The project activity feed with filters and changes grouped by day"></td>
  </tr>
  <tr>
    <td align="center"><b>Import and export</b>: bring in the JSON or XML files you already have</td>
    <td align="center"><b>Activity</b>: who changed what, and when</td>
  </tr>
</table>

## Tech stack

| Layer    | Technology                                                                           |
| -------- | ------------------------------------------------------------------------------------ |
| Backend  | PHP, Laravel 13, Fortify (authentication), Pest, PHPStan                             |
| Frontend | React 19, Inertia 3, TypeScript, Tailwind CSS 4, shadcn/ui, Wayfinder (typed routes) |
| Data     | MongoDB 8 as a replica set (`mongodb/laravel-mongodb`), Redis for the cache          |
| AI       | `anthropic-ai/sdk` for Claude; the other providers through their HTTP APIs           |

Why MongoDB only is explained in [decision 0001](docs/decisions/0001-mongodb-only.md).

## Quick start

### Requirements

- PHP 8.4 or newer with the `mongodb` extension (`pecl install mongodb`)
- Composer and Node.js 22
- Docker, for MongoDB, Redis and Mailpit

### Install

```bash
git clone https://github.com/joaomarcosns/locally.git
```

```bash
cd locally
```

```bash
docker compose up -d --wait
```

```bash
composer run setup
```

`composer run setup` installs the PHP and JavaScript dependencies, creates `.env` from `.env.example`,
generates the app key, creates the collections and indexes, and builds the frontend.

### Run

```bash
composer run dev
```

This starts the app, the queue worker, the logs and Vite together. Then open:

| URL                            | What                                      |
| ------------------------------ | ----------------------------------------- |
| http://localhost:8000          | Locally                                   |
| http://localhost:8026          | Mailpit, to read the emails the app sends |
| http://localhost:8000/docs/api | Generated API reference                   |

To create a test user (`test@example.com`, password `password`), run `php artisan db:seed`.

### Run in production

`docker compose -f compose.prod.yaml up -d --build` runs the app, queue worker, scheduler, MongoDB and Redis on
one server, with `/health` for monitors and optional Sentry. See [self-hosting](docs/guides/self-hosting.md).

### AI suggestions (optional)

Each team sets up its own provider under **Settings → Teams → your team → AI translation**. To give
every team a default, set `ANTHROPIC_API_KEY` in `.env`. On shared, multi-tenant installs set
`AI_ALLOW_OLLAMA=false`: Ollama lets a team admin make the server call any URL. See
[backend configuration](docs/architecture/backend.md#configuration).

### Use the CLI (optional)

Add `locally.json` to your app's repository, set `LOCALLY_TOKEN` to an API token, and run:

```json
{
    "url": "http://localhost:8000",
    "project": "checkout-app",
    "path": "src/locales/{locale}.json"
}
```

```bash
npx locally-cli pull
```

`npx locally-cli push` uploads the base-language file and waits for the import, and `npx locally-cli scan`
lists keys your code uses that the project lacks (and keys nothing uses). See
[`packages/cli`](packages/cli/README.md).

### Use the API (optional)

Create a token in the project settings, under **API access → API tokens**. It is shown once; Locally stores only its hash.

<img src="docs/images/api-tokens.png" alt="The API tokens page with the token name, its scopes and the active tokens" width="720">

Then pull a language as a JSON file:

```bash
curl -H "Authorization: Bearer $LOCALLY_TOKEN" "http://localhost:8000/api/v1/projects/checkout-app/locales/pt-BR/translations?format=json"
```

The app serves the developer docs at `/docs`: step-by-step guides for
[Laravel](docs/guides/laravel.md), [React, Next.js and Node](docs/guides/javascript.md),
[Flutter](docs/guides/flutter.md), [Android](docs/guides/android.md), [iOS](docs/guides/ios.md) and
[CI/CD](docs/guides/ci.md), every [error](docs/guides/errors.md) with what to do about it, and the
[API reference](docs/api/README.md). Every API error links to its section.

<img src="docs/images/docs.png" alt="The developer docs page with the guides in the sidebar and the errors reference" width="720">

## Development

| Task                                     | Command               |
| ---------------------------------------- | --------------------- |
| Backend tests                            | `php artisan test`    |
| PHP formatting, static analysis, tests   | `composer test`       |
| Fix PHP formatting                       | `composer lint`       |
| Frontend lint and format check           | `npm run check`       |
| Frontend type check                      | `npm run types:check` |
| End-to-end tests (after `npm run build`) | `npm run e2e`         |
| Lint, types, app and package tests       | `composer ci:check`   |

GitHub Actions builds the frontend once per workflow run. The checks and Playwright jobs restore
the same assets, generated Wayfinder files and installed dependencies. Each job creates its own
application key and starts its own MongoDB instance. A third job audits both lockfiles in parallel
with the tests.

Business logic lives in Actions (`app/Actions`), and every Action that changes data records an audit
event. Read [`AGENTS.md`](AGENTS.md), the working agreement for humans and AI agents, before your first
change.

## Documentation

| Document                                               | Covers                                                 |
| ------------------------------------------------------ | ------------------------------------------------------ |
| [Architecture overview](docs/architecture/overview.md) | Components and how a request flows through them        |
| [Data model](docs/architecture/data-model.md)          | Collections, document shapes, indexes, concurrency     |
| [Audit log](docs/architecture/audit.md)                | What is recorded and how it stays immutable            |
| [Backend](docs/architecture/backend.md)                | Laravel layers, MongoDB, authentication, configuration |
| [Frontend](docs/architecture/frontend.md)              | Pages, the editor, typed routes, interface language    |
| [Public API](docs/api/README.md)                       | The contract for apps, CLIs, CI pipelines and agents   |
| [Integration guides](docs/guides/getting-started.md)   | Laravel, React/Node, Flutter, Android, iOS, CI; errors |
| [Decisions](docs/decisions/)                           | Why the big choices were made                          |

## Roadmap

Built: authentication, teams, projects and languages, the editor, ICU validation, the review queue with the
`reviewed` state, AI suggestions and batch translation, the glossary and translation memory, key screenshots (also captured by the JS SDK in development), comments with mentions (mention e-mails can be turned off), key history,
tags, maximum lengths and quality checks, language access per member, fallback languages, the audit log and activity feed,
a weekly progress chart per language built from the audit log, translation branches (switch in the editor, `--branch` in the CLI, merge into main with conflict choices, delete), import (with a preview and conflict choices) and export (one language, or every language as a ZIP by e-mail), the public REST API, the CLI, the delivery link, webhooks and Slack channel messages with a delivery
log, GitHub pull requests with approved translations, a Figma plugin that imports frame texts and applies each language to a copy of the frame, and the daily review e-mail with a one-click opt-out.

Open, as recorded in [`docs/`](docs/README.md):

- [ ] A search index for translation memory on teams with more than 20,000 approved keys
- [ ] Paging in the webhook delivery log (today: the newest 20 attempts)
- [ ] Glossary matching on whole words (today: `cart` also matches `carts`)
- [ ] GitHub connections for accounts with more than 100 app installations or 100 repositories per installation

## Contributing

Issues and pull requests are welcome. Run `composer ci:check` before opening a pull request, and keep
the docs in step with the code: when you build something marked **Planned**, change its marker to
**Implemented**.

## License

[MIT](LICENSE)
