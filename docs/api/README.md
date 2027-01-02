# Locally API

**Implemented**, except where a section says **Planned**. This document is the contract the implementation
must meet.

## Reference

[Browse the public Scalar reference](https://joaomarcosns.github.io/locally/) or
[download the OpenAPI document](https://joaomarcosns.github.io/locally/openapi.json).
GitHub Actions publishes both after the checks on `main` pass. The public page uses
`https://example.invalid/api/v1` as a placeholder. Replace the placeholder host with your own installation before running the Quick start examples. The public reference is read-only.

The interactive reference is generated from the code by [Scramble](https://scramble.dedoc.co): routes in
`routes/api.php`, validation rules in Form Requests, and response shapes in API Resources. The application serves it at
`/docs/api` (OpenAPI JSON at `/docs/api.json`) and only in the `local` environment; elsewhere it needs a
`viewApiDocs` gate. This document stays the source of intent; when they disagree, fix the code or this
document, never the generated reference.

This API is how anything that is not a person in a browser works with Locally: build pipelines pulling
translations, CLIs pushing new keys, apps fetching strings at runtime, and AI agents reading or proposing
translations. It is written to be followed by a person or by an agent without other context.

## Basics

|                |                                                                                                                                             |
| -------------- | ------------------------------------------------------------------------------------------------------------------------------------------- |
| Base URL       | `https://<your-locally-host>/api/v1`                                                                                                        |
| Format         | UTF-8 JSON by default. Exports use the requested file format. Errors use `application/problem+json`.                                        |
| Authentication | `Authorization: Bearer <token>` with a project API token.                                                                                   |
| Versioning     | The major version is in the path. Additive changes (new fields, new endpoints) happen within `v1`; anything that breaks a client gets `v2`. |
| Identifiers    | Projects by `slug`. Keys by `namespace` and `key`, joined in the path as `namespace:key` and URL-encoded. Locales by BCP 47 tag (`pt-BR`).  |
| Times          | ISO 8601 in UTC, for example `2026-12-05T08:02:00Z`.                                                                                        |

Clients must ignore fields they do not recognise. Locally adds fields within `v1` without notice.

## Authentication

Create a token in the web app under **Project → API tokens**. The token is shown once; store it in your
secret manager or CI secrets. Tokens look like `lcl_` followed by random characters, so secret scanners can
recognise a leaked one.

```bash
curl https://<your-locally-host>/api/v1/projects/checkout-app \
  -H "Authorization: Bearer $LOCALLY_TOKEN" \
  -H "Accept: application/json"
```

A token belongs to exactly one project. Calling another project's endpoints returns `404`, not `403`, so a
token cannot be used to discover which projects exist.

### Scopes

| Scope                | Allows                                                                                             |
| -------------------- | -------------------------------------------------------------------------------------------------- |
| `translations:read`  | Read project info, keys, translations; export.                                                     |
| `translations:write` | Create and update keys and translations; import. Implies nothing about delete.                     |
| `keys:delete`        | Delete and restore keys; delete branches. Separate so CI tokens cannot remove content by accident. |
| `audit:read`         | Read the project's audit events.                                                                   |
| `screenshots:write`  | Attach screenshots to keys. For the JS SDK's development collector; nothing else.                  |

Give each token the smallest set it needs. An app fetching strings at runtime needs only `translations:read`.

## Endpoints

### Status

```
GET /status
```

No token. Confirms the server is reachable and reports the API version it serves.

```json
{
    "data": {
        "name": "Locally",
        "api_version": "v1"
    }
}
```

### Project

```
GET /projects/{project}
```

Scope: `translations:read`.

```json
{
    "data": {
        "slug": "checkout-app",
        "name": "Checkout app",
        "base_locale": "en",
        "locales": ["en", "pt-BR", "es"],
        "require_review": true,
        "updated_at": "2026-12-05T11:30:00Z"
    }
}
```

### Export translations for one locale

```
GET /projects/{project}/locales/{locale}/translations
```

Scope: `translations:read`. This is the endpoint apps and build steps call.

| Query parameter | Default                                                                              | Meaning                                                                                                                                                                                                                                                    |
| --------------- | ------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `format`        | `json`                                                                               | `json` (nested by namespace and dots), `json-flat` (`"checkout:button.pay": "..."`), `android-xml`, `apple-strings`, `xliff`, `arb` (Flutter, getter names with the key in `@name.x-locally-key`), `po` (gettext, key in `msgctxt`, base text in `msgid`). |
| `states`        | `approved,outdated` (plus `reviewed,draft` when the project does not require review) | Comma-separated states to include.                                                                                                                                                                                                                         |
| `namespace`     | all                                                                                  | Restrict to one namespace.                                                                                                                                                                                                                                 |
| `fallback`      | `true`                                                                               | Fill missing values from the language's fallback languages (project settings), then the base text. `false` leaves them out.                                                                                                                                |

Response with `format=json`:

```json
{
    "checkout": {
        "button": {
            "pay": "Pagar agora",
            "cancel": "Cancel"
        }
    }
}
```

`outdated` values (the source changed after approval) are exported by default: an older translation beats
none while someone reviews it. So the default `states` are `approved,outdated`, plus `reviewed,draft` when the project
does not require review. A missing value takes the first text in those states along the language's fallback
languages (for example `pt-PT` → `pt-BR`), then the base text, which is always approved.

The response carries an `ETag`. Send it back as `If-None-Match` and Locally answers `304 Not Modified` with
no body when nothing changed. Polling clients must do this.

`apple-strings` applies each key's iOS length limit, `android-xml` the Android one, and `json`/`json-flat` the
web one (a platform without its own limit uses `max_length`). Texts over the limit are exported unchanged and
reported in `X-Locally-Length-Violations` (count) and `X-Locally-Length-Violation-Keys` (the first 50 keys,
comma-separated). Other formats report none.

### List keys

```
GET /projects/{project}/keys
```

Scope: `translations:read`. Cursor-paginated; see [pagination](#pagination).

| Query parameter | Meaning                                                                 |
| --------------- | ----------------------------------------------------------------------- |
| `namespace`     | Filter by namespace.                                                    |
| `tag[]`         | Filter by tag. Repeat for AND: `?tag[]=mobile&tag[]=critical`.          |
| `missing`       | A locale; returns keys without a value in it.                           |
| `state`         | `locale:state`, for example `pt-BR:outdated`.                           |
| `updated_since` | ISO 8601 time; returns keys changed after it. Use for incremental sync. |
| `q`             | Search in key, description, and values.                                 |
| `branch`        | List the keys of this [branch](#branches) instead of main.              |

```json
{
    "data": [
        {
            "id": "checkout:button.pay",
            "namespace": "checkout",
            "key": "button.pay",
            "branch": "main",
            "description": "Primary button on the payment step.",
            "max_length": 20,
            "length_limits": { "ios": 16 },
            "tags": ["mobile", "critical"],
            "version": 3,
            "translations": {
                "en": {
                    "value": "Pay now",
                    "state": "approved",
                    "version": 2,
                    "updated_at": "2026-12-04T09:10:00Z"
                },
                "pt-BR": {
                    "value": "Pagar agora",
                    "state": "reviewed",
                    "version": 7,
                    "updated_at": "2026-12-05T08:02:00Z"
                }
            },
            "updated_at": "2026-12-05T08:05:00Z"
        }
    ],
    "next_cursor": "eyJpZCI6IjY2NWYxYzJlOWIxZThhM2Q0YzJhMDMwMCJ9"
}
```

### Branches

Every key endpoint (list, get, create, update, translations, state, delete, restore) and the import take an
optional `branch`, as a query parameter or a body field. A branch is a name of 1 to 100 letters, numbers, `.`, `/`,
`-` and `_`, starting with a letter or number, such as `feature/login`; any other name is a `422`. Without
`branch`, or with `branch=main`, requests work on main as they always have, so clients written before branches
keep working.

A branch holds only the keys created on it, apart from main and from other branches: the same `namespace:key` can
exist on main and on each branch, each with its own versions. A key on another branch is not found (`404`). Keys
report their `branch` (`main` for main). Branch keys never reach the export, the delivery link, releases, the
review queue, translation memory or webhooks until the branch is merged into main. See
[data model: branches](../architecture/data-model.md#branches).

```
GET    /projects/{project}/branches                     translations:read
GET    /projects/{project}/branches/merge?branch=…      translations:read
POST   /projects/{project}/branches/merge               translations:write
DELETE /projects/{project}/branches?branch=…            keys:delete
```

`GET /branches` lists the branches that hold keys: `{"data": [{"name": "feature/login", "keys": 3}]}`.

`GET /branches/merge` previews a merge and saves nothing. Each branch key is compared with main: `created` (main
has no such key), `updated`, `unchanged` (main already has the same texts), or `conflict`. Per text, the branch
value is compared with main's current value and with the main version the branch key started from: a text main
did not change since then is `updated`; one main changed too is a `conflict`. `version` is main's current
version of that text (`null` when main has none). A branch without keys is `404`.

```json
{
    "data": {
        "branch": "feature/login",
        "counts": { "created": 0, "updated": 0, "unchanged": 0, "conflict": 1 },
        "keys": [
            {
                "key": "checkout:pay",
                "change": "conflict",
                "translations": [
                    {
                        "locale": "en",
                        "change": "conflict",
                        "branch": "Pay now",
                        "main": "Pay today",
                        "version": 2
                    },
                    {
                        "locale": "pt-BR",
                        "change": "updated",
                        "branch": "Pagar agora",
                        "main": "Pagar",
                        "version": 1
                    }
                ]
            }
        ]
    }
}
```

`POST /branches/merge` takes `branch`, optional `keys` (the `namespace:key` ids to merge; all when absent) and
`choices`, one per conflict: `{"key": "checkout:pay", "locale": "en", "choice": "main", "version": 2}`, where
`choice` is `branch` (replace main's text) or `main` (keep it) and `version` is the one the preview showed. When a
selected conflict has no choice, or main changed it again since the preview, the response is `409`
([`merge-conflict`](../guides/errors.md#merge-conflict)) with the current `conflicts`, and nothing is merged.
Otherwise each key is published on its own: new keys are created on main (the base text approved, the others as
drafts for review), changed texts are saved version-checked, then the key leaves the branch with a `key.merged`
event. The response lists `merged` and `conflicts`: keys main changed during the merge, which stay on the branch
for another preview. Running a merge again after an interruption finishes it.

`DELETE /branches?branch=…` discards the branch's keys and import baselines and returns `{"data": {"deleted": 3}}`;
main and other branches are untouched, and one `branch.deleted` event lists the discarded keys. Main can be
neither merged nor deleted: `branch=main` or no `branch` is a `422`.

### Get one key

```
GET /projects/{project}/keys/{namespace:key}
```

Scope: `translations:read`. Returns the same object as one item of the list, under `data`.

### Create a key

```
POST /projects/{project}/keys
```

Scope: `translations:write`.

```json
{
    "namespace": "checkout",
    "key": "button.retry",
    "description": "Shown after a failed payment.",
    "max_length": 20,
    "tags": ["mobile"],
    "translations": { "en": "Try again" }
}
```

Returns `201` with the key. Returns `409` if the key already exists; use the update endpoint instead.

### Update a key's metadata

```
PATCH /projects/{project}/keys/{namespace:key}
```

Scope: `translations:write`.

```json
{
    "description": "Shown after a failed payment.",
    "tags": ["mobile", "critical"],
    "expected_version": 3
}
```

Changes the key's `description` (up to 1000 characters), `max_length` (1 to 10000), `length_limits`, and `tags`
(up to 20, lowercase letters, digits, `-` and `_`; duplicates are dropped). `length_limits` is an object with
optional `ios`, `android`, and `web` limits (1 to 10000); it replaces every platform limit, and a platform
without one uses `max_length`. A field you leave out keeps its value; `null`
clears it (`tags: null` is the same as `[]`). `expected_version` is required: it is the key's top-level
`version`, not a translation's. Texts and their states are never touched.

- `200` with the updated key; its `version` goes up by one and the change is recorded as `key.updated` in the
  audit log, with your token as the actor.
- `409` (`version-conflict`) with the current key under `current` when someone changed the key first. Nothing
  is written; re-read, decide, and retry.
- `422` with `errors` per field for invalid values or a missing `expected_version`.

### Update a translation

```
PUT /projects/{project}/keys/{namespace:key}/translations/{locale}
```

Scope: `translations:write`.

```json
{ "value": "Pagar já", "expected_version": 7 }
```

`expected_version` is required. It is this locale's translation `version` you last read
(`translations.pt-BR.version`), not the key's top-level `version`. Edits to other locales of the same key do
not conflict with yours. Locally applies the change only if this translation has not changed since:

- `200` with the updated key (this translation's `version` is now 8) when it matched;
- `409` with the current key when someone else changed it first. Read the current value, decide, and retry
  with the new version. Do not retry blindly with the version from the error, or you overwrite their change.

Updating a value sets that locale's state to `draft`. Updating the base locale marks other `reviewed` or
`approved` locales as `outdated`.

### Change a translation's state

```
POST /projects/{project}/keys/{namespace:key}/translations/{locale}/state
```

Scope: `translations:write`.

```json
{ "state": "reviewed", "expected_version": 8 }
```

Only `reviewed`, and only from `draft`: API tokens may never approve, so a CI pipeline cannot bypass review;
approving stays with people in the web app. Any other `state` returns `422`. `expected_version` is the
translation's current `version`; a changed translation, or one that is no longer a draft, returns `409` with the
current key. Use it for automated checks (a QA script, an AI review) that should mark what they looked at.

### Import

```
POST /projects/{project}/imports
```

Scope: `translations:write`. Multipart upload with `file`, `locale`, `format` (same formats as export), and
`mode`:

| Mode          | Behaviour                                                                   |
| ------------- | --------------------------------------------------------------------------- |
| `add_missing` | Creates keys and fills empty values. Never overwrites. Safe default for CI. |
| `overwrite`   | Also replaces existing values. Each replaced value is audited.              |

With `overwrite`, a text changed both in Locally and in the file since that file's last import (same file name)
is a conflict. The API cannot choose a side, so it rejects the row (it appears in `rejected_rows`) and keeps
Locally's text; resolve it from the import page in the web app. A text only Locally changed is kept. See
[import baselines](../architecture/data-model.md#import_baselines).

With `branch`, the file is compared with and written to that [branch](#branches)'s keys and baselines only;
the import reports its `branch`.

Imports run in the background. The response is `202` with an import id:

```json
{
    "data": {
        "id": "665f1c2e9b1e8a3d4c2a0a00",
        "status": "queued",
        "locale": "en",
        "format": "json",
        "mode": "add_missing"
    }
}
```

Poll `GET /projects/{project}/imports/{id}` until `status` is `completed` or `failed`. The completed import
reports counts of created, updated, and skipped keys and any rejected rows.

### Delete and restore a key

```
DELETE /projects/{project}/keys/{namespace:key}
POST   /projects/{project}/keys/{namespace:key}/restore
```

Scope: `keys:delete`. `DELETE` returns `204`; the key leaves exports and the editor at once. The `key.deleted`
audit event keeps its description, `max_length`, tags, and texts, and `restore` recreates the key from the latest
one, under the same id so its history continues. Texts in languages the project no longer has are left out.
`restore` returns `201` with the key, `404` if the key was never deleted, or `409` (`key-exists`) if a key with
that name exists again. Owners and admins can also restore a key from the project's activity page.

### Attach a screenshot

```
POST /projects/{project}/keys/{namespace:key}/screenshots
```

Scope: `screenshots:write`. Multipart upload with `screenshot` (PNG, JPEG or WebP, up to 5 MB; no SVG) and an
optional `branch`. Returns `201` with `{"data": {"id", "name", "mime", "size", "created_at"}}`. The picture is
stored like one added in the web app: on the private screenshots disk, at most 10 per key, in the key's side
panel, audited as `key.screenshot_added` with the token as actor. A key of another project or another branch is
`404`; a missing, non-image or oversized file, or an eleventh screenshot, is `422`.

[`locally-js/screenshots`](../../packages/js/README.md#development-screenshots) calls this once per key it sees
on a captured surface, only in development builds. Use a token with only this scope, kept in a local development
environment file.

### Delivery link

```http
GET /api/v1/delivery/{delivery_key}/{locale}
```

No token. For apps that fetch translations at runtime (over the air) instead of shipping them in the build.
Owners and admins turn the link on in project settings → Delivery link, and can replace or turn off the key
there at any time. It returns the nested JSON of the export, with approved and outdated texts only (both were
approved by a reviewer); where a language has none, the approved text of its fallback languages, then the base
text. Responses are cached for 60 seconds, send
`ETag` and `Access-Control-Allow-Origin: *`, and answer `If-None-Match` with `304`. An unknown key or language
returns `404`. Limited to 300 requests a minute per IP.

The key is public by design: anyone with it can read the project's approved texts, and nothing else.

```http
GET /api/v1/delivery/{delivery_key}/{locale}?release={name}
```

A frozen version. Owners and admins freeze what the link serves under a name (project settings → Delivery link →
Versions), and an app that asks for that name gets those texts even after they change, so an older app version
never sees texts written for a newer one. Cached for five minutes, with `ETag`. An unknown or malformed version,
or a language added after it was frozen, returns `404`. Replacing the delivery key, or turning the link off and
on again, keeps the versions; they are served under the new key. Delete a version to stop serving it.

### Audit events

```
GET /projects/{project}/audit-events
```

Scope: `audit:read`. Cursor-paginated, newest first. Filters: `key` (`namespace:key`), `actor`, `action`,
`locale`, `since`, `until`. Each item has the shape described in [the audit log design](../architecture/audit.md#event-shape),
with IDs as strings.

## Pagination

List endpoints return at most `limit` items (default 100, maximum 500) and a `next_cursor`. Pass it back as
`cursor` to get the next page. `next_cursor` is `null` on the last page. Cursors are opaque; do not build or
parse them.

## Errors

Errors use the Problem Details format (RFC 9457) with `Content-Type: application/problem+json`. `type` links to
the section of the [errors page](../guides/errors.md) that explains the error and what to do about it:

```json
{
    "type": "https://<your-locally-host>/docs/errors#version-conflict",
    "title": "The key changed since you read it",
    "status": 409,
    "detail": "Translation checkout:button.pay in pt-BR is at version 8; you sent expected_version 7.",
    "current": {
        "id": "checkout:button.pay",
        "version": 3,
        "translations": {
            "pt-BR": { "value": "Pagar", "state": "draft", "version": 8 }
        }
    }
}
```

| Status | When                                                           | What the client should do                                                                                        |
| ------ | -------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------- |
| `400`  | Malformed JSON or parameters                                   | Fix the request.                                                                                                 |
| `401`  | Missing, invalid, expired, or revoked token                    | Stop. Get a new token.                                                                                           |
| `403`  | Token lacks the scope                                          | Stop. Use a token with the right scope.                                                                          |
| `404`  | Project, key, or locale not found, or not this token's project | Stop. Check identifiers.                                                                                         |
| `409`  | Version conflict, or key already exists                        | Re-read, decide, retry with the new version.                                                                     |
| `422`  | Validation failed; `errors` lists each field                   | Fix the values.                                                                                                  |
| `429`  | Rate limited                                                   | Wait for `Retry-After` seconds, then retry.                                                                      |
| `5xx`  | Server error                                                   | Retry with exponential backoff, at most 5 times. Writes are safe to retry because they carry `expected_version`. |

## Rate limits

Each token gets 600 requests per minute; exports with a matching `ETag` count too, so cache. Self-hosters
change the number with `API_RATE_LIMIT`. Responses include `X-RateLimit-Limit` and `X-RateLimit-Remaining`;
a `429` carries `Retry-After` and `X-RateLimit-Reset`.

## Guidance for AI agents

Agents use the same API and tokens as any other client. Additional rules:

- **Ask for the smallest token.** Reading to answer questions needs `translations:read`. Proposing
  translations needs `translations:write`. Never request `keys:delete` unless a person asked for deletions.
- **Read before you write.** Always `GET` the key first, use its `version` as `expected_version`, and respect
  `description` and `max_length`: they are instructions from the people who own the string.
- **Keep placeholders intact.** Every `{name}`, `{count, plural, ...}`, `%s`, `%1$d`, and HTML tag in the base
  value must appear in your translation, unchanged.
- **Your writes are drafts.** Updating a value sets it to `draft`, and the audit log records your token as the
  actor. Mark a draft `reviewed` only when a person asked you to review it; tokens cannot approve.
- **On `409`, stop and re-read.** Someone else edited the string. Do not overwrite a person's change to make
  your write succeed.
- **Prefer `add_missing` imports** over `overwrite` when filling many strings at once.

## Figma plugin

**Implemented.** The [Figma plugin](../../packages/figma/README.md) is a client of the endpoints above, with a
project token scoped to `translations:read` and `translations:write`; there is no Figma-specific endpoint.

| Step                      | Call                                                                                                                 |
| ------------------------- | -------------------------------------------------------------------------------------------------------------------- |
| Preview the import        | `GET /projects/{project}` for the base language, then `GET /keys/{namespace:key}` per layer (`404`: create it).      |
| Import a new layer        | `POST /keys` with `translations.<base locale>` and `tags: ["figma"]`. A `409` means it exists: the plugin re-reads.  |
| Import a changed layer    | `PUT /keys/{key}/translations/{base locale}` with the version read in the preview. A `409` is reported, not retried. |
| Preview a language's copy | `GET /locales/{locale}/translations?format=json-flat&fallback=false`, so absent translations stay absent.            |

Decisions for RF-17:

- Repeated labels in one import share a key, and a layer maps to `<namespace>:<slug of its text>`, with a suffix
  when that key holds another text. The layer-to-key map is stored on the Figma document, not on the layers, so
  the original frame is never written to.
- Copies use approved texts only (`approved` and `outdated` by default), and a layer without one keeps its base
  text. Applying a language again replaces its copy.
- The plugin interface is English only: Figma gives plugins no interface language to follow.
- Cross-origin calls work with the default CORS settings (`api/*`, any origin): Figma plugins send requests from
  the origin `null`, with the token in the `Authorization` header and no cookies.

## Example: CI pipeline

Push new English keys from the codebase, then download every locale for the build:

```bash
# Push keys added in this commit without touching existing values.
curl -X POST "https://<your-locally-host>/api/v1/projects/checkout-app/imports" \
  -H "Authorization: Bearer $LOCALLY_TOKEN" \
  -F file=@lang/en.json -F locale=en -F format=json -F mode=add_missing

# Pull approved translations for each locale.
for locale in en pt-BR es; do
  curl -sf "https://<your-locally-host>/api/v1/projects/checkout-app/locales/$locale/translations?format=json" \
    -H "Authorization: Bearer $LOCALLY_TOKEN" -o "lang/$locale.json"
done
```
