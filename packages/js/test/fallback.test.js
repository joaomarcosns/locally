import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createLocally } from '../src/index.js';

// The same fixture drives DeliveryTest.php and the Flutter SDK test.
const fixture = JSON.parse(
    readFileSync(
        new URL('../../fixtures/fallback.json', import.meta.url),
        'utf8',
    ),
);
const { fallback_locales: fallbackLocales } = fixture.project;

void test('t serves what the delivery link resolved through the fallback languages', async () => {
    const client = createLocally({
        url: 'https://l.test',
        deliveryKey: 'dlv_1',
        fallbackLocales,
        storage: null,
        fetch: async (url) =>
            new Response(
                JSON.stringify(
                    fixture.delivery[decodeURIComponent(url.split('/').pop())],
                ),
                { status: 200 },
            ),
    });

    for (const [locale, body] of Object.entries(fixture.delivery)) {
        await client.load(locale);

        for (const [key, value] of Object.entries(body.app)) {
            assert.equal(
                client.t(locale, `app:${key}`),
                value,
                `${locale} ${key}`,
            );
        }
    }

    assert.equal(client.t('pt-AO', 'app:missing'), 'app:missing');
});

void test('offline, t walks the fallback languages over the shipped texts', async () => {
    const client = createLocally({
        url: 'https://l.test',
        deliveryKey: 'dlv_1',
        fallback: fixture.offline.bundled,
        fallbackLocales,
        storage: null,
        fetch: async () => {
            throw new TypeError('offline');
        },
    });

    for (const { locale, key, expected } of fixture.offline.cases) {
        assert.equal(client.t(locale, key), expected, `${locale} ${key}`);
    }
});

void test('a fallback loop does not hang', () => {
    const client = createLocally({
        url: 'https://l.test',
        deliveryKey: 'dlv_1',
        fallbackLocales: { a: 'b', b: 'a' },
        storage: null,
    });

    assert.equal(client.t('a', 'app:x'), 'app:x');
});
