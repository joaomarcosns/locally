# Android

Locally exports Android string resources directly (`format=android-xml`), so each language drops into its
`res/values-*` folder. The namespace and key become the resource name, and Android turns the dots into
underscores in `R`: `shop:cart.empty` is `R.string.shop_cart_empty`.

| Locally               | Android                          |
| --------------------- | -------------------------------- |
| Base language (`en`)  | `res/values/strings.xml`         |
| Language `pt-BR`      | `res/values-b+pt+BR/strings.xml` |
| Key `shop:cart.empty` | `R.string.shop_cart_empty`       |

Resource names allow letters, numbers, `_`, and `.`. Keys with `-` break the build, so name keys for Android
projects with dots and underscores only.

> [!WARNING]
> Pull at build time. Do not put the token in the app: anyone can unpack an APK.

## Pull translations

Save as `scripts/pull-translations.sh` in the project root and make it executable (`chmod +x`):

```bash
#!/usr/bin/env bash
set -euo pipefail

BASE="${LOCALLY_URL%/}/api/v1/projects/${LOCALLY_PROJECT}"
BASE_LOCALE="en"
LOCALES="en pt-BR es"
RES="app/src/main/res"
STATES="${STATES:-approved,outdated}"

for locale in $LOCALES; do
  if [ "$locale" = "$BASE_LOCALE" ]; then dir="$RES/values"; else dir="$RES/values-b+${locale//-/+}"; fi
  mkdir -p "$dir"
  curl -fsS -H "Authorization: Bearer $LOCALLY_TOKEN" \
    "$BASE/locales/$locale/translations?format=android-xml&states=$STATES" \
    -o "$dir/strings.xml"
  echo "$locale -> $dir/strings.xml"
done
```

```bash
STATES=draft,reviewed,approved,outdated ./scripts/pull-translations.sh
```

Use the default states in release builds so only reviewed texts ship. If your app keeps other strings in
`strings.xml`, move them to another file such as `res/values/app.xml`: the script replaces `strings.xml`.

## Use the texts

```kotlin
binding.empty.text = getString(R.string.shop_cart_empty)
```

```xml
<TextView android:text="@string/shop_cart_empty" />
```

### Variables and plurals

Texts arrive in ICU MessageFormat, which Android formats with `android.icu.text.MessageFormat` (API 24+):

```kotlin
import android.icu.text.MessageFormat

fun Context.icu(@StringRes id: Int, vararg values: Pair<String, Any>): String =
    MessageFormat(getString(id), resources.configuration.locales[0]).format(mapOf(*values))

// shop:cart.items = {count, plural, one {# item} other {# items}}
binding.count.text = icu(R.string.shop_cart_items, "count" to cart.size)
```

In Jetpack Compose, call the same helper with `LocalContext.current`.

## Push new keys

To create keys from the base file in CI, upload it as an import. Locally reads `strings.xml`, turning
`shop.cart.empty` back into the `shop` namespace:

```bash
curl -X POST "$LOCALLY_URL/api/v1/projects/$LOCALLY_PROJECT/imports" \
  -H "Authorization: Bearer $LOCALLY_TOKEN" -H "Accept: application/json" \
  -F file=@app/src/main/res/values/strings.xml -F locale=en -F format=android-xml -F mode=add_missing
```

See [CI/CD](ci.md) for a workflow that runs this on every merge.
