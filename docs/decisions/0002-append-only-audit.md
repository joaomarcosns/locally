# 0002. Append-only audit log written by Actions

- **Status:** Accepted
- **Date:** 2026-12-07

## Context

Every change to team content must be traceable: who, when, what, before, after, and through which channel.
The log must be trustworthy enough to settle "who broke this string" and to restore old values.

Options considered:

| Option                        | Summary                                                             | Why not chosen                                                                                                                  |
| ----------------------------- | ------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| Eloquent model observers      | Record on `updated`/`created` events.                               | Skip mass updates and raw queries (bulk imports would leave no trace); have no access to actor or channel without global state. |
| An auditing package           | Drop-in model auditing.                                             | The common Laravel packages assume SQL tables and observer-style capture, with the same gaps.                                   |
| Change streams                | A MongoDB change stream consumer writes events.                     | Asynchronous, so a change can exist without its event; the consumer lacks actor and request context.                            |
| **Explicit write in Actions** | Each Action writes its event in the same transaction as the change. | Chosen.                                                                                                                         |

## Decision

- Only Actions write audit events, through an `AuditRecorder`, inside the same MongoDB transaction as the
  change. A change that cannot be audited is not applied.
- `audit_events` is insert-only: enforced in the model, in the database role of the application user, and by
  a schema validator.
- Events snapshot human-readable names (`actor.display`, `subject.label`) so they stay meaningful after renames
  and deletions.
- The editor's key history reads from the audit log; there is no second history store.

Details: [audit log design](../architecture/audit.md).

## Consequences

- Every new Action that changes data must record an event. Code review checks for it, and each Action's
  feature test asserts the event exists with the right `before` and `after`.
- Writes cost one extra insert inside a transaction. Acceptable for an editing workload.
- The application cannot fix a wrong event. Corrections are new events.
- Personal data in snapshots creates a retention question, tracked in [the audit log design](../architecture/audit.md#retention).
