# locally (Dart and Flutter)

Load [Locally](../../README.md) translations at runtime from a project's delivery link, so approved texts reach
users without a store release. Same behaviour as [`locally-js`](../js/README.md):

- revalidates the cached copy with its `ETag`;
- keeps the cached copy, then the texts shipped with the app, when offline;
- `release: 'v2.3'` pins a frozen version.

The delivery key (`dlv_…`) is public by design and only reads approved texts. Never put an API token in the app.

## Use

```dart
import 'package:locally/locally.dart';
import 'package:shared_preferences/shared_preferences.dart';

final prefs = await SharedPreferences.getInstance();
final locally = LocallyClient(
  url: 'https://locally.example.com',
  deliveryKey: 'dlv_…',
  release: 'v2.3', // optional
  fallback: {'en': {'checkout': {'button': {'pay': 'Pay {amount}'}}}},
  fallbackLocales: {'pt-PT': 'pt-BR'}, // optional: the project's fallback languages, for offline starts
  cache: LocallyCache(read: prefs.getString, write: (key, value) => prefs.setString(key, value)),
);

await locally.load('pt-BR');
Text(locally.t('pt-BR', 'checkout:button.pay', {'amount': r'R$ 5'}));
```

`t` fills `{name}` placeholders. For plurals, keep using `gen_l10n` with pulled ARB files
([Flutter guide](../../docs/guides/flutter.md)) or format the message with `package:intl`.

## Develop

```bash
cd packages/flutter && dart pub get && dart test
```

> [!NOTE]
> This package is not run in Locally's CI yet: it needs the Dart SDK.
