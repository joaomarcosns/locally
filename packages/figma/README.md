# Locally for Figma

A Figma plugin that turns the text layers of selected frames into Locally keys, and applies each language to a
copy of the frame. It only uses Figma's plugin API (`figma.currentPage.selection`, `clone`, `loadFontAsync`,
`clientStorage`, plugin data on the document) and the public [Locally API](../../docs/api/README.md). There is no
build step: Figma runs `code.js` and `ui.html` as they are.

## Install for development

In the Figma desktop app: **Plugins → Development → Import plugin from manifest…** and pick
`packages/figma/manifest.json`. Then create a project API token in Locally with `translations:read` and
`translations:write`, and enter the Locally URL, the project slug, the token and a namespace (default `figma`)
in the plugin.

The token is kept in Figma's `clientStorage`, on that computer only. It is never written to the Figma file, and
the plugin ships with no credentials.

## Import texts

Select one or more frames and click **Preview import**. Nothing is written yet. The preview lists every text
layer, nested layers included, with the key it maps to:

- `create`: a new key `<namespace>:<slug of the text>`, with the text as its approved base-language text and
  the tag `figma`.
- `same`: the key already has this text. Repeated labels (two "Cancel" buttons) share one key, and a
  different text whose slug is taken gets a suffix (`cancel_2`).
- `update`: the layer was imported before and its text has changed since. The import saves the new base text
  with the version read in the preview. If someone changed that key in Locally since then, the API answers `409`
  and the plugin reports the key instead of overwriting it.

**Import texts** writes the plan. Which key each layer is, and which copy each frame has, is stored on the
document (`figma.root` plugin data, keyed by node id), so a rerun maps the same layers to the same keys and creates
no duplicates. Layers that only hold spaces are skipped.

## Apply languages

Enter languages (`pt-BR, es`) and click **Preview translations**. The plugin reads the approved texts of each
language (`format=json-flat&fallback=false`) and shows what each layer would get. A layer keeps its base text
when it was never imported, when the language has no approved translation for it, or when its font is missing
on this computer.

**Create copies** duplicates each selected frame once per language, names the copy `<frame> [<locale>]`, places
it to the right of the original and writes the translations into the copy. The original frame is never changed.
Applying a language again replaces that language's earlier copy, so there is one copy per language.

## Tests

```bash
npm --prefix packages/figma test
```

The tests run `code.js` in Node against a fake Figma document (repeated labels, nested layers, a missing font)
and a fake Locally API with its `409` rules. They run in `composer ci:check`.
