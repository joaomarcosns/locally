import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createElement } from 'react';
import { renderToString } from 'react-dom/server';
import { createLocally } from '../src/index.js';
import { useLocally } from '../src/react.js';

function Pay({ client, locale }) {
    const { t, ready } = useLocally(client, locale);

    return createElement(
        'span',
        null,
        ready ? t('checkout:button.pay', { amount: 5 }) : 'loading',
    );
}

void test('useLocally renders the loaded texts, and waits for a language not loaded yet', async () => {
    const client = createLocally({
        url: 'https://l.test',
        deliveryKey: 'dlv_1',
        storage: null,
        fetch: async () =>
            new Response(
                JSON.stringify({
                    checkout: { button: { pay: 'Pagar {amount}' } },
                }),
            ),
    });
    await client.load('pt-BR');

    assert.equal(
        renderToString(createElement(Pay, { client, locale: 'pt-BR' })),
        '<span>Pagar 5</span>',
    );
    assert.equal(
        renderToString(createElement(Pay, { client, locale: 'fr' })),
        '<span>loading</span>',
    );
});
