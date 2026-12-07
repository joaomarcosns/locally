# Frontend

The web UI is React 19 with TypeScript, rendered through Inertia 3, styled with Tailwind CSS 4 and the
Tailwind CSS 4. Builds run through Vite Plus (`vp` in `package.json`).

## How the Go backend and React connect

**Implemented.**

There is no separate frontend API. Inertia lets a Go handler return a React page and its props directly:

```go
// handlers/projects/projects.go (sketch)
return inertia.Render(r, "projects/show", inertia.Props{
	"project": projectProps(project),
	"keys":    keyProps(keys),
})
```

```tsx
// resources/js/pages/projects/show.tsx
type Props = { project: Project; keys: Paginated<TranslationKey> };

export default function ProjectShow({ project, keys }: Props) { /* ... */ }
```

```mermaid
sequenceDiagram
    participant B as Browser (React)
    participant L as Go app
    B->>L: first visit: GET /acme-mobile/projects/checkout-app
    L-->>B: full HTML + page name + props as JSON
    Note over B: React boots and renders the page
    B->>L: link click (X-Inertia header)
    L-->>B: JSON only: next page name + props
    Note over B: React swaps the page, no full reload
    B->>L: form submit (useForm, PUT)
    L-->>B: redirect back with fresh props, or validation errors
```

Consequences worth knowing:

- **Props are the contract.** Everything a page needs arrives as props from its handler. Keep props small:
  send what the screen shows, not whole documents. Shape them explicitly, so MongoDB internals
  (embedded arrays, secret fields) never leak into TypeScript types by accident.
- **Validation errors come back automatically** to `useForm().errors`, keyed by field.
- **Shared props** (app name, flash status; later the logged-in user and current team) come from the `share`
  function passed to `inertia.Middleware` in `bootstrap/app.go`.
- **Routes are not typed yet.** The PHP starter kit generated TypeScript route helpers (Wayfinder); Laravel for
  Go has no equivalent today. **Open question:** generate route helpers from `laravel route:list` or keep
  URLs in one TypeScript module.

## Folder layout

**Implemented** for `pages`; the other folders are **Planned** and created with the first page that needs them.

| Folder | Holds |
|---|---|
| `resources/js/pages` | One file per Inertia page. The path is the name the handler renders (`Welcome`, `projects/show`). |
| `resources/js/layouts` | App shell, auth layout, settings layout. |
| `resources/js/components` | App-specific components (team switcher, modals). |
| `resources/js/components/ui` | UI primitives (button, dialog, select...). Owned by this repo; edit freely. |
| `resources/js/hooks` | Shared React hooks. |
| `resources/js/types` | Shared TypeScript types for props. |

## Planned pages

**Planned.**

| Page | Path | Purpose |
|---|---|---|
| `projects/index` | `/{team}/projects` | List and create projects. |
| `projects/show` | `/{team}/projects/{project}` | The translation editor (below). |
| `projects/settings` | `/{team}/projects/{project}/settings` | Locales, base locale, review policy. |
| `projects/tokens` | `/{team}/projects/{project}/tokens` | Create and revoke API tokens; shows a new token once. |
| `projects/activity` | `/{team}/projects/{project}/activity` | Project audit feed with filters. |
| `projects/import` | `/{team}/projects/{project}/import` | Upload a file, preview the diff, start the import job. |

All project pages sit inside a `{team}` route group protected by the team membership middleware.

## The translation editor

**Planned.** The screen translators live in. Sketch:

```
┌ Checkout app ─────────────────────────────── [ en → pt-BR ▾ ] [ Search… ] [ Filters ▾ ] ┐
│ Key                       │ en (base)            │ pt-BR                 │ State      │
├───────────────────────────┼──────────────────────┼───────────────────────┼────────────┤
│ checkout:button.pay       │ Pay now              │ Pagar agora           │ ● reviewed │
│ checkout:button.cancel    │ Cancel               │                       │ ○ missing  │
│ checkout:error.card       │ Card declined        │ Cartão recusado       │ ◐ outdated │
└───────────────────────────┴──────────────────────┴───────────────────────┴────────────┘
  Side panel (selected key): description, max length, placeholders, history from audit events
```

Behaviour:

- **Inline editing.** Clicking a cell edits it; saving sends that translation's current `version`. The cell shows a
  saving state, then the new state badge.
- **Conflicts.** A `409` opens a small dialog with "yours" and "theirs" and lets the translator pick or merge.
  Nothing is overwritten silently.
- **Large projects.** Keys are paginated server-side (cursor based) and the table is virtualised, so a project
  with 20,000 keys stays responsive. Search and filters (state, tag, namespace, missing in locale) run on the
  server.
- **Validation in the cell.** Placeholder mismatches against the base locale (`{count}` missing) and
  `max_length` overflows show as warnings before saving.
- **History.** The side panel lists audit events for the key and offers "restore", which saves the old value
  as a new change.
- **Keyboard first.** Enter saves and moves down, Tab moves across locales, Esc cancels.

**Open question:** real-time presence (showing who else is editing a key). It needs a WebSocket server
(Laravel Reverb), which adds a process to self-hosted installs. Version conflicts already prevent data loss
without it.

## Conventions

- Function components and hooks only.
- Props types are declared next to the page and mirror the API Resource that produces them.
- Server state comes from Inertia props and partial reloads (`router.reload({ only: ['keys'] })`). Do not add a
  client-side data cache library unless a screen genuinely needs one.
- Run `npm run check` (lint and format) and `npm run types:check` before committing.
