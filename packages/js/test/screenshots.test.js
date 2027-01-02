import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { afterEach, test } from 'node:test';
import {
    createScreenshotCollector,
    MAX_BYTES,
    visibleKeys,
} from '../src/screenshots.js';

const shown = {
    width: 80,
    height: 20,
    top: 10,
    left: 10,
    bottom: 30,
    right: 90,
};
const hidden = { width: 0, height: 0, top: 0, left: 0, bottom: 0, right: 0 };

function element(attributes = {}, children = [], rect = shown) {
    return {
        hasAttribute: (name) => name in attributes,
        getAttribute: (name) => attributes[name] ?? null,
        getBoundingClientRect: () => rect,
        querySelectorAll: () => children,
        querySelector: (selector) =>
            selector === 'input[type="password"]'
                ? (children.find((child) => child.password) ?? null)
                : null,
    };
}

function surface(children, attributes = { 'data-locally-surface': '' }) {
    return element(attributes, children);
}

function spies() {
    const calls = { capture: 0, fetch: [] };

    return {
        calls,
        capture: async () => {
            calls.capture++;

            return new Blob(['png'], { type: 'image/png' });
        },
        fetch: async (url, init) => {
            calls.fetch.push({ url, init });

            return new Response('{}', {
                status: url.includes('broken') ? 404 : 201,
            });
        },
    };
}

function configured(spy, extra = {}) {
    return {
        enabled: true,
        url: 'http://localhost:8000/',
        project: 'checkout',
        token: 'lcl_dev',
        capture: spy.capture,
        fetch: spy.fetch,
        ...extra,
    };
}

const page = () =>
    surface([
        element({ 'data-locally-key': 'checkout:pay' }),
        element({ 'data-locally-key': 'checkout:total' }),
        element({ 'data-locally-key': 'checkout:pay' }),
        element({ 'data-locally-key': 'checkout:hidden' }, [], hidden),
    ]);

const original = process.env.NODE_ENV;
afterEach(() => {
    if (original === undefined) {
        delete process.env.NODE_ENV;
    } else {
        process.env.NODE_ENV = original;
    }
});

for (const [build, env] of [
    ['a production build', 'production'],
    ['a build without NODE_ENV', undefined],
    ['a test build', 'test'],
]) {
    void test(`${build} never captures or sends, even when enabled by mistake`, async () => {
        if (env === undefined) {
            delete process.env.NODE_ENV;
        } else {
            process.env.NODE_ENV = env;
        }
        const spy = spies();
        const collector = createScreenshotCollector(configured(spy));

        assert.equal(collector.active, false);
        assert.deepEqual(await collector.capture(page()), {
            keys: [],
            uploaded: 0,
            failed: [],
        });
        assert.deepEqual(spy.calls, { capture: 0, fetch: [] });
        // The inactive collector holds no reference to the token.
        assert.equal(JSON.stringify(collector).includes('lcl_dev'), false);
    });
}

void test('the default is off in development too', async () => {
    process.env.NODE_ENV = 'development';
    const spy = spies();

    for (const enabled of [undefined, false, 'true', 1]) {
        const collector = createScreenshotCollector(
            configured(spy, { enabled }),
        );
        assert.equal(collector.active, false);
        await collector.capture(page());
    }
    assert.deepEqual(spy.calls, { capture: 0, fetch: [] });
    assert.equal(createScreenshotCollector().active, false);
});

void test('a bundled production copy, with NODE_ENV written in, stays off', async () => {
    process.env.NODE_ENV = 'development';
    const source = await readFile(
        new URL('../src/screenshots.js', import.meta.url),
        'utf8',
    );
    const bundled = await import(
        `data:text/javascript,${encodeURIComponent(source.replaceAll('process.env.NODE_ENV', '"production"'))}`
    );
    const spy = spies();
    const collector = bundled.createScreenshotCollector(configured(spy));

    assert.equal(collector.active, false);
    await collector.capture(page());
    assert.deepEqual(spy.calls, { capture: 0, fetch: [] });
});

