# Audit log

**Implemented** for projects and for team flows (`App\Audit\AuditRecorder`, `App\Models\AuditEvent`); see
[Team events](#team-events) for which team events exist. The database-permission layer under
[Immutability](#immutability) is still **Planned**.

## Purpose

Translations are product copy. When a checkout button suddenly says the wrong thing in Spanish, the team
needs to answer within minutes: who changed it, when, from what, through which channel, and how to put it
back. The audit log answers that for every change in Locally, from the UI or from the API.

Requirements:

- **Complete.** Every change to team membership, projects, keys, translations, tokens, and settings produces
  an event. A change without an event is a bug.
- **Immutable.** Nobody can edit or delete an event through the application, including team owners and the
  application's own database user.
- **Atomic with the change.** The change and its event commit together or not at all.
- **Readable by humans.** The key history page in the editor is built from audit events; there is no second
  history store.

Non-goals: recording reads (who viewed or exported what), and replacing infrastructure logs. Requests,
errors, and performance belong in application logs, not here.

## Event shape

```json
{
    "_id": { "$oid": "665f1c2e9b1e8a3d4c2a0900" },
    "occurred_at": { "$date": "2026-12-05T08:02:00.123Z" },
    "action": "translation.updated",
    "actor": {
        "type": "user",
        "id": { "$oid": "665f1c2e9b1e8a3d4c2a0101" },
        "display": "Maria Souza"
    },
    "team_id": { "$oid": "665f1c2e9b1e8a3d4c2a0001" },
    "project_id": { "$oid": "665f1c2e9b1e8a3d4c2a0200" },
    "subject": {
        "type": "translation_key",
        "id": { "$oid": "665f1c2e9b1e8a3d4c2a0300" },
        "label": "checkout:button.pay",
        "locale": "pt-BR"
    },
    "changes": {
        "value": { "before": "Pagar", "after": "Pagar agora" },
        "state": { "before": "approved", "after": "draft" }
    },
    "subject_version": 5,
    "context": {
        "channel": "web",
        "request_id": "01JF3Z8Q4W6X9V2N7C5B1M0K8D",
        "ip": "203.0.113.24",
        "user_agent": "Mozilla/5.0 (Macintosh; ...)"
    },
    "schema_version": 1
}
```

| Field                | Notes                                                                                                                                                                                                                              |
| -------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `action`             | `<subject>.<verb>` in past tense. The catalogue below is the full list; adding one is a code change.                                                                                                                               |
| `actor.type`         | `user`, `api_token`, or `system` (scheduled jobs, migrations).                                                                                                                                                                     |
| `actor.display`      | Snapshot of the name or token name at the time. Stays readable after the user is renamed or deleted.                                                                                                                               |
| `subject.label`      | Snapshot of a human-readable identifier, for the same reason.                                                                                                                                                                      |
| `changes`            | Only the fields that changed, each with `before` and `after`. Creation has `before: null`; deletion has `after: null`.                                                                                                             |
| `subject_version`    | The version of the changed unit after the change: the translation's version when `subject.locale` is set, otherwise the key's or project's `version`. `null` for subjects without a version (teams, members, invitations, tokens). |
| `context.channel`    | `web`, `api`, `cli`, `import`, or `system`.                                                                                                                                                                                        |
| `context.request_id` | Ties the event to application logs for the same request.                                                                                                                                                                           |
| `schema_version`     | Version of this event shape. Readers must handle every version ever written.                                                                                                                                                       |

Secrets never enter `changes`. Password hashes, 2FA secrets, token hashes, and passkey material are recorded
as `"[redacted]"` so the event still shows that they changed.

## Action catalogue

| Action                                                                                                    | Subject                                                                                |
| --------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------- |
| `team.created`, `team.updated`, `team.deleted`                                                            | team                                                                                   |
| `member.added`, `member.role_changed`, `member.removed`                                                   | team (member in `changes`)                                                             |
| `invitation.created`, `invitation.cancelled`, `invitation.accepted`, `invitation.declined`                | team invitation                                                                        |
| `project.created`, `project.updated`, `project.deleted`, `project.locale_added`, `project.locale_removed` | project                                                                                |
| `project.locale_access_changed`                                                                           | project member (`locales` before and after; `null` means every language)               |
| `key.created`, `key.updated`, `key.renamed`, `key.deleted`, `key.restored`                                | translation key                                                                        |
| `key.screenshot_added`, `key.screenshot_removed`                                                          | translation key (the file name in `changes`)                                           |
| `key.comment_added`, `key.comment_removed`                                                                | translation key (the comment text in `changes`)                                        |
| `translation.updated`, `translation.state_changed`                                                        | translation key with `locale`                                                          |
| `import.completed`                                                                                        | project (counts in `changes`, one `key.*` or `translation.*` event per key as well)    |
| `key.merged`                                                                                              | the main key (`branch`, and the locales `merged` or `kept`, in `changes`)              |
| `branch.deleted`                                                                                          | project with `branch` (the discarded keys in `changes`)                                |
| `ai_provider.saved`, `ai_provider.removed`                                                                | AI provider (`changes` keep the key's last four characters, never the key)             |
| `api_token.created`, `api_token.revoked`                                                                  | API token                                                                              |
| `webhook.created`, `webhook.deleted`                                                                      | webhook (`url` and `events`; never the secret)                                         |
| `github.connected`, `github.disconnected`, `github.revoked`                                               | GitHub connection (repository, branch, path, format; never a token)                    |
| `github.pull_request_opened`, `github.pull_request_updated`                                               | GitHub connection (pull request number and the files written), by the `system` actor   |
| `user.deleted`                                                                                            | user (one event per team the user leaves, so each team's log explains the lost member) |

### Team events

**Implemented** for the team settings flows, each in its own Action under `app/Actions/Teams`, which writes the
change and its event in one transaction. Team events have `team_id` set, `project_id: null`, and
`subject_version: null`, and are never sent to webhooks, which belong to projects.

| Flow              | Action                 | Event                  | Subject and `changes`                                                                                 |
| ----------------- | ---------------------- | ---------------------- | ----------------------------------------------------------------------------------------------------- |
| Send invitation   | `SendTeamInvitation`   | `invitation.created`   | Invitation, labelled with the e-mail; `email` and `role` from `null`.                                 |
| Accept invitation | `AcceptTeamInvitation` | `invitation.accepted`  | Invitation; `accepted_at` from `null`. The actor is the user who accepted.                            |
| Cancel invitation | `CancelTeamInvitation` | `invitation.cancelled` | Invitation; `email` and `role` to `null`.                                                             |
| Change role       | `ChangeMemberRole`     | `member.role_changed`  | Team; `member` before and after as `{id, name, role}`.                                                |
| Remove member     | `RemoveMember`         | `member.removed`       | Team; `member` before as `{id, name, role}`, after `null`.                                            |
| Rename team       | `RenameTeam`           | `team.updated`         | Team; `name` and `slug`. Saving the same name changes nothing and records no event.                   |
| Delete team       | `DeleteTeam`           | `team.deleted`         | Team; `name` and `slug` to `null`. The team is soft-deleted, its memberships and invitations removed. |

Decisions made while building them:

- The invitation code is the secret that lets someone join, so it never enters an event.
- The invitation e-mail is sent only after the transaction commits, so a rolled-back invitation is never mailed.
- Changing the role of, or removing, someone who is not a member returns 404 and records nothing.
- Still **Planned**: `team.created`, `member.added` (as a separate event; accepting an invitation records only
  `invitation.accepted`), `invitation.declined`, and leaving a team.

Deliberately **not** audited, because they are bookkeeping rather than content changes: `api_tokens.last_used_at`
updates, and `current_team_id` switches done by `EnsureTeamMembership`.

Account events (login, password change, 2FA enabled) are **open question**: they are security-relevant but
are about the user, not team content. They may belong in a separate security log.

## How events are written

The rule: **only Actions write audit events, and every Action that changes data writes one.** Controllers,
jobs, and console commands never write to `audit_events` directly; they call an Action.

```php
final class UpdateTranslation
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(TranslationKey $key, string $locale, string $value, int $expectedVersion, Actor $actor): TranslationKey
    {
        return DB::connection('mongodb')->transaction(function () use ($key, $locale, $value, $expectedVersion, $actor) {
            $before = $key->translation($locale);

            $updated = $key->updateTranslationIfVersion($locale, $value, $expectedVersion)
                ?? throw new VersionConflict($key->fresh());

            $this->audit->record(
                action: 'translation.updated',
                actor: $actor,
                subject: $updated,
                locale: $locale,
                changes: AuditChanges::diff($before, $updated->translation($locale)),
            );

            return $updated;
        });
    }
}
```

This sketch shows the shape, not final signatures.

Why Actions and not Eloquent model observers:

- Observers do not fire for mass updates (`TranslationKey::where(...)->update(...)`) or raw driver calls, so a
  bulk import would leave no trace.
- Observers do not know the actor, channel, or request; they would read them from global state.
- Writing the event explicitly next to the change makes a missing event visible in code review.

See [decision 0002](../decisions/0002-append-only-audit.md) for the full reasoning.

### Atomicity

The change and the event are written in one MongoDB multi-document transaction. If the event insert fails,
the change rolls back and the user sees an error. Locally never accepts a change it cannot audit.

Bulk imports apply one key at a time: each key's change and its events are one transaction, through the same
Actions the editor uses (`CreateKey`, `SaveTranslation`), so every change is still atomic with its own event
and a rejected row rolls back only itself. After the last key, the import writes the `import.completed`
summary (counts, file name, and mode in `changes`) in a final, separate transaction together with the
`imports` document update. The summary is not atomic with the key changes, and does not need to be.

## Immutability

Three layers, from weakest to strongest:

1. **Code** (implemented). The `AuditEvent` model throws on `update()`, `save()` of an existing document, and `delete()`.
2. **Database permissions** (planned, with the two database users in
   [backend](backend.md#mongodb-integration)). The application connects as a MongoDB user whose role grants only `insert` and
   `find` on `audit_events`. Migrations that create indexes run with a separate, privileged user. Both users
   exist in every environment, including local Docker Compose and CI, so a test that tries to modify an event
   fails the same way production would.
3. **Schema validation** (implemented). The collection has a `$jsonSchema` validator requiring `action`, `actor`,
   `occurred_at`, `subject`, and `schema_version`, so malformed events are rejected by the database.

**Open question:** tamper evidence against someone with database admin access, for example chaining each
event to the hash of the previous one per project, or periodic export to write-once storage.

## Indexes

| Index                                  | Serves                                      |
| -------------------------------------- | ------------------------------------------- |
| `{ project_id: 1, occurred_at: -1 }`   | Project activity feed.                      |
| `{ "subject.id": 1, occurred_at: -1 }` | Key history page in the editor.             |
| `{ team_id: 1, occurred_at: -1 }`      | Team-wide audit view for owners and admins. |
| `{ "actor.id": 1, occurred_at: -1 }`   | "What did this user or token change?"       |

## Reading the log

- **Key history** (**Implemented**, editor side panel): the newest 100 events for one key, rendered as a diff
  per locale. "Restore this text" calls `SaveTranslation` with the old value and the current version, which
  itself produces a new event; history is never rewritten.
- **Project activity** (**Implemented**, `projects/activity`): every team member who can open the project;
  filter by actor, action, locale, and date range. Request context (IP address, user agent) is not shown.
  Team events (no `project_id`) never appear here.
- **Team activity** (**Implemented**, `GET /{team}/activity`, route `team.activity`, the "Team activity" sidebar
  entry): every event with the team's `team_id`, for owners and admins only. Members get 403 and non-members are
  denied by the team membership check. It renders the same `projects/activity` page and `ActivityResource`
  rows (plus `project_id`), with the same filters and a project filter. Decisions made while building it:
    - Newest first by `occurred_at`, then `_id`, so events in the same millisecond keep a stable order; 50 per
      page, and the filters stay in the page links.
    - Without a project filter, projectless team events (invitations, members, team, AI provider) are
      included and labelled "Team activity". A project filter narrows to that project and so leaves them out.
    - The project filter takes a project ID and is always applied inside the team's events, so an ID from
      another team returns nothing rather than being ignored.
    - Events of projects whose document no longer exists stay listed; such a project keeps the name its
      `project.created` event recorded, in the filter and on its rows.
    - The language and actor filters offer the values found in the team's events. Restoring a deleted key stays
      on the project feed.
- **Progress over time** (**Implemented**, `projects/progress`): see [below](#progress-over-time).
- **API**: `GET /api/v1/projects/{project}/audit-events`, described in [the API docs](../api/README.md#audit-events).

### Progress over time

**Implemented** (`App\Support\ProjectProgress::history`, `GET /{team}/projects/{project}/progress`, route
`projects.progress`, the "Progress" button in the editor header). Every team member who can open the project can
read it. It is built only from audit events: there is no second write path, and opening it writes nothing.

- **How it is rebuilt.** The project's `project.created`, `project.updated`, `project.locale_added`,
  `project.locale_removed`, `key.created`, `key.deleted`, `key.restored`, `translation.updated` and
  `translation.state_changed` events (`AuditEvent::PROGRESS_ACTIONS`) are replayed oldest first (by `occurred_at`,
  then `_id`), keeping each key's review state per language. `key.created` with a `base_value` starts the base
  language approved; a translation event takes the state in its `changes`, or keeps the previous one when only the
  text changed; `key.deleted` drops the key and `key.restored` brings back the states it recorded.
- **What is counted.** Per current project language: _translated_ is a key with text in any state (draft, reviewed,
  outdated, approved), _approved_ a key in the approved state, as on the project cards. A language counts only while
  it belongs to the project: removing it drops it to zero, adding it back brings its stored texts back. Repeat edits
  of the same text count once; an approval reversed (the text re-edited, or outdated by a base-text
  change) leaves the approved total.
- **Weeks and time zone.** Weeks run from Monday 00:00 to the next Monday 00:00 **UTC**, whatever the viewer's time
  zone; an event at Sunday 23:59:59 UTC counts in that week. Each week shows the totals at its end. The **opening
  balance** is the totals just before the first week, so the chart starts from the real level rather than zero.
  Weeks without events repeat the previous totals.
- **Period.** `from` and `until` (`Y-m-d`) widen to whole weeks. Default: the last 12 weeks up to today. At most 104
  weeks per request; a start after the end, or a longer period, is a validation error.
- **Contributors.** The distinct actors (users and API tokens, by ID) of the key and translation events inside the
  period, with the ten most active and their event counts. Project settings events do not count.
- **Incomplete history.** The page warns, and lists why, when the replay cannot be trusted: the log does not start
  with `project.created` (`missing_start`), a translation event names a key with no creation event
  (`unknown_key`), a text change does not say its state (`unknown_state`), an event has a `schema_version` the
  replay does not read (`unknown_schema`), or replaying the whole log does not end on today's counts from
  `ProjectProgress::for` (`totals_mismatch`, for example texts written before the audit log or by a script). The
  totals are still shown; they are what the log explains.

Decisions made while building it:

- UTC weeks, not the viewer's time zone, so everyone on a team sees the same numbers for the same week.
- The full log is replayed on each request (see the `shortcut:` comment). Cache weekly snapshots if a project
  grows past roughly 100,000 events.
- Members whose access is limited to some languages still see every language's totals, as on the project cards.

Who can read: team owners and admins see team and project events; members see events for projects they can
access. Reading the log is not itself audited.

## Retention

Audit events are kept as long as their project exists. Deleting a project keeps its events (they are needed
to explain the deletion). **Open question:** retention after project deletion and whether self-hosters can
configure it, which interacts with data protection requests for deleted users (the `actor.display`
snapshot is personal data).
