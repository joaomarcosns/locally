/// Runtime client for a Locally delivery link:
/// `GET {url}/api/v1/delivery/{deliveryKey}/{locale}[?release=name]`.
///
/// No token: the delivery key is public by design and only reads approved texts.
library;

import 'dart:convert';

import 'package:http/http.dart' as http;

/// Where the last copy of a language and its ETag are kept between app starts, for example
/// `SharedPreferences`: `read: prefs.getString, write: prefs.setString`.
class LocallyCache {
  const LocallyCache({required this.read, required this.write});

  final String? Function(String key) read;
  final Future<void> Function(String key, String value) write;
}

class LocallyClient {
  LocallyClient({
    required this.url,
    required this.deliveryKey,
    this.release,
    this.fallback = const {},
    this.fallbackLocales = const {},
    this.cache,
    http.Client? httpClient,
  }) : _http = httpClient ?? http.Client();

  final String url;

  /// The project's public delivery key (`dlv_…`). Never an API token.
  final String deliveryKey;

  /// A frozen version name, such as `v2.3`. Null for the live texts.
  final String? release;

  /// Texts shipped with the app, by locale, used until the network answers and when it fails.
  final Map<String, Map<String, dynamic>> fallback;

  /// The project's fallback languages, such as `{'pt-PT': 'pt-BR'}`. The delivery link already fills missing texts
  /// from them; this covers offline starts, when a language has no loaded or shipped copy of a key.
  final Map<String, String> fallbackLocales;
  final LocallyCache? cache;
  final http.Client _http;
  final Map<String, Map<String, dynamic>> _messages = {};

  Uri endpoint(String locale) {
    final base = url.endsWith('/') ? url.substring(0, url.length - 1) : url;
    final path = '$base/api/v1/delivery/${Uri.encodeComponent(deliveryKey)}/${Uri.encodeComponent(locale)}';

    return Uri.parse(release == null ? path : '$path?release=${Uri.encodeQueryComponent(release!)}');
  }

  /// Fetch one language. Revalidates the cached copy with its ETag and keeps the cached copy, then the fallback,
  /// when the network fails. Never throws for network errors.
  Future<Map<String, dynamic>> load(String locale) async {
    final cacheKey = 'locally:${endpoint(locale)}';
    Map<String, dynamic>? cached;

    try {
      final stored = cache?.read(cacheKey);
      cached = stored == null ? null : jsonDecode(stored) as Map<String, dynamic>;
    } on FormatException {
      cached = null;
    }

    _messages[locale] ??= (cached?['messages'] as Map<String, dynamic>?) ?? fallback[locale] ?? {};

    try {
      final etag = cached?['etag'] as String?;
      final response = await _http.get(endpoint(locale), headers: {if (etag != null) 'If-None-Match': etag});

      if (response.statusCode == 304 && cached != null) {
        _messages[locale] = cached['messages'] as Map<String, dynamic>;
      } else if (response.statusCode == 200) {
        final body = jsonDecode(utf8.decode(response.bodyBytes)) as Map<String, dynamic>;
        _messages[locale] = body;
        await cache?.write(cacheKey, jsonEncode({'etag': response.headers['etag'], 'messages': body}));
      }
    } on Exception {
      // Offline: keep what we have.
    }

    return _messages[locale]!;
  }

  /// The text for `checkout:button.pay` (or `checkout.button.pay`) with `{name}` placeholders filled. When `locale`
  /// has none loaded or shipped, its [fallbackLocales] are tried in order; the key itself when none has it. Plurals need an ICU formatter such as `package:intl`'s `Intl.plural`.
  String t(String locale, String key, [Map<String, Object?> values = const {}]) {
    String? message;

    for (final candidate in _chain(locale)) {
      message = lookup(_messages[candidate] ?? const {}, key) ?? lookup(fallback[candidate] ?? const {}, key);

      if (message != null) {
        break;
      }
    }

    return message == null ? key : interpolate(message, values);
  }

  /// `locale`, then its fallback languages, nearest first; stops at a loop.
  List<String> _chain(String locale) {
    final locales = [locale];

    for (var next = fallbackLocales[locale]; next != null && !locales.contains(next); next = fallbackLocales[next]) {
      locales.add(next);
    }

    return locales;
  }
}

String? lookup(Map<String, dynamic> messages, String key) {
  dynamic node = messages;

  for (final part in key.replaceFirst(':', '.').split('.')) {
    if (node is! Map || !node.containsKey(part)) {
      return null;
    }

    node = node[part];
  }

  return node is String ? node : null;
}

String interpolate(String message, Map<String, Object?> values) => message.replaceAllMapped(
      RegExp(r'\{\s*([A-Za-z_]\w*)\s*\}'),
      (match) => values.containsKey(match[1]) ? '${values[match[1]]}' : match[0]!,
    );
