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

| Field       | Meaning                                                                                    |
| ----------- | ------------------------------------------------------------------------------------------ |
| `url`       | Your Locally address. `LOCALLY_URL` overrides it.                                          |
| `project`   | The project slug.                                                                          |
| `path`      | Where each language file lives; `{locale}` becomes the language tag.                       |
| `format`    | `json` (default), `json-flat`, `android-xml`, `apple-strings`, or `xliff`.                 |
| `namespace` | Optional. Pull and push only this namespace, for apps whose files hold one namespace each. |

Create an API token in project settings → API tokens and put it in `LOCALLY_TOKEN`. Use a CI secret; never
commit it or put it in app code.

## Commands

```bash
npx locally-cli pull            # every project language, approved texts (drafts too when review is off)
npx locally-cli pull --drafts   # also drafts and reviewed texts, for local previews
npx locally-cli push            # upload the base-language file with mode add_missing
npx locally-cli push --locale pt-BR --mode overwrite
```

`pull` needs the `translations:read` scope; `push` needs `translations:write`. `push` waits for the import and
exits with `1` if it failed or rejected rows, listing each rejected key, so a CI job fails visibly.

## Develop

```bash
npm --prefix packages/cli test
```

`composer ci:check` runs these tests too. Publishing to npm is done by hand: check the package name is free,
bump `version`, then run `npm publish` from this folder.
