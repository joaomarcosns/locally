# Getting started

Locally keeps your app's strings and serves them to your code through one REST API. This page gets you from
an empty project to translation files in your app. The [guides](#guides) then show the same flow for each stack.

## How it fits together

1. **Translate in Locally.** People add keys, translate them per language, and review them in the web app.
2. **Pull into your app.** A script in your repository downloads each language as a file in the format your
   stack reads (JSON, Android XML, Apple `.strings`, XLIFF), usually before a build or when you want to see the
   latest texts locally.
3. **Push new keys (optional).** When developers add strings in code, CI uploads the base-language file and
   Locally creates the keys that are missing, without touching existing texts.

## 1. Create a token

In the web app, open the project, then **Settings → API access → API tokens**. Give the token a name and only
the scopes it needs:

| Scope                | Use it for                                          |
| -------------------- | --------------------------------------------------- |
| `translations:read`  | Pulling translations. Enough for local development. |
| `translations:write` | Pushing new keys and imports, usually only in CI.   |
| `audit:read`         | Reading who changed what, for reports and agents.   |
| `screenshots:write`  | Development screenshots from `locally-js` only.     |

The token is shown once and starts with `lcl_`. Keep it out of your repository: put it in an environment
variable on your machine and in your CI secrets.

```bash
export LOCALLY_TOKEN="<your-token>"
```

> [!WARNING]
> Never ship a token inside a browser bundle or a mobile app. Anyone could extract it. Pull translations at
> build time, or fetch them through your own backend.

## 2. Check the connection

```bash
curl "https://<your-locally-host>/api/v1/projects/checkout-app" \
  -H "Authorization: Bearer $LOCALLY_TOKEN" \
  -H "Accept: application/json"
```

You get the project with its languages:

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

A `401` means the token is wrong or revoked; a `404` means the slug is wrong or the token belongs to another
project. See [errors](errors.md) for every case.

## 3. Download a language

```bash
curl "https://<your-locally-host>/api/v1/projects/checkout-app/locales/pt-BR/translations?format=json" \
  -H "Authorization: Bearer $LOCALLY_TOKEN" \
  -o pt-BR.json
```

With `format=json`, the top level is the namespace and dots in keys become nesting:

```json
{
    "shop": {
        "cart": {
            "empty": "Seu carrinho está vazio"
        }
    }
}
```

### Query parameters

| Parameter   | Default                                                                    | Meaning                                                                       |
| ----------- | -------------------------------------------------------------------------- | ----------------------------------------------------------------------------- |
| `format`    | `json`                                                                     | `json`, `json-flat`, `android-xml`, `apple-strings`, `xliff`, `arb`, or `po`. |
| `states`    | `approved,outdated`, plus `draft` when the project does not require review | Which review states to include.                                               |
| `namespace` | all                                                                        | Only one namespace. The file keeps the namespace as its top level.            |
| `fallback`  | `true`                                                                     | Fill untranslated keys from the fallback languages, then the base text.       |

> [!TIP]
> While you are translating, add `states=draft,reviewed,approved,outdated` to see texts that nobody has approved yet.
> Leave the default in production builds so only reviewed texts ship.

### Formats

| `format`        | Shape                                                                              | Read by                                                               |
| --------------- | ---------------------------------------------------------------------------------- | --------------------------------------------------------------------- |
| `json`          | `{"shop": {"cart": {"empty": "..."}}}`                                             | i18next, react-intl, vue-i18n, easy_localization, Laravel (converted) |
| `json-flat`     | `{"shop:cart.empty": "..."}`                                                       | Your own code, simple key-value lookups                               |
| `android-xml`   | `<string name="shop.cart.empty">...</string>`                                      | Android `res/values-*/strings.xml`                                    |
| `apple-strings` | `"shop:cart.empty" = "...";`                                                       | iOS and macOS `Localizable.strings`                                   |
| `xliff`         | XLIFF 1.2 with source and target                                                   | Translation tools, Xcode import                                       |
| `arb`           | `{"shopCartEmpty": "...", "@shopCartEmpty": {"x-locally-key": "shop:cart.empty"}}` | Flutter `gen_l10n`                                                    |
| `po`            | `msgctxt "shop:cart.empty"`, `msgid` base text, `msgstr` text                      | gettext tools: Poedit, Weblate, Django, WordPress                     |

Texts that use plurals or variables arrive in ICU MessageFormat, for example
`{count, plural, one {# item} other {# items}}`. Use an ICU-aware formatter to display them; the guides show
one per stack.

## 4. Avoid downloading what did not change

Every export carries an `ETag`. Send it back as `If-None-Match`; when nothing changed, Locally answers
`304 Not Modified` with no body, and you keep your file. Scripts that run often (watch mode, CI) should do this.
Each token can make 600 requests a minute by default.

## Guides

| Stack                        | Guide                       |
| ---------------------------- | --------------------------- |
| Laravel and PHP              | [Laravel](laravel.md)       |
| React, Next.js, Vue, Node.js | [JavaScript](javascript.md) |
| Flutter and Dart             | [Flutter](flutter.md)       |
| Android (Kotlin, Java)       | [Android](android.md)       |
| iOS and macOS (Swift)        | [iOS](ios.md)               |
| GitHub Actions and other CI  | [CI/CD](ci.md)              |

Every endpoint, field, and error is in the [API reference](../api/README.md).
