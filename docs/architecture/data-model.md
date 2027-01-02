# Data model

**Implemented** for the starter kit collections (users, passkeys, teams, memberships, invitations, sessions,
jobs); **Planned** for the rest. Every collection lives in MongoDB, as decided in
[decision 0001](../decisions/0001-mongodb-only.md); the cache lives in Redis.

## Design rules

1. **Model around reads.** The editor loads one key with all its locales at once, and the API exports one
   locale for a whole project. Documents are shaped for those two reads.
2. **Embed what is owned and bounded; reference what is shared or unbounded.** A key owns its translations
   (bounded by the number of locales), so they are embedded. Team membership keeps its own collection (see
   [`teams`](#teams)). Audit events are unbounded, so they live in their own collection.
3. **Every unit that users edit concurrently carries a `version` integer**: each translation (one key in one
   locale), each key's metadata, and each project. See [concurrency](#concurrency).
4. **IDs are MongoDB `ObjectId`s.** Public URLs use slugs or the key string, never raw IDs, where the
   starter kit already does so (teams use `slug`).
5. **Timestamps are UTC `Date` values** named `created_at`, `updated_at`, matching Laravel conventions.
6. **No cascading deletes in the database.** MongoDB has none; deletes that span collections run in an
   Action, inside a transaction, and are audited.

## Collections

```mermaid
erDiagram
    users ||--o{ team_members : "member of"
    teams ||--o{ team_members : has
    teams ||--o{ team_invitations : has
    teams ||--o{ projects : owns
    teams ||--o{ team_ai_providers : configures
    projects ||--o{ translation_keys : contains
    projects ||--o{ api_tokens : "is accessed by"
    projects ||--o{ webhooks : notifies
    projects ||--o{ glossary_terms : defines
    users ||--o{ passkeys : registers
    translation_keys ||--o{ audit_events : "is subject of"
    projects ||--o{ audit_events : scopes
```

| Collection                        | Origin      | Holds                                                                                                                                          |
| --------------------------------- | ----------- | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| `users`                           | Starter kit | Account, password hash, 2FA secret, `current_team_id`.                                                                                         |
| `passkeys`                        | Starter kit | WebAuthn credentials per user.                                                                                                                 |
| `teams`                           | Starter kit | Team name, slug, personal flag.                                                                                                                |
| `team_members`                    | Starter kit | One membership per user and team, with the role.                                                                                               |
| `team_invitations`                | Starter kit | Pending invitations by email.                                                                                                                  |
| `projects`                        | New         | Translatable product: locales, base locale, settings.                                                                                          |
| `team_ai_providers`               | New         | AI services a team set up: encrypted key or Ollama URL, model, which one is active. One per team and provider (unique index). **Implemented.** |
| `translation_keys`                | New         | One document per key, with every locale's translation embedded.                                                                                |
| `api_tokens`                      | Implemented | Hashed project-scoped tokens with scopes.                                                                                                      |
| `imports`                         | Implemented | One document per import job: status, counts, rejected rows.                                                                                    |
| `import_baselines`                | Implemented | The last value each imported file brought per key and locale, for conflict checks. See [import baselines](#import_baselines).                  |
| `webhooks`                        | Implemented | Project webhook URLs or Slack channels, event groups, and encrypted secrets. See [backend: webhooks](backend.md#webhooks).                     |
| `glossary_terms`                  | Implemented | Project terms with their agreed translation per locale and a note. See [glossary](#glossary-and-translation-memory).                           |
| `key_screenshots`                 | Implemented | Pictures of where a key's text appears. See [screenshots](#screenshots).                                                                       |
| `key_comments`                    | Implemented | Questions and answers on a key, with @mentions. See [comments](#comments).                                                                     |
| `releases`                        | Implemented | One document per frozen version of the delivery link. See [releases](#releases).                                                               |
| `release_files`                   | Implemented | The JSON of one language in one release. See [releases](#releases).                                                                            |
| `webhook_deliveries`              | Implemented | One document per webhook delivery attempt, removed after 30 days. See [backend: webhooks](backend.md#webhooks).                                |
| `github_connections`              | Implemented | A project's GitHub repository, base branch and file layout, with its pull request. See [backend: GitHub](backend.md#github-pull-requests).     |
| `audit_events`                    | New         | Insert-only change log. See [audit log](audit.md).                                                                                             |
| `sessions`, `jobs`, `failed_jobs` | Framework   | Laravel infrastructure, stored in MongoDB. The cache is in Redis.                                                                              |

## Documents

### `teams`

**Implemented.** Membership lives in its own `team_members` collection, one document per member, as the SQL
starter kit's pivot table did. A team document holds only the team:

```json
{
    "_id": { "$oid": "665f1c2e9b1e8a3d4c2a0001" },
    "name": "Acme Mobile",
    "slug": "acme-mobile",
    "is_personal": false,
    "created_at": { "$date": "2026-12-01T10:00:00Z" },
    "updated_at": { "$date": "2026-12-03T14:20:00Z" },
    "deleted_at": null
}
```

```json
// team_members
{
    "_id": { "$oid": "665f1c2e9b1e8a3d4c2a0200" },
    "team_id": "665f1c2e9b1e8a3d4c2a0001",
    "user_id": "665f1c2e9b1e8a3d4c2a0100",
    "role": "owner",
    "created_at": { "$date": "2026-12-01T10:00:00Z" },
    "updated_at": { "$date": "2026-12-01T10:00:00Z" }
}
```

Foreign keys are stored as ObjectId hex strings, the form Eloquent hands to PHP. A unique index on
`{ team_id, user_id }` keeps one membership per user and team.

Why a collection and not an embedded `members[]` array, which this page planned first: the starter kit's
controllers, policies, and tests already work with a `Membership` model, so the port keeps them unchanged,
and "which teams am I in?" is an indexed query on `user_id` either way. Embedding stays possible later if
reading a team with its members becomes a hot path.

Roles stay the starter kit's `owner`, `admin`, `member` (`App\Enums\TeamRole`). **Decided:** no extra roles
for now. Members translate; owners and admins also create and configure projects and approve translations.
Per-project grants can come later on top of team roles.

### `projects`

**Implemented.** Foreign keys are hex strings, as in `team_members`.

```json
{
    "_id": { "$oid": "665f1c2e9b1e8a3d4c2a0200" },
    "team_id": "665f1c2e9b1e8a3d4c2a0001",
    "slug": "checkout-app",
    "name": "Checkout app",
    "base_locale": "en",
    "locales": ["en", "pt-BR", "es"],
    "settings": {
        "require_review": true,
        "fallback_locales": { "pt-PT": "pt-BR" }
    },
    "locale_access": { "665f1c2e9b1e8a3d4c2a0101": ["pt-BR"] },
    "version": 3,
    "created_at": { "$date": "2026-12-04T09:00:00Z" },
    "updated_at": { "$date": "2026-12-05T11:30:00Z" }
}
```

`locale_access` limits members (the Member role) to editing some languages, by user id; a member who is not
listed edits every language. Owners and admins are never limited, since they can change this setting
themselves. It is set per member in the project settings (`SetLocaleAccess`, version-checked on the project,
audited as `project.locale_access_changed` with the member as subject) and enforced by
`ProjectPolicy::translate` on every web save, including the base text and the New key dialog. API tokens
belong to the project and are not limited by it.

`settings.fallback_locales` maps a language to the language it falls back to (absent or `{}` for none). A
language without an edge falls back to the base language, as before. **Decision:** edges are per language and
may chain (`pt-AO` → `pt-PT` → `pt-BR`), always ending at the base language; the base language has none. Owners
and admins set them in project settings → Fallback languages (`SetFallbackLocales`, version-checked, audited as
`project.fallbacks_changed`); unknown languages, the base language, self-links and cycles are rejected.
`Project::resolveText` is the one resolver: a language's own text when its state is exported, else the first
language on its chain whose text is, else the base text. Export, the delivery link and new releases all use it
through `ExportTranslations`, so a draft is never exposed through a fallback. Nothing is copied: progress counts
and the `missing` filter still count the language's own texts, and the editor shows the fallback text and its
language next to the empty cell (the base text is not repeated there). Saving the edges purges the delivery link's
cache for every language; existing releases keep the texts they froze. A removed language stops a chain until it is
added again. The SDKs take the same map as `fallbackLocales`, for offline starts only: the link already fills the
texts.

`delivery_key` (`dlv_…`, absent when off) is the public key of the project's delivery link
(`GET /api/v1/delivery/{key}/{locale}`). **Decision:** it is stored in plain text with a unique sparse index,
unlike API tokens, because it is meant to ship inside apps and only reads approved texts. Owners and admins turn
it on, replace it, or turn it off in project settings (`SetDelivery`, version-checked, audited as
`project.delivery_changed` without the key).

#### Releases

A release freezes what the delivery link serves at one moment, so an app can ask for `?release=v2.3` and keep
those texts while the project goes on changing. `releases` holds one document per release (`project_id`,
`name`, `locales`, `keys`, `created_by` as the user's name, `created_at`) and `release_files` one per language,
with `body` holding the exact JSON the link returns (approved and outdated texts, then the fallback languages' and the base text where a language has none), so
serving a version is one indexed read. Names are 1 to 40 letters, numbers, dots, dashes or underscores, unique per
project; a project keeps at most 50 (`Release::MAX_PER_PROJECT`). Owners and admins create and delete them in
project settings (`CreateRelease`, `DeleteRelease`, audited as `release.created` and `release.deleted`). Releases
are never edited, so they need no version check; a deleted name can be reused.

### Glossary and translation memory

**Implemented.** `glossary_terms` holds `{project_id, term, translations: {locale: text}, note, version}`; a
language without a translation means "keep the term as is". Owners and admins add, edit, and remove terms on the
project's Glossary page (`AddGlossaryTerm`, `UpdateGlossaryTerm`, `RemoveGlossaryTerm`, audited as
`glossary.term_added`, `glossary.term_updated`, and `glossary.term_removed`). Edits are version-checked: a term
changed by someone else meanwhile returns an error instead of being overwritten. A term applies to a key
when its base text contains the term, case-insensitively (a substring match, so `cart` also matches `carts`).
The key panel lists the terms that apply (`GET …/keys/{key}/context?locale=`), and every AI request, single or
batch, includes them as instructions.

Translation memory is the same endpoint's `memory`: up to five approved translations, in that language, of keys
whose base text is the same or similar, in any of the team's projects with the same base language
(`App\Support\TranslationMemory`). Similarity is 100 minus the edit distance as a share of the longer text,
ignoring case; matches below 75% are left out, and each match shows its score. A translator with access to the
language can use one with a click, which saves it as a draft. AI requests send up to three of them per language as examples; see
[backend: translation memory in AI requests](backend.md#configuration). The lookup scans up to 20,000 approved keys
without an index. **Open question:** a search index for teams beyond that.

Removing a locale from `locales` hides its translations from exports but does not delete them. Deleting
the data is a separate, audited action.

Locales are BCP 47 tags limited to language, optional script, and optional region (`en`, `pt-BR`,
`zh-Hans`, `es-419`); `App\Support\Locales` normalizes input such as `pt_br` to `pt-BR`. The slug comes from
the name and is unique per team (`checkout-app`, `checkout-app-2`).

### `translation_keys`

The central collection. One document is one key in one project, with all its locales.

**Implemented** for keys, descriptions, and translations (`App\Models\TranslationKey`, Actions in
`app/Actions/Translations`), and `max_length` (set when the key is created, or by owners and admins in the
editor's key panel through `UpdateKey`, which bumps the key `version` and records `key.updated`). `tags` work the
same way (lowercase `[a-z0-9_-]`, up to 20 per key). Renaming is still planned. **Decided:** deleting a key
removes the document instead of setting `deleted_at`; the `key.deleted` audit event keeps its description,
`max_length`, tags, and every translation, so `RestoreKey` can recreate it under the same `_id` (its history
continues) and the unique index stays simple. Restored texts start again at version 1.

**Implemented: branch isolation (RF-11).** <a id="branches"></a>A key can live on a translation branch: work that
is not published yet, such as the keys of a feature branch in the product's repository. This part keeps branches
apart; [merging and deleting](#branch-merge) a branch follows. **Decided:**

- A branch is a name inside one project, stored on the key as `branch` (1 to 100 letters, numbers, `.`, `/`, `-`
  and `_`, starting with a letter or number, so `feature/login` works). Main is no `branch` field at all (or
  `null`), and `main` is accepted as its name. Keys from before branches are on main without being rewritten.
- The unique index is `{ project_id, branch, namespace, key }`: the same `namespace:key` can exist once on main
  and once on each branch, as separate documents with their own versions. A branch holds only the keys added on it,
  not a copy of main.
- `TranslationKey` has a global scope that reads main only. Every query that does not ask for a branch (the
  editor and its search and namespace filter, review and bulk review, the review digest, export, releases and the
  delivery link, translation memory, AI batches, project progress, comments, screenshots and key history) never
  sees branch keys. Code that works on a branch calls `TranslationKey::onBranch($branch)`; the Actions that update
  a key they were given (`SaveTranslation`, `UpdateKey`, `MarkReviewed`, `ApproveTranslation`) match it on its own
  branch. Raw aggregations filter `branch: null` themselves.
- The public API takes an optional `branch` (query or body field) on every key endpoint and on imports
  (`docs/api/README.md#branches`). Without it a request works on main exactly as before. A key on another branch,
  or on a branch when the request names main, is not found (`404`), for reads and writes alike. `KeyResource` and
  the API `ImportResource` report `branch` (`main` for main).
- Audit events of a branch key carry `subject.branch` (main events keep their old shape). `RestoreKey` brings a
  deleted key back on the branch it was deleted from. Webhooks are not sent for events with a `subject.branch`:
  branch work is unpublished. The progress dashboard leaves those events out; the audit log and activity feed
  still list them.
- An import on a branch (`imports.branch`) compares the file with that branch's keys and moves that branch's
  baselines only, so the same file imported on main and on a branch never conflicts with itself.
- Migration `2027_01_02_000001_scope_keys_by_branch` builds the new unique indexes on `translation_keys` and
  `import_baselines` first, then drops the old ones if they are still there, so it can run again after a failure
  and uniqueness holds at every step. Rolling back fails while a branch shares a key name with main.

**Implemented: switching, merging and deleting branches (RF-11).** <a id="branch-merge"></a>`MergeBranch` and
`DeleteBranch` (`app/Actions/Translations`) serve both the editor and the API (`docs/api/README.md#branches`),
and the CLI calls the API, so all three agree. **Decided:**

- A branch key records `base_versions`: main's translation versions (by locale) when `CreateKey` added it, or
  `null` when main had no such key. It is the merge base.
- The preview compares each branch text three ways. Main has no key: `created`. Main has no text in that locale:
  `added`. Same text: `unchanged`. Main's version still equals the base: `updated` (the branch wins). Otherwise
  main changed it too: `conflict`. Keys without a base (restored on a branch, or added before the base existed) treat
  every differing text as a conflict. Texts only main has are kept; key metadata on main is kept, and a new
  key takes the branch key's description, tags and `max_length`.
- A merge publishes the selected keys (all by default). Every conflict of a selected key needs a choice, `branch`
  or `main`, carrying the main version the preview showed; a missing or stale choice merges nothing
  (`UnresolvedMergeConflicts`, API `409 merge-conflict`, editor validation error).
- Each key is published on its own, not in one transaction for the whole branch: new keys go through `CreateKey`
  (base text approved, others drafts, so they enter main's review queue) and changed texts through
  `SaveTranslation` with main's version (target languages first, the base language last, because saving the base
  outdates approved translations). Then one transaction records `key.merged` on the main key and removes the
  branch key. A key whose main text changes between the check and the write stays on the branch and is reported.
  An interrupted merge is finished by running it again: texts already written are `unchanged` the next time, so
  only the removal is left. Main events of a merge (`key.created`, `translation.updated`, `key.merged`) reach
  webhooks like any main change.
- Deleting a branch removes its keys and its import baselines in one transaction with one `branch.deleted` event
  that lists the discarded keys; main and other branches are never touched. Main can be neither merged nor
  deleted. Comments, screenshots and history stay with the branch key's id; they do not follow a merged key to main.
- The editor takes `?branch=` and shows only that branch's keys, with a switcher listing `main` and every branch
  that holds keys (`TranslationKey::branchesIn`). Saves and new keys on that view go to the branch. Merging and
  deleting are for people who can change the project, with a preview dialog for merges and a confirmation for
  deletion. A branch starts with its first key, added through the API or a CLI `push --branch`.
- The CLI takes `--branch` on `push` (import and metadata) and `scan`; `pull` reads main only and refuses it. New
  commands: `branches`, `merge --branch <name>` (prints the preview; conflicts need `--prefer branch|main`;
  `--dry-run` changes nothing) and `delete-branch --branch <name> --yes`.

**Implemented: editor search.** <a id="editor-search"></a>The editor's search box uses one native MongoDB text index
(`translation_keys_search`, migration `2026_12_27_000002_index_translation_keys_for_search`). **Decided:** a text
index, not Atlas Search, so local development and self-hosted installs need no Atlas. It covers three fields
only:

- `key` and `description`, as stored.
- `search_values`, a derived list of the translation texts in the project's current `locales`. Language codes,
  states, authors, tags and namespaces are not searchable, and the texts of a removed language are not found
  (they stay in `translations`). `TranslationKey::reindexSearch()` rebuilds it in one server-side update from the
  stored translations, inside the caller's transaction: `CreateKey`, `SaveTranslation` (so the editor, imports,
  AI batches and the API), `ApproveTranslation` when the reviewer corrects the text, `RestoreKey`, and
  `UpdateProject` when languages are added or removed (the whole project). A deleted key leaves the index with its
  document. The migration backfills existing keys.

Matching is whole words, case- and accent-insensitive, with no stemming (`default_language: none`, since texts
come in every language). The search combines with the state, tag and namespace filters and the project. Results
are ranked by text score (a key name match weighs 10, a description 5, a text 1), then by `_id`, so tied keys
keep one order. A search cursor holds the score, the ID and a hash of the filters (`TranslationKey::searchCursor`):
a cursor from other filters, or an editor-order cursor, starts again at the first page. An empty or blank search
lists keys in editor order.

**Implemented: length limits per platform.** `length_limits` holds an optional positive limit for `ios`,
`android`, and `web` (1 to 10000 characters each; absent or `null` when none is set). A platform without its
own limit uses the legacy `max_length`, so keys from before stay as they were. **Decided:**

- Length is counted in characters (code points, `mb_strlen`), not bytes; the editor counts the same way.
- The editor warns (`too_long`) against the strictest limit that applies and names every platform that shares
  it, so a tie (`ios` and `android` both 8) names both. `TranslationKeyResource` sends it as `length_limit`.
- `UpdateKey` replaces the whole `length_limits` object when given one (all empty clears it) and keeps it when
  the caller leaves it out, so a metadata patch that does not mention it never drops platform settings. The
  change is part of `key.updated`, and `key.deleted` keeps it for `RestoreKey`.
- Exports apply the limit of the format's platform (`TranslationFile::PLATFORMS`): `apple-strings` is `ios`,
  `android-xml` is `android`, `json` and `json-flat` are `web`. XLIFF, ARB, and PO reach several platforms or
  translators' tools, so no limit applies to them. A text over the limit is exported unchanged (never
  truncated) and reported in the `X-Locally-Length-Violations` (count) and `X-Locally-Length-Violation-Keys`
  (first 50 keys) headers of both the web download and `GET /api/v1/…/translations`. The delivery link and
  releases do not report them.

```json
{
    "_id": { "$oid": "665f1c2e9b1e8a3d4c2a0300" },
    "project_id": { "$oid": "665f1c2e9b1e8a3d4c2a0200" },
    "namespace": "checkout",
    "key": "button.pay",
    "description": "Primary button on the payment step. Max 20 characters.",
    "tags": ["mobile", "critical"],
    "max_length": 20,
    "length_limits": { "ios": 16, "android": 18 },
    "translations": {
        "en": {
            "value": "Pay now",
            "state": "approved",
            "version": 2,
            "updated_by": { "$oid": "665f1c2e9b1e8a3d4c2a0100" },
            "updated_at": { "$date": "2026-12-04T09:10:00Z" }
        },
        "pt-BR": {
            "value": "Pagar agora",
            "state": "reviewed",
            "version": 4,
            "updated_by": { "$oid": "665f1c2e9b1e8a3d4c2a0101" },
            "updated_at": { "$date": "2026-12-05T08:02:00Z" }
        },
        "es": {
            "value": "Pagar ahora",
            "state": "draft",
            "version": 1,
            "updated_by": { "$oid": "665f1c2e9b1e8a3d4c2a0101" },
            "updated_at": { "$date": "2026-12-05T08:05:00Z" }
        }
    },
    "version": 3,
    "created_at": { "$date": "2026-12-04T09:10:00Z" },
    "updated_at": { "$date": "2026-12-05T08:05:00Z" },
    "deleted_at": null
}
```

The top-level `version` covers the key's own metadata (`description`, `tags`, `max_length`, `length_limits`,
rename). Each
translation has its own `version`, so a pt-BR save never conflicts with an es save on the same key.

**Key identity.** `namespace` is required; keys created without one go to `common`. Namespaces match
`[a-z0-9_-]+` and never contain `:`, which is why `namespace:key` is an unambiguous identifier in URLs and
exports. Keys match `[A-Za-z0-9_.-]+`. These rules are the builder's call made here; change them only together
with the API docs.

Why embed translations instead of one document per locale:

- The editor's main read is "this key in every locale". Embedding makes it one document fetch.
- A key has at most a few dozen locales, each a short string, so the document stays far below MongoDB's
  16 MB limit.
- Changing several locales of one key is a single-document write, which MongoDB applies atomically.

The cost: exporting one locale reads every key document and projects only that locale
(`{"translations.pt-BR": 1, "key": 1, "namespace": 1}`). The index below keeps that a single index-backed
scan per project.

Values are plain strings. ICU MessageFormat placeholders and plurals (`{count, plural, one {# item} other {# items}}`)
are stored as written and validated on save. **Decided:** variables use ICU syntax, `{name}` and plurals.
**Decided:** the server parses every saved value (`App\Support\IcuMessage`) and rejects broken syntax, such as
an unclosed brace or a plural without `other`. A translation whose variables differ from the base text is
saved, and the editor shows the difference as a warning, because some languages reword around a variable on
purpose.

When the base text has a `plural` or `selectordinal`, the editor lists under the translation the forms the target
language needs (from the browser's CLDR data, `Intl.PluralRules`), with example numbers, marks the ones the draft
already has, and offers a template with every form, filled with the base text's options (`resources/js/lib/plural.ts`).
A missing form is a hint, not an error: ICU falls back to `other`.

#### Translation states

```mermaid
stateDiagram-v2
    [*] --> missing
    missing --> draft: value saved
    draft --> reviewed: reviewer accepts
    reviewed --> draft: returned for correction
    outdated --> draft: returned for correction
    reviewed --> approved: approver accepts
    draft --> draft: value edited
    reviewed --> draft: value edited
    approved --> draft: value edited
    approved --> outdated: base locale value changed
    reviewed --> outdated: base locale value changed
    outdated --> draft: value edited
```

**Decided:** people approve in one step: an owner or admin takes a `draft`, `reviewed`, or `outdated`
translation straight to `approved`. `reviewed` is an optional middle state that API tokens set
(`MarkReviewed`, only from `draft`) for automated checks; tokens can never approve. The web app does not set
`reviewed` itself yet.

**Implemented** (`ApproveTranslation`, permission `translation:review`). The review queue lists `draft`, `reviewed`,
and `outdated` translations of one language, oldest first. Approving is version-checked like any save, and the
reviewer may correct the text in the same step. An approved translation also stores `reviewed_by` and
`reviewed_at`.

**Implemented** (RF-12, `ApproveTranslation::handleMany`, `POST /{team}/projects/{project}/review`). Reviewers select
rows on the current page and approve them or return them for correction in one request of at most 100 rows, each
with its key, locale and version. Every row goes through the single-item path on its own, with its own version
predicate, transaction and audit event, so a stale row never blocks the others. The response flashes
`reviewResults`, one `{key, locale, status}` per row: `approved` or `returned`, or `conflict` (stale or no longer
pending), `duplicate` (the same key and locale earlier in the request, not applied again), `not_found` (no such key
in this project, including keys of other projects) or `invalid` (not a target language). The page shows the count
and the reason on each failed row, and keeps the failed rows selected; a retry uses the versions the queue reloaded.

**Decided:** returning is not a new state. A returned translation becomes `draft`, keeps its text, and stores
`returned_by` and `returned_at`; the queue skips it until its translator saves it again, which replaces the
translation and drops the marker. Approving also removes it. Returning records `translation.state_changed` with
`returned` going from `false` to `true`. A reviewer who only wants to fix the text still edits and approves it.

Base-locale text is the source, so saving it sets `approved`; target-locale saves set `draft`.

`missing` is not stored: a locale absent from `translations` is missing. Editing the base locale moves every
other locale that was `reviewed` or `approved` to `outdated`, in the same write. When
`settings.require_review` is `false`, the API exports `draft` values too.

### Screenshots

**Implemented.** `key_screenshots` holds `{project_id, key_id, path, name, mime, size, uploaded_by}`. The file
is on the default filesystem disk (`FILESYSTEM_DISK`), outside the public folder, and is served only through
`GET …/keys/{key}/screenshots/{screenshot}` after the same `view` check as the editor, with `nosniff`. Anyone on
the project sees a key's screenshots in its side panel; people who can change the project add and remove them
(`AddKeyScreenshot`, `RemoveKeyScreenshot`, audited as `key.screenshot_added` and `key.screenshot_removed`).
PNG, JPEG and WebP only (SVG can carry scripts), up to 5 MB each and 10 per key. Deleting a key keeps its
screenshots, so restoring the key brings them back; the files of a key that is never restored, or of a deleted team, stay on disk.

**Implemented.** API tokens with the `screenshots:write` scope attach screenshots through
`POST /api/v1/projects/{project}/keys/{key}/screenshots`, with the same `AddKeyScreenshot`, checks and path.
Decision (RF-16): an API upload stores the token's creator as `uploaded_by` and records the token as the audit
actor. The JS SDK's collector (`locally-js/screenshots`) is the intended client: it is off unless `enabled: true`
and the build is a development build (`process.env.NODE_ENV === 'development'`), so production builds and builds
without `NODE_ENV` never capture or send. It captures only elements marked `data-locally-surface`, never one with
a password field, and attaches the one capture to each visible `data-locally-key` on it (at most 20). The app
supplies the capture function, so the SDK stays without dependencies.

### Comments

**Implemented.** `key_comments` holds `{project_id, key_id, author_id, body, mentions}`. Anyone on the project
reads and writes a key's comments in its side panel (`AddKeyComment`, audited as `key.comment_added`); the author
and people who can change the project remove them (`RemoveKeyComment`, `key.comment_removed`). Typing `@` lists
the team's members by name only, never their e-mail. A mention counts when the person was picked from that list,
is on the team, is not the author, and `@Name` is still in the text; each one gets an e-mail with a link to the
key, sent after the comment is saved. The audit events keep the comment's text, so removing a comment does not
erase it from the log ([audit log](audit.md) is append-only).

**Implemented.** Each person can turn mention e-mails off, in profile settings next to the review digest or
with the signed one-click link in every mention e-mail (`users.mention_emails = false`; a personal preference,
so not audited). Decision (RF-05): a missing field means on, so existing accounts keep getting the e-mails until
they opt out. The link is signed for that person and this preference only; opening it again keeps the e-mails
off, even after they were turned back on in settings. The queued e-mail checks the preference when it is sent,
so turning it off also stops e-mails already waiting in the queue. The comment and its `mentions` are saved
either way, and the mention still shows in the app.

### `api_tokens`

```json
{
    "_id": { "$oid": "665f1c2e9b1e8a3d4c2a0400" },
    "project_id": { "$oid": "665f1c2e9b1e8a3d4c2a0200" },
    "name": "GitHub Actions",
    "token_hash": "sha256:<hex digest>",
    "prefix": "lcl_8f3a",
    "scopes": ["translations:read", "translations:write"],
    "created_by": { "$oid": "665f1c2e9b1e8a3d4c2a0100" },
    "last_used_at": { "$date": "2026-12-06T22:00:00Z" },
    "expires_at": null,
    "revoked_at": null,
    "created_at": { "$date": "2026-12-04T09:20:00Z" }
}
```

**Implemented.** The plain token is shown once at creation and never stored; revoking sets `revoked_at` and
keeps the document. `expires_at` is not set by the web app yet. `prefix` lets users recognise a token in the UI
and lets secret scanners match leaked tokens. Scopes are listed in [the API docs](../api/README.md#scopes).

### `imports`

```json
{
    "_id": { "$oid": "665f1c2e9b1e8a3d4c2a0a00" },
    "project_id": { "$oid": "665f1c2e9b1e8a3d4c2a0200" },
    "locale": "en",
    "format": "json",
    "mode": "add_missing",
    "namespace": null,
    "file_name": "en.json",
    "path": "imports/<random>.json",
    "status": "completed",
    "counts": { "created": 12, "updated": 0, "skipped": 340, "rejected": 1 },
    "error": null,
    "rejected_rows": [
        {
            "key": "checkout:Bad Key",
            "reason": "Key contains invalid characters."
        }
    ],
    "resolutions": [
        { "key": "checkout:button.pay", "choice": "file", "version": 4 }
    ],
    "actor": {
        "type": "api_token",
        "id": "665f1c2e9b1e8a3d4c2a0400",
        "display": "GitHub Actions"
    },
    "created_at": { "$date": "2026-12-06T22:00:00Z" },
    "finished_at": { "$date": "2026-12-06T22:00:04Z" }
}
```

**Implemented.** `status` moves `queued` → `running` → `completed` or `failed`; `error` says why a failed
import stopped. The uploaded file is stored on the local filesystem disk under `path` and deleted when the job
finishes, whatever the outcome; only this summary is kept. With `namespace`, every key in the file goes into
that namespace (an app's own `en.json`); without it, the file's top level names the namespaces, as in
Locally's exports. At most 100 `rejected_rows` are kept; `counts.rejected` has the full number. `resolutions`
holds the side chosen on the preview for each conflict (see [import baselines](#import_baselines)) and the
translation version the choice was made against.

### `import_baselines`

```json
{
    "_id": { "$oid": "665f1c2e9b1e8a3d4c2a0b00" },
    "project_id": { "$oid": "665f1c2e9b1e8a3d4c2a0200" },
    "source": "en.json",
    "locale": "en",
    "key": "checkout:button.pay",
    "value": "Pay {amount}",
    "updated_at": { "$date": "2026-12-06T22:00:04Z" }
}
```

**Implemented.** One document per project, branch, source, locale and key: the value this file brought the last
time the row was imported. `branch` is absent (main) unless the import ran on a [branch](#branches). The source is the uploaded file's name, so `en.json` and `app.json` keep separate baselines
(decision: the file name is the only identity an upload has; renaming a file starts it over without a
baseline). With `overwrite`, an import compares three values per key: the base, the file's value and the
current text in Locally.

| Base, file, current                    | Result                                                               |
| -------------------------------------- | -------------------------------------------------------------------- |
| No baseline yet (first import)         | The file's text replaces the current one, as before.                 |
| File equals current                    | Kept, nothing to do.                                                 |
| Only the file changed (current = base) | The file's text replaces the current one.                            |
| Only Locally changed (file = base)     | Locally's text is kept.                                              |
| Both changed, differently              | A conflict: the preview shows all three values and a person chooses. |

`add_missing` never replaces a text, so it never conflicts. The web import refuses to start until every
conflict on the preview has a choice (`file` or `current`). The API cannot choose, so it rejects each
conflicting row when the import runs. The queued import checks each choice against the translation's version
from the preview: a text edited after the preview is rejected, not overwritten, and needs a new preview.

A row's baseline moves to the file's value only after the row is written successfully: when Locally now holds
the file's text, or a person chose to keep Locally's text (so the same file does not ask again). A rejected or
failed row, or a text kept by `add_missing`, keeps its old baseline. The baseline is written after the row's
transaction, not inside it, because `SaveTranslation` and `CreateKey` open their own; if that write is lost,
the next import sees the file's text already in Locally and moves it then. Running the same import again
therefore changes nothing. Baselines are bookkeeping, not user data, so they record no audit event.

### `audit_events`

Described in full in [audit log](audit.md#event-shape).

## Indexes

| Collection           | Index                                                                                                                       | Why                                                                                                                                                                                                    |
| -------------------- | --------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `users`              | `{ email: 1 }` unique                                                                                                       | Login lookup; one account per email.                                                                                                                                                                   |
| `teams`              | `{ slug: 1 }` unique                                                                                                        | Teams are routed by slug.                                                                                                                                                                              |
| `team_members`       | `{ team_id: 1, user_id: 1 }` unique, `{ user_id: 1 }`                                                                       | One membership per user and team; "which teams am I in?"                                                                                                                                               |
| `team_invitations`   | `{ code: 1 }` unique                                                                                                        | The invitation link's code (starter kit).                                                                                                                                                              |
| `team_invitations`   | `{ team_id: 1, email: 1 }` (not unique)                                                                                     | Lookup. Accepted and expired invitations stay in the collection, so uniqueness of _pending_ invitations per lowercased email is enforced by the existing `UniqueTeamInvitation` rule, not by an index. |
| `projects`           | `{ team_id: 1, slug: 1 }` unique                                                                                            | Project URLs are unique per team.                                                                                                                                                                      |
| `translation_keys`   | `{ project_id: 1, branch: 1, namespace: 1, key: 1 }` unique                                                                 | Key identity per branch (main is no `branch`) and the export scan. See [branches](#branches).                                                                                                          |
| `translation_keys`   | `{ project_id: 1, updated_at: -1 }`                                                                                         | "Recently changed" list and incremental sync.                                                                                                                                                          |
| `translation_keys`   | `{ project_id: 1, tags: 1 }`                                                                                                | Tag filters in the editor.                                                                                                                                                                             |
| `translation_keys`   | `{ project_id: 1, namespace: 1, key: 1, _id: 1 }`                                                                           | The editor's cursor pagination (namespace, key, then ID).                                                                                                                                              |
| `translation_keys`   | text index `translation_keys_search` on `key` (weight 10), `description` (5), `search_values` (1), `default_language: none` | Editor search, ranked by text score. **Decided:** native text index, not Atlas Search, so any MongoDB works (see [Editor search](#editor-search)).                                                     |
| `api_tokens`         | `{ token_hash: 1 }` unique                                                                                                  | Authenticate a request in one lookup.                                                                                                                                                                  |
| `projects`           | `{ delivery_key: 1 }` unique, sparse                                                                                        | Find the project of a delivery link in one lookup.                                                                                                                                                     |
| `webhooks`           | `{ project_id: 1 }`                                                                                                         | The webhooks to notify for each audited change.                                                                                                                                                        |
| `glossary_terms`     | `{ project_id: 1, term: 1 }` unique                                                                                         | One entry per term and project.                                                                                                                                                                        |
| `key_screenshots`    | `{ key_id: 1 }`                                                                                                             | A key's screenshots.                                                                                                                                                                                   |
| `key_comments`       | `{ key_id: 1, created_at: 1 }`                                                                                              | A key's comments in order.                                                                                                                                                                             |
| `import_baselines`   | `{ project_id: 1, branch: 1, source: 1, locale: 1, key: 1 }` unique                                                         | One baseline per branch, file, language and key; all of a file's baselines in one read.                                                                                                                |
| `releases`           | `{ project_id: 1, name: 1 }` unique                                                                                         | One name per project; find a version by name.                                                                                                                                                          |
| `release_files`      | `{ release_id: 1, locale: 1 }` unique                                                                                       | One file per language of a release.                                                                                                                                                                    |
| `webhook_deliveries` | `{ webhook_id: 1, attempted_at: -1 }`, TTL on `attempted_at` (30 days)                                                      | The newest attempts per webhook; old ones expire.                                                                                                                                                      |
| `github_connections` | `{ project_id: 1 }` unique                                                                                                  | One repository per project.                                                                                                                                                                            |
| `audit_events`       | see [audit log](audit.md#indexes)                                                                                           |                                                                                                                                                                                                        |

Indexes are created by Laravel migrations (`Schema::create` with the MongoDB schema builder), so every
environment gets the same set. A migration that adds a unique index to existing data must first check for
duplicates and fail with a clear message.

## Concurrency

Translators edit the same keys at the same time. Last write wins would lose work silently, so every write is
conditional on the version of the unit being changed. Saving one translation checks only that locale's version:

```js
db.translation_keys.updateOne(
    {
        _id: ObjectId('665f1c2e9b1e8a3d4c2a0300'),
        'translations.pt-BR.version': 4,
    },
    {
        $set: {
            'translations.pt-BR.value': 'Pagar já',
            'translations.pt-BR.state': 'draft',
            updated_at: new Date(),
        },
        $inc: { 'translations.pt-BR.version': 1 },
    },
);
```

Editing key metadata checks the top-level `version`. Editing the **base locale** value also moves the other
`reviewed` and `approved` locales to `outdated` and increments their versions in the same write: a translator
saving against the old source text then gets a conflict and sees the new source, which is the intended
behaviour. Version scope (per translation, not per key) is the builder's call made here.

`matchedCount: 0` means someone else saved first. The Action raises `VersionConflict`; the web UI shows both
values and the API answers `409 Conflict` with the current document. The client retries with the new version
only after a person (or the calling program) decides which value wins.

## Transactions

MongoDB applies a single-document write atomically. Anything that touches more than one document runs in a
multi-document transaction:

- a translation change plus its audit event (always, see [audit log: atomicity](audit.md#atomicity));
- bulk imports, one transaction per key with its audit events, so a rejected row or a concurrent edit affects
  only that key;
- deleting a project, which soft-deletes its keys and revokes its tokens.

Transactions need a replica set. This is why production and local development both run MongoDB as a replica
set, even with one node.

## Deleting a team

**Open question.** Teams are soft-deleted in the starter kit, but `TeamController::destroy` hard-deletes
memberships and invitations, so a restored team has no members. What happens to a deleted team's projects,
keys, and tokens (tokens must stop working at once) needs a decision before projects exist.

## Soft deletes

`teams` (already, in the starter kit) and `projects` (planned) use `deleted_at`. `translation_keys` do not: a
deleted key is removed and restored from its audit event (see [translation_keys](#translation_keys)). Purging is an
explicit, audited admin action. **Open question:** retention period before automatic purge.