void test('in development it captures once and attaches the picture to each visible key', async () => {
    process.env.NODE_ENV = 'development';
    const spy = spies();
    const collector = createScreenshotCollector(
        configured(spy, { branch: 'feature/cart' }),
    );

    assert.equal(collector.active, true);
    assert.deepEqual(await collector.capture(page()), {
        keys: ['checkout:pay', 'checkout:total'],
        uploaded: 2,
        failed: [],
    });
    assert.equal(spy.calls.capture, 1);
    assert.deepEqual(
        spy.calls.fetch.map((call) => call.url),
        [
            'http://localhost:8000/api/v1/projects/checkout/keys/checkout%3Apay/screenshots',
            'http://localhost:8000/api/v1/projects/checkout/keys/checkout%3Atotal/screenshots',
        ],
    );
    const [{ init }] = spy.calls.fetch;
    assert.equal(init.method, 'POST');
    assert.equal(init.headers.Authorization, 'Bearer lcl_dev');
    assert.equal(init.body.get('screenshot').name, 'locally-dev.png');
    assert.equal(init.body.get('branch'), 'feature/cart');
});

void test('it only captures marked surfaces without password fields, and checks the image first', async () => {
    process.env.NODE_ENV = 'development';
    const spy = spies();
    const collector = createScreenshotCollector(configured(spy));

    await assert.rejects(
        collector.capture(surface([], {})),
        /data-locally-surface/,
    );
    await assert.rejects(collector.capture(null), /data-locally-surface/);
    await assert.rejects(
        collector.capture(
            surface([
                element({ 'data-locally-key': 'auth:login' }),
                { password: true },
            ]),
        ),
        /password/,
    );
    assert.deepEqual(await collector.capture(surface([])), {
        keys: [],
        uploaded: 0,
        failed: [],
    });
    assert.equal(spy.calls.capture, 0);

    const svg = createScreenshotCollector(
        configured(spy, {
            capture: async () =>
                new Blob(['<svg/>'], { type: 'image/svg+xml' }),
        }),
    );
    await assert.rejects(svg.capture(page()), /PNG, JPEG or WebP/);
    const huge = createScreenshotCollector(
        configured(spy, {
            capture: async () =>
                new Blob([new Uint8Array(MAX_BYTES + 1)], {
                    type: 'image/png',
                }),
        }),
    );
    await assert.rejects(huge.capture(page()), /limit/);
    assert.deepEqual(spy.calls.fetch, []);
});

void test('failed uploads are reported per key instead of thrown', async () => {
    process.env.NODE_ENV = 'development';
    const spy = spies();
    const offline = createScreenshotCollector(
        configured(spy, {
            fetch: async () => {
                throw new TypeError('offline');
            },
        }),
    );
    assert.deepEqual((await offline.capture(page())).failed, [
        { key: 'checkout:pay', status: 0 },
        { key: 'checkout:total', status: 0 },
    ]);

    const collector = createScreenshotCollector(configured(spy));
    const result = await collector.capture(
        surface([element({ 'data-locally-key': 'checkout:broken' })]),
    );
    assert.deepEqual(result, {
        keys: ['checkout:broken'],
        uploaded: 0,
        failed: [{ key: 'checkout:broken', status: 404 }],
    });
});

void test('visibleKeys skips hidden elements, ids without a namespace and keys past the limit', () => {
    globalThis.innerWidth = 1280;
    globalThis.innerHeight = 800;
    const many = Array.from({ length: 30 }, (_, n) =>
        element({ 'data-locally-key': `list:item.${n}` }),
    );
    assert.equal(visibleKeys(surface(many)).length, 20);
    assert.deepEqual(
        visibleKeys(
            surface([
                element({ 'data-locally-key': 'pay' }),
                element({ 'data-locally-key': 'checkout:off' }, [], {
                    ...shown,
                    top: 5000,
                    bottom: 5020,
                }),
                {
                    ...element({ 'data-locally-key': 'checkout:collapsed' }),
                    checkVisibility: () => false,
                },
                element({ 'data-locally-key': 'checkout:pay' }),
            ]),
        ),
        ['checkout:pay'],
    );
});
