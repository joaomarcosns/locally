# iOS and macOS

Locally exports `Localizable.strings` files (`format=apple-strings`), one per `.lproj` folder. Keys keep their
Locally label, so `shop:cart.empty` is `String(localized: "shop:cart.empty")`.

| Locally               | Xcode project                               |
| --------------------- | ------------------------------------------- |
| Language `pt-BR`      | `Resources/pt-BR.lproj/Localizable.strings` |
| Key `shop:cart.empty` | `String(localized: "shop:cart.empty")`      |

> [!WARNING]
> Pull at build time. Do not put the token in the app: anyone can unpack it.

## Pull translations

Save as `scripts/pull-translations.sh` and make it executable (`chmod +x`):

```bash
#!/usr/bin/env bash
set -euo pipefail

BASE="${LOCALLY_URL%/}/api/v1/projects/${LOCALLY_PROJECT}"
LOCALES="en pt-BR es"
OUT="MyApp/Resources"
STATES="${STATES:-approved,outdated}"

for locale in $LOCALES; do
  mkdir -p "$OUT/$locale.lproj"
  curl -fsS -H "Authorization: Bearer $LOCALLY_TOKEN" \
    "$BASE/locales/$locale/translations?format=apple-strings&states=$STATES" \
    -o "$OUT/$locale.lproj/Localizable.strings"
  echo "$locale -> $OUT/$locale.lproj/Localizable.strings"
done
```

```bash
STATES=draft,reviewed,approved,outdated ./scripts/pull-translations.sh
```

The first time, add the `.lproj` folders to the Xcode project and add each language under **Project → Info →
Localizations**. Later pulls only replace the files.

## Use the texts

```swift
Text(String(localized: "shop:cart.empty"))
```

In SwiftUI, `Text("shop:cart.empty")` also looks the key up, because a string literal in `Text` is a
`LocalizedStringKey`.

### Variables and plurals

Texts arrive in ICU MessageFormat (`Hello, {name}`), which Foundation does not format. Replace simple variables
with a small helper:

```swift
func L(_ key: String, _ values: [String: CustomStringConvertible] = [:]) -> String {
    values.reduce(String(localized: String.LocalizationValue(key))) { text, value in
        text.replacingOccurrences(of: "{\(value.key)}", with: value.value.description)
    }
}

Text(L("shop:greeting", ["name": user.firstName]))
```

For plurals, either keep one key per form in Locally (`cart.items.one`, `cart.items.other`) and choose in code,
or format the ICU text with an ICU MessageFormat library for Swift.

## Push new keys

Locally reads `.strings` files too. To create keys from the base file in CI:

```bash
curl -X POST "$LOCALLY_URL/api/v1/projects/$LOCALLY_PROJECT/imports" \
  -H "Authorization: Bearer $LOCALLY_TOKEN" -H "Accept: application/json" \
  -F file=@MyApp/Resources/en.lproj/Localizable.strings -F locale=en -F format=apple-strings -F mode=add_missing
```

Keys without a namespace (no `:`) go into the `common` namespace. See [CI/CD](ci.md) for a full workflow.
