import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createLocally, interpolate, lookup } from '../src/index.js';

function memoryStorage() {
    const items = new Map();

    return {
        getItem: (key) => items.get(key) ?? null,
        setItem: (key, value) => items.set(key, value),
    };
}

const body = { checkout: { button: { pay: 'Pagar {amount}' } } };

void test('lookup and interpolate read the nested delivery JSON', () => {
    assert.equal(lookup(body, 'checkout:button.pay'), 'Pagar {amount}');
    assert.equal(lookup(body, 'checkout.button.pay'), 'Pagar {amount}');
    assert.equal(lookup(body, 'checkout:button'), undefined);
    assert.equal(
        interpolate('Pagar {amount} {missing}', { amount: 'R$ 5' }),
        'Pagar R$ 5 {missing}',
    );
});

void test('load fetches once, then revalidates with the stored ETag', async () => {
    const calls = [];
    const storage = memoryStorage();
    const fetch = async (url, init) => {
        calls.push({ url, init });

        return init.headers['If-None-Match'] === '"abc"'
            ? new Response(null, { status: 304 })
            : new Response(JSON.stringify(body), {
                  status: 200,
                  headers: { ETag: '"abc"' },
              });
    };
    const options = {
        url: 'https://l.test/',
        deliveryKey: 'dlv_1',
        release: 'v2.3',
        storage,
        fetch,
    };
    const first = createLocally(options);

    await first.load('pt-BR');
    assert.equal(
        calls[0].url,
        'https://l.test/api/v1/delivery/dlv_1/pt-BR?release=v2.3',
    );
    assert.equal(
        first.t('pt-BR', 'checkout:button.pay', { amount: 5 }),
        'Pagar 5',
    );

    // A new session (another page load) starts from the stored copy and gets a 304.
    const second = createLocally(options);
    const seen = [];
    second.subscribe((locale) => seen.push(locale));
    await second.load('pt-BR');
    assert.deepEqual(calls[1].init.headers, { 'If-None-Match': '"abc"' });
    assert.equal(
        second.t('pt-BR', 'checkout:button.pay', { amount: 5 }),
        'Pagar 5',
    );
    assert.deepEqual(seen, ['pt-BR', 'pt-BR']);
});

void test('offline and missing keys fall back without throwing', async () => {
    const client = createLocally({
        url: 'https://l.test',
        deliveryKey: 'dlv_1',
        storage: null,
        fallback: { en: { checkout: { button: { pay: 'Pay' } } } },
        fetch: async () => {
            throw new TypeError('offline');
        },
    });

    assert.deepEqual(await client.load('en'), {
        checkout: { button: { pay: 'Pay' } },
    });
    assert.equal(client.t('en', 'checkout:button.pay'), 'Pay');
    assert.equal(client.t('en', 'checkout:unknown'), 'checkout:unknown');
    assert.throws(
        () => createLocally({ url: 'https://l.test' }),
        /deliveryKey/,
    );
});

void test('a custom format receives the message, values and locale', async () => {
    const client = createLocally({
        url: 'https://l.test',
        deliveryKey: 'dlv_1',
        storage: null,
        format: (message, values, locale) =>
            `${locale}|${message}|${String(values.count)}`,
        fetch: async () =>
            new Response(
                JSON.stringify({
                    cart: { items: '{count, plural, other {# itens}}' },
                }),
            ),
    });

    await client.load('pt-BR');
    assert.equal(
        client.t('pt-BR', 'cart:items', { count: 2 }),
        'pt-BR|{count, plural, other {# itens}}|2',
    );
});
