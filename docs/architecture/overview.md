# Architecture overview

## What Locally does

A product team keeps its UI strings in Locally instead of in JSON files scattered across repositories.
Translators and reviewers edit them in a web editor. Apps and build pipelines pull the approved strings
through the API, and developers push new keys from their codebase the same way. Every change, from the
UI or from the API, lands in the audit log.

## System context

**Planned.**

```mermaid
flowchart LR
    translator([Translator / reviewer])
    admin([Team owner / admin])
    dev([Developer])
    ci([CI pipeline / CLI])
    app([Client app at runtime])
    agent([AI agent])

    subgraph locally[Locally]
        web[Web app<br/>Laravel + Inertia + React]
        api[Public REST API<br/>/api/v1]
    end

    mongo[(MongoDB<br/>replica set)]
    mail[[Mail provider]]

    translator -- edits, reviews --> web
    admin -- manages team, projects, tokens --> web
    dev -- creates keys --> web
    ci -- push keys, pull translations --> api
    app -- pull translations --> api
    agent -- read and write via token --> api
    web --> mongo
    api --> mongo
    web -- invitations, password reset --> mail
```

The web app and the API are the same Laravel application. They differ only in how the caller
authenticates (session cookie versus bearer token) and in the response format (Inertia page versus JSON).

## Components

**Planned**, except where marked.

```mermaid
flowchart TB
    subgraph browser[Browser]
        react[React 19 pages<br/>Inertia client]
    end

    subgraph laravel[Laravel application]
        webroutes[Web routes<br/>session auth, Fortify]
        apiroutes[API routes<br/>token auth, rate limited]
        controllers[Controllers<br/>thin, validate input]
        actions[Actions<br/>business rules, one use case each]
        audit[AuditRecorder]
        models[Eloquent models<br/>mongodb/laravel-mongodb]
        jobs[Queued jobs<br/>import, export, mail]
    end

    subgraph db[MongoDB]
        core[(users, teams, invitations,<br/>projects, api_tokens)]
        content[(translation_keys)]
        log[(audit_events<br/>insert-only)]
        infra[(sessions, jobs)]
    end

    subgraph redis[Redis]
        cachestore[(cache)]
    end

    react -- Inertia requests --> webroutes
    webroutes --> controllers
    apiroutes --> controllers
    controllers --> actions
    actions --> models
    actions --> audit
    actions -- dispatch --> jobs
    jobs --> actions
    models --> core
    models --> content
    audit --> log
    laravel --> infra
    laravel --> cachestore
```

| Component                      | Status                                          | Responsibility                                                                                                   |
| ------------------------------ | ----------------------------------------------- | ---------------------------------------------------------------------------------------------------------------- |
| React pages and Inertia client | Implemented (auth, settings, teams)             | Render screens; send form posts and visits through Inertia.                                                      |
| Web routes and Fortify         | Implemented                                     | Login, registration, 2FA, passkeys, email verification, team membership checks.                                  |
| Actions (`app/Actions`)        | Implemented pattern, Planned for translations   | One class per use case. The only place business rules and audit writes live.                                     |
| AuditRecorder                  | Planned                                         | Builds and writes audit events inside the same transaction as the change.                                        |
| API routes                     | Implemented (status only), Planned for the rest | Token-authenticated JSON API under `/api/v1`, described in [the API docs](../api/README.md).                     |
| MongoDB models                 | Implemented                                     | Every model is stored in MongoDB; the cache is in Redis. See [decision 0001](../decisions/0001-mongodb-only.md). |

## A change, end to end

Updating one translation is the core write path. The UI and the API take the same path from the
controller down.

```mermaid
sequenceDiagram
    autonumber
    actor U as Translator
    participant R as React editor
    participant C as TranslationController
    participant A as UpdateTranslation action
    participant M as MongoDB

    U->>R: types new value, presses save
    R->>C: PUT key/locale {value, expected_version: 4}
    C->>C: validate input, authorize (team member, project access)
    C->>A: handle(key, locale, value, expected_version, actor)
    A->>M: start transaction
    A->>M: updateOne({_id, pt-BR.version: 4}, set value, pt-BR.version 5)
    alt version matched
        A->>M: insertOne(audit_events, before, after)
        A->>M: commit
        A-->>C: updated key, pt-BR version 5
        C-->>R: 200 / Inertia redirect with fresh props
    else someone saved first
        A->>M: abort transaction
        A-->>C: VersionConflict
        C-->>R: 409 with current value
        R-->>U: shows both values, asks which to keep
    end
```

Two rules in this flow matter more than the rest:

- **Optimistic concurrency.** Two translators editing the same string must not silently overwrite each other.
  Every translation (one key in one locale) carries a `version`; a write only succeeds when the caller's
  expected version matches.
  See [data model: concurrency](data-model.md#concurrency).
- **The change and its audit event commit together, or neither does.** See [audit log: atomicity](audit.md#atomicity).

## Deployment shape

**Planned.** One stateless Laravel application, horizontally scalable, behind a load balancer, plus queue
workers running the same code. MongoDB runs as a replica set, which multi-document transactions require.
Local development uses a single-node replica set (see [backend: local setup](backend.md#local-setup)).

**Open question:** hosting target (container platform, managed MongoDB such as Atlas, or self-hosted).
Being open source, Locally should stay installable on a single machine with Docker Compose.
