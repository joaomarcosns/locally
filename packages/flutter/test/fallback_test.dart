import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:locally/locally.dart';
import 'package:test/test.dart';

// The same fixture drives DeliveryTest.php and the JS SDK test. `dart test` runs from the package directory.
final fixture = jsonDecode(File('../fixtures/fallback.json').readAsStringSync()) as Map<String, dynamic>;
final delivery = (fixture['delivery'] as Map).cast<String, Map<String, dynamic>>();
final offline = fixture['offline'] as Map<String, dynamic>;
final fallbackLocales = ((fixture['project'] as Map)['fallback_locales'] as Map).cast<String, String>();

void main() {
  test('t serves what the delivery link resolved through the fallback languages', () async {
    final client = LocallyClient(
      url: 'https://l.test',
      deliveryKey: 'dlv_1',
      fallbackLocales: fallbackLocales,
      httpClient: MockClient((request) async =>
          http.Response(jsonEncode(delivery[Uri.decodeComponent(request.url.pathSegments.last)]), 200)),
    );

    for (final entry in delivery.entries) {
      await client.load(entry.key);

      for (final text in (entry.value['app'] as Map<String, dynamic>).entries) {
        expect(client.t(entry.key, 'app:${text.key}'), text.value, reason: '${entry.key} ${text.key}');
      }
    }

    expect(client.t('pt-AO', 'app:missing'), 'app:missing');
  });

  test('offline, t walks the fallback languages over the shipped texts', () async {
    final client = LocallyClient(
      url: 'https://l.test',
      deliveryKey: 'dlv_1',
      fallback: (offline['bundled'] as Map).cast<String, Map<String, dynamic>>(),
      fallbackLocales: fallbackLocales,
      httpClient: MockClient((_) async => throw http.ClientException('offline')),
    );

    for (final item in (offline['cases'] as List).cast<Map<String, dynamic>>()) {
      expect(client.t(item['locale'] as String, item['key'] as String), item['expected'], reason: '${item['locale']} ${item['key']}');
    }
  });

  test('a fallback loop does not hang', () {
    final client = LocallyClient(url: 'https://l.test', deliveryKey: 'dlv_1', fallbackLocales: {'a': 'b', 'b': 'a'});

    expect(client.t('a', 'app:x'), 'app:x');
  });
}
