import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:locally/locally.dart';
import 'package:test/test.dart';

void main() {
  test('loads, caches with the ETag, and revalidates', () async {
    final store = <String, String>{};
    final cache = LocallyCache(read: (key) => store[key], write: (key, value) async => store[key] = value);
    final requests = <http.Request>[];
    final mock = MockClient((request) async {
      requests.add(request);

      return request.headers['If-None-Match'] == '"abc"'
          ? http.Response('', 304)
          : http.Response(jsonEncode({'checkout': {'button': {'pay': 'Pagar {amount}'}}}), 200,
              headers: {'etag': '"abc"'});
    });

    final first = LocallyClient(url: 'https://l.test/', deliveryKey: 'dlv_1', release: 'v2.3', cache: cache, httpClient: mock);
    await first.load('pt-BR');
    expect(requests.first.url.toString(), 'https://l.test/api/v1/delivery/dlv_1/pt-BR?release=v2.3');
    expect(first.t('pt-BR', 'checkout:button.pay', {'amount': 5}), 'Pagar 5');

    final second = LocallyClient(url: 'https://l.test', deliveryKey: 'dlv_1', release: 'v2.3', cache: cache, httpClient: mock);
    await second.load('pt-BR');
    expect(requests.last.headers['If-None-Match'], '"abc"');
    expect(second.t('pt-BR', 'checkout.button.pay', {'amount': 5}), 'Pagar 5');
  });

  test('offline falls back to the shipped texts', () async {
    final client = LocallyClient(
      url: 'https://l.test',
      deliveryKey: 'dlv_1',
      fallback: {'en': {'checkout': {'button': {'pay': 'Pay'}}}},
      httpClient: MockClient((_) async => throw http.ClientException('offline')),
    );

    await client.load('en');
    expect(client.t('en', 'checkout:button.pay'), 'Pay');
    expect(client.t('en', 'checkout:unknown'), 'checkout:unknown');
  });
}
