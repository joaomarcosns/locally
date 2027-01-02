# locally-cli

Pull and push translations between your repository and a [Locally](../../README.md) project. Node 18 or
newer, no dependencies.

## Setup

Add `locally.json` at the root of your repository:

```json
{
    "url": "https://locally.example.com",
    "project": "checkout-app",
    "path": "src/locales/{locale}.json",
    "format": "json"
}
```

| Field       | Meaning                                                                                                                   |
| ----------- | ------------------------------------------------------------------------------------------------------------------------- |
| `url`       | Your Locally address. `LOCALLY_URL` overrides it.                                                                         |
| `project`   | The project slug.                                                                                                         |
| `path`      | Where each language file lives; `{locale}` becomes the language tag.                                                      |
| `format`    | `json` (default), `json-flat`, `android-xml`, `apple-strings`, `xliff`, `arb`, or `po`.                                   |
| `namespace` | Optional. Pull and push only this namespace, for apps whose files hold one namespace each.                                |
| `metadata`  | Optional. A JSON file of key descriptions and tags that `push` sends after the import (see below).                        |
| `scan`      | Optional. `{"src": ["src"], "functions": ["t", "i18n.t"]}` for `scan`: the folders to read and the calls that take a key. |

Create an API token in project settings → API tokens and put it in `LOCALLY_TOKEN`. Use a CI secret; never
commit it or put it in app code.

## Commands

```bash
npx locally-cli pull            # every project language, approved texts (drafts too when review is off)
npx locally-cli pull --drafts   # also drafts and reviewed texts, for local previews
npx locally-cli push            # upload the base-language file with mode add_missing
npx locally-cli push --locale pt-BR --mode overwrite
npx locally-cli scan            # keys the code uses that the project lacks, and the reverse
npx locally-cli scan --src src --src lib --json
```

`pull` needs the `translations:read` scope; `push` needs `translations:write`. `push` waits for the import and
exits with `1` if it failed or rejected rows, listing each rejected key, so a CI job fails visibly.

With `metadata` set, `push` then sends descriptions and tags from that file, for example
`src/locales/metadata.json`:

```json
{
    "checkout:button.pay": {
        "description": "Primary button on the payment step.",
        "tags": ["mobile"]
    },
    "button.back": { "description": "Goes back one step." }
}
```

A key without `namespace:` belongs to `namespace` from the config, or `common`. Only the fields an entry names
are sent, so leaving out `tags` keeps the key's tags, and `max_length` and texts are never changed; `null`
clears a field. Keys whose metadata already matches are skipped. Each change is version-checked
(`PATCH …/keys/{key}` with the key's current `version`). `push` exits with `1` and names the key when one is not
in the project or someone changed it during the push. Without `metadata`, `push` works as before.

`scan` needs `translations:read`. It reads the source files under `scan.src` (default: the current folder;
`node_modules`, `vendor`, `dist`, `build` and similar are skipped) and finds keys passed as a literal to `t`,
`$t`, `i18n.t`, `__`, `trans`, `trans_choice`, `@lang`, `tr` or `translate`, and Flutter's `'key'.tr()`. A key
without `namespace:` belongs to `namespace` from the config, or `common`. It prints the keys used in the code
but missing in Locally, with file and line, and the project keys it found nowhere in the code. It exits with `1`
when keys are missing (with `--fail-on-unused`, also when some are unused), so it can guard a pull request.
Keys built at runtime, such as ``t(`errors.${code}`)``, cannot be seen: treat the unused list as candidates.

### Translation branches

```bash
npx locally-cli push --branch feature/login        # import into the branch, apart from main
npx locally-cli scan --branch feature/login        # compare the code with the branch's keys
npx locally-cli branches                           # branches that hold keys, with key counts
npx locally-cli merge --branch feature/login --dry-run
npx locally-cli merge --branch feature/login --prefer main
npx locally-cli delete-branch --branch feature/login --yes
```

`--branch` makes `push` (the import and the metadata update) and `scan` work on that branch's keys only;
`--branch main` is the same as leaving it out. `pull` always reads main: branch keys reach the export once merged.
`merge` (scope `translations:write`) prints the preview: new, updated, unchanged and conflicting keys, and each
conflict's branch and main text. It exits with `1` without merging when there are conflicts, unless `--prefer
branch` or `--prefer main` decides them all; `--dry-run` only prints. A text someone changes on main during the
merge makes it fail or leaves that key on the branch (exit `1`); run `merge` again. `delete-branch` (scope
`keys:delete`) needs `--yes` and never touches main. See the
[API: branches](../../docs/api/README.md#branches).

## Develop

```bash
npm --prefix packages/cli test
```

`composer ci:check` runs these tests too. Publishing to npm is done by hand: check the package name is free,
bump `version`, then run `npm publish` from this folder.
