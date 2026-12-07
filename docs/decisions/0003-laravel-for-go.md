# 0003. Build on Laravel for Go

- **Status:** Accepted
- **Date:** 2026-12-07

## Context

Locally started on the Laravel React starter kit (PHP 8.3, Laravel 13), with authentication, 2FA, passkeys,
and teams on SQLite. Nothing Locally-specific had been built yet. The project owner prefers to build in Go
and keep the Laravel conventions and the Inertia + React frontend.

Laravel for Go (`go.laravel.com`) is the official Go port: `net/http` based, with Inertia, React, TypeScript,
Tailwind, and Vite. It ships SQL drivers only. MongoDB comes from the community package
`github.com/reusserdesign/laravel-go-mongodb`, which provides documents, a schema builder for indexes,
migrations, and MongoDB session, cache, and queue stores.

| Option | Summary | Main cost |
|---|---|---|
| A. Stay on Laravel PHP | Port the starter kit to `mongodb/laravel-mongodb`. | Not the language the owner wants to build in. |
| B. Laravel for Go + community MongoDB package | Rebuild on the Go framework now, before any product code exists. | Beta framework, young third-party package, starter-kit features to rebuild. |
| C. Another Go framework | Goravel, or plain `net/http`. | Loses the Laravel conventions and the official Inertia integration. |

## Decision

Option B. The PHP application is replaced by a Laravel for Go application on branch `go-migration`. Every
collection stays in MongoDB ([decision 0001](0001-mongodb-only.md)); no SQL driver is registered.

## Consequences

Positive:

- One static binary to deploy, with the web server, queue worker, and console commands.
- Conventions stay Laravel's: routes, middleware, handlers, jobs, migrations, seeders, Inertia pages.
- Switching now costs nothing in product code: none had been written.

Negative, and how each is handled:

- **Beta framework.** `go.laravel.com` is v0.2. Pin the version and read the bundled upgrade notes before
  every upgrade.
- **Community MongoDB package.** v0.1, one maintainer. Locally depends on a small surface (`document`,
  `schema`, the stores, `mongodbtest`), so a fork stays feasible if it is abandoned.
- **Starter-kit features lost.** Login, registration, and verification pages, 2FA, passkeys, and teams must be
  rebuilt. See [backend: authentication](../architecture/backend.md#authentication-and-authorization).
- **No SMTP mailer.** The framework ships `log`, `resend`, and `ses`. Locally adds a minimal `smtp` mailer
  (`mails/smtp.go`) for Mailpit; production needs authentication and TLS added, or Resend or SES.
- **Failed jobs.** The framework's failed-job store is SQL; with no SQL driver, permanently failed jobs are not
  stored. See [backend: configuration](../architecture/backend.md#configuration).
- **Factories write to SQL.** Factories only build structs; code stores them with `document.Create`.

## Revisit when

- The MongoDB package stops tracking framework releases.
- Laravel for Go ships first-party MongoDB support.
