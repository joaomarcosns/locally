# Locally documentation

Locally is an open source translation management system (TMS): teams store their
application strings in one place, translate them per locale, review them, and
ship them to their apps through an API. Every change is recorded in an immutable
audit log.

These documents describe how Locally works today and how it is designed to work.
They are written for two audiences at once: engineers joining the project and AI
coding agents working in this repository.

## Status markers

Locally starts from the Laravel React starter kit. Most of the product is still
being built, so every section carries one of these markers:

| Marker            | Meaning                                                                                 |
| ----------------- | --------------------------------------------------------------------------------------- |
| **Implemented**   | Exists in the code today. Verify against the source before relying on details.          |
| **Planned**       | Agreed design, not built yet. Treat it as the target, not as a description of the code. |
| **Open question** | Not decided. Do not fill the gap with a guess; raise it.                                |

When you build a **Planned** item, update its marker in the same change.

## Reading order

1. [Architecture overview](architecture/overview.md): what the system is made of and how a request flows through it.
2. [Data model](architecture/data-model.md): MongoDB collections, document shapes, indexes, and consistency rules.
3. [Audit log](architecture/audit.md): what is recorded, how it is kept immutable, and how it is queried.
4. [Backend](architecture/backend.md): Laravel layers, MongoDB integration, authentication, queues.
5. [Frontend](architecture/frontend.md): React with Inertia, pages, the translation editor, typed routes.
6. [Public API](api/README.md): how apps, CLIs, CI pipelines, and agents read and write translations.
   The [guides](guides/getting-started.md) show it per stack (Laravel, JavaScript, Flutter, Android, iOS, CI) and
   explain every [error](guides/errors.md); the app serves them at `/docs`. [Self-hosting](guides/self-hosting.md)
   covers the Docker image, health checks and error reporting.
7. [Decision records](decisions/): why the big choices were made and what they cost.

The repository root also has [`AGENTS.md`](../AGENTS.md), the short working agreement for anyone,
human or agent, changing the code.

## Glossary

| Term        | Meaning                                                                                               |
| ----------- | ----------------------------------------------------------------------------------------------------- |
| Team        | A group of users that owns projects. Comes from the starter kit.                                      |
| Project     | One product whose strings are translated, for example a mobile app. Belongs to one team.              |
| Locale      | A language and optional region, written as a BCP 47 tag such as `en`, `pt-BR`, `zh-Hant`.             |
| Base locale | The locale the source strings are written in. Every project has exactly one.                          |
| Key         | The stable identifier of one string, such as `checkout.button.pay`. Unique per project and namespace. |
| Namespace   | Optional grouping of keys, usually one per screen or module, such as `checkout`.                      |
| Translation | The value of one key in one locale, with its review state.                                            |
| Audit event | One immutable record of one change: who, when, what, before, after.                                   |
| API token   | A secret that lets a machine call the API for one project with a fixed set of scopes.                 |
