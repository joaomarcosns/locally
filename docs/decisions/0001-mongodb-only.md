# 0001. Store all data in MongoDB

- **Status:** Accepted
- **Date:** 2026-12-07

## Context

Locally stores translation keys whose shape varies per project (locales, tags, metadata) and an audit log
that grows without bound. The project started from the Laravel React starter kit, which stores users,
teams, memberships, passkeys, sessions, cache, and jobs in a relational database (SQLite by default).

Three options were considered:

| Option                        | Summary                                                             | Main cost                                                                      |
| ----------------------------- | ------------------------------------------------------------------- | ------------------------------------------------------------------------------ |
| A. Hybrid                     | Users, teams, auth in SQL; translations and audit in MongoDB.       | Two databases to run, back up, and keep consistent; no transaction spans both. |
| B. MongoDB only               | Everything, including the starter kit's auth and teams, in MongoDB. | Starter kit models and migrations must be ported.                              |
| C. SQL only with JSON columns | PostgreSQL `jsonb` for flexible fields.                             | Not a document database; the project owner wants to build on one.              |

## Decision

Option B. Every collection, including authentication, teams, sessions, cache, and queues, lives in MongoDB,
accessed through `mongodb/laravel-mongodb`.

## Consequences

Positive:

- One database to operate, back up, and restore. Self-hosters run one data service.
- Any change can be wrapped in one transaction with its audit event, including team and membership changes.
  The hybrid option could not audit team changes atomically.
- Translation keys and audit events use documents where documents fit best.

Negative, and how each is handled:

- **Porting the starter kit.** Done: models switch base class, the pivot becomes a `team_members`
  collection, and IDs become ObjectId strings. All starter kit tests pass against MongoDB. See
  [backend: models](../architecture/backend.md#models).
- **Replica set required.** Transactions need it, so even local development runs a single-node replica set.
- **No foreign keys or cascades.** Referential integrity is the Actions' job, enforced in transactions and
  covered by tests.
- **Fewer Laravel packages work unchanged.** Any package that ships SQL migrations or uses SQL-specific queries
  needs checking before adoption. Passkeys work by swapping in a model with the `DocumentModel` trait.
- **Test isolation changes.** `RefreshDatabase` does not apply; `Tests\RefreshMongoDatabase` empties collections
  before each test.
- **Cache is the exception.** It runs on Redis (`CACHE_STORE=redis`): a cache gains nothing from transactions
  or audit, and Redis is the usual Laravel cache store.

## Revisit when

- A required package cannot be made to work on MongoDB without forking it.
- Reporting needs (cross-project analytics with joins) outgrow what aggregation pipelines handle comfortably.
