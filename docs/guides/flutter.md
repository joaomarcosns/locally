# Flutter

Flutter's own localization tool, `gen_l10n`, reads ARB files whose texts are ICU messages, the same format
Locally stores. A small Dart script downloads each language and writes it as an ARB file; `flutter gen-l10n`
then generates typed getters such as `AppLocalizations.of(context)!.shopCartEmpty`.

| Locally                          | Flutter                       |
| -------------------------------- | ----------------------------- |
| Language `pt-BR`                 | `lib/l10n/app_pt_BR.arb`      |
| Key `shop:cart.empty`            | Getter `shopCartEmpty`        |
| `{count, plural, one {...} ...}` | Method `shopCartItems(count)` |

> [!WARNING]
> Pull at build time on your machine or in CI. Do not put the token in the app: anyone can unpack it.

## Set up gen_l10n

In `pubspec.yaml`:

```yaml
dependencies:
    flutter_localizations:
        sdk: flutter
    intl: any

flutter:
    generate: true
```

And `l10n.yaml` at the project root:

```yaml
arb-dir: lib/l10n
template-arb-file: app_en.arb
output-localization-file: app_localizations.dart
```

Use the project's base language as the template file.

## Pull translations

The export can write ARB itself (`format=arb`): getter-style names, `@@locale`, and the Locally key in each entry's
metadata, so the same file can be pushed back. The script below does the same conversion from `json-flat` and also
keeps the `@` metadata you add by hand, such as placeholder types; use it if you edit those.

Create `tool/pull_translations.dart`. It uses only the Dart SDK:

```dart
import 'dart:convert';
import 'dart:io';

Future<void> main(List<String> args) async {
  final env = Platform.environment;
  final base = '${env['LOCALLY_URL']}/api/v1/projects/${env['LOCALLY_PROJECT']}';
  final states = args.contains('--drafts') ? '&states=draft,reviewed,approved,outdated' : '';
  final client = HttpClient();

  Future<String> get(String path) async {
    final request = await client.getUrl(Uri.parse('$base$path'));
    request.headers.set('Authorization', 'Bearer ${env['LOCALLY_TOKEN']}');
    request.headers.set('Accept', 'application/json');
    final response = await request.close();
    final body = await response.transform(utf8.decoder).join();
    if (response.statusCode != 200) {
      throw HttpException('Locally answered ${response.statusCode}: $body');
    }
    return body;
  }

  final project = jsonDecode(await get(''))['data'];
  await Directory('lib/l10n').create(recursive: true);

  for (final locale in project['locales'] as List) {
    final texts = jsonDecode(await get('/locales/$locale/translations?format=json-flat$states')) as Map<String, dynamic>;
    final arbLocale = (locale as String).replaceAll('-', '_');
    final arb = <String, dynamic>{'@@locale': arbLocale};
    texts.forEach((label, value) => arb[dartName(label)] = value);

    // Keep the @metadata blocks you added by hand, such as placeholder types.
    final file = File('lib/l10n/app_$arbLocale.arb');
    if (await file.exists()) {
      final previous = jsonDecode(await file.readAsString()) as Map<String, dynamic>;
      previous.forEach((name, value) {
        if (name.startsWith('@') && name != '@@locale') arb[name] = value;
      });
    }

    await file.writeAsString(const JsonEncoder.withIndent('  ').convert(arb));
    print('$locale: ${texts.length} texts');
  }

  client.close();
}

/// shop:cart.empty -> shopCartEmpty
String dartName(String label) {
  final parts = label.split(RegExp(r'[:._-]')).where((part) => part.isNotEmpty).toList();
  return parts.first + parts.skip(1).map((part) => part[0].toUpperCase() + part.substring(1)).join();
}
```

Run it, then generate the Dart code:

```bash
LOCALLY_URL=https://<your-locally-host> LOCALLY_PROJECT=checkout-app LOCALLY_TOKEN=<your-token> dart run tool/pull_translations.dart --drafts
```

```bash
flutter gen-l10n
```

Getter names must be valid Dart identifiers, so start keys with a letter (`cart.empty`, not `404.title`), and
avoid two keys that differ only by separators (`cart.empty` and `cart_empty` both become `cartEmpty`).

## Use the texts

```dart
import 'package:flutter_localizations/flutter_localizations.dart';
import 'l10n/app_localizations.dart';

MaterialApp(
  localizationsDelegates: AppLocalizations.localizationsDelegates,
  supportedLocales: AppLocalizations.supportedLocales,
  home: const CartPage(),
);
```

```dart
final l10n = AppLocalizations.of(context)!;

Text(l10n.shopCartEmpty);
Text(l10n.shopCartItems(cart.length)); // {count, plural, one {# item} other {# items}}
```

Texts with variables become methods with one parameter per variable. If `flutter gen-l10n` asks for a
placeholder's type, add it to the template file under `@<name>`, for example
`"@shopCartItems": {"placeholders": {"count": {"type": "int"}}}`. The pull script keeps these blocks.

## Load texts at runtime

To update texts without a store release, turn on the delivery link in project settings and use the Dart package
in [`packages/flutter`](../../packages/flutter/README.md). It caches the last copy with its `ETag` and falls back to
the texts you ship when offline.

## Simpler alternative: easy_localization

If your texts have no plurals, [easy_localization](https://pub.dev/packages/easy_localization) reads Locally's
nested JSON as it is. Download each language to `assets/translations/<locale>.json` with
`format=json` (for example with the [curl loop in CI/CD](ci.md)) and use `'shop.cart.empty'.tr()`. Named
variables work with `tr(namedArgs: {'name': value})`; easy_localization's plural format is not ICU, so use the
gen_l10n setup above for plurals.
