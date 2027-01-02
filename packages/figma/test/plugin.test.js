const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const plugin = require('../code.js');

const TOKEN = 'lcl_' + 'x'.repeat(40);
let ids = 0;

/** Enough of Figma's node API for the plugin: tree, clone, remove, plugin data and font checks. */
class Node {
    constructor(type, props = {}, children = []) {
        this.id = '1:' + ++ids;
        this.type = type;
        this.name = props.name || type;
        this.x = props.x || 0;
        this.y = 0;
        this.width = 100;
        this.font = props.font || 'Inter';
        this.hasMissingFont = Boolean(props.missingFont);
        this._characters = props.text || '';
        this.data = {};
        this.removed = false;
        this.children = children;
        children.forEach((child) => (child.parent = this));
    }

    get characters() {
        return this._characters;
    }

    set characters(value) {
        if (!loaded.has(this.font)) {
            throw new Error('Cannot write to node with unloaded font');
        }

        this._characters = value;
    }

    getRangeAllFontNames() {
        return [{ family: this.font, style: 'Regular' }];
    }

    getPluginData(key) {
        return this.data[key] || '';
    }

    setPluginData(key, value) {
        this.data[key] = value;
    }

    /** Like Figma: the copy goes next to the original. */
    clone() {
        const copy = this.copy();
        copy.parent = this.parent;
        this.parent.children.push(copy);

        return copy;
    }

    copy() {
        const copy = new Node(
            this.type,
            {
                name: this.name,
                x: this.x,
                text: this._characters,
                font: this.font,
                missingFont: this.hasMissingFont,
            },
            this.children.map((child) => child.copy()),
        );
        copy.data = { ...this.data };

        return copy;
    }

    remove() {
        this.parent.children.splice(this.parent.children.indexOf(this), 1);
        this.removed = true;
    }
}

let loaded;

function all(node, list = []) {
    list.push(node);
    node.children.forEach((child) => all(child, list));

    return list;
}

function snapshot(node) {
    return JSON.stringify(
        all(node).map((n) => [n.id, n.name, n.x, n.y, n._characters, n.data]),
    );
}

/** A checkout frame: repeated "Cancel" labels, a nested group, a layer in a font this computer lacks. */
function document() {
    loaded = new Set();
    const frame = new Node('FRAME', { name: 'Checkout', x: 10 }, [
        new Node('TEXT', { name: 'Title', text: 'Pay now' }),
        new Node('GROUP', { name: 'Footer' }, [
            new Node('FRAME', { name: 'Buttons' }, [
                new Node('TEXT', { name: 'Cancel', text: 'Cancel' }),
                new Node('TEXT', {
                    name: 'Total',
                    text: 'Total: {amount}',
                    font: 'Brand',
                    missingFont: true,
                }),
            ]),
            new Node('TEXT', { name: 'Cancel again', text: 'Cancel' }),
        ]),
        new Node('TEXT', { name: 'Spacer', text: '  ' }),
    ]);
    const page = new Node('PAGE', {}, [frame]);
    const root = new Node('DOCUMENT', {}, [page]);

    return { root, page, frame };
}

/** A Locally API double with the real contract: 409 on existing keys and on stale versions. */
function server() {
    const keys = {};
    const calls = [];
    const json = (status, body) =>
        new Response(body === undefined ? '' : JSON.stringify(body), {
            status,
        });

    const fetch = async (url, init) => {
        calls.push({ url, init });
        assert.equal(init.headers.Authorization, 'Bearer ' + TOKEN);
        const path = decodeURIComponent(
            new URL(url).pathname.replace('/api/v1/projects/checkout', ''),
        );
        const body = init.body ? JSON.parse(init.body) : {};
        let match;

        if (path === '') {
            return json(200, {
                data: {
                    slug: 'checkout',
                    base_locale: 'en',
                    locales: ['en', 'pt-BR', 'es'],
                },
            });
        }

        if ((match = path.match(/^\/locales\/(.+)\/translations$/))) {
            assert.match(url, /format=json-flat&fallback=false/);
            const out = {};
            Object.entries(keys).forEach(([id, key]) => {
                const t = key.translations[match[1]];

                if (t && ['approved', 'outdated'].includes(t.state)) {
                    out[id] = t.value;
                }
            });

            return json(200, out);
        }

        if (path === '/keys' && init.method === 'POST') {
            const id = body.namespace + ':' + body.key;

            if (keys[id]) {
                return json(409, { detail: `Key ${id} already exists.` });
            }

            keys[id] = {
                id,
                version: 1,
                translations: {
                    en: {
                        value: body.translations.en,
                        state: 'approved',
                        version: 1,
                    },
                },
            };

            return json(201, { data: keys[id] });
        }

        if ((match = path.match(/^\/keys\/([^/]+)\/translations\/(.+)$/))) {
            const key = keys[match[1]];
            const current = key.translations[match[2]];

            if ((current ? current.version : null) !== body.expected_version) {
                return json(409, {
                    detail: 'The key changed since you read it',
                });
            }

            key.translations[match[2]] = {
                value: body.value,
                state: 'approved',
                version: (body.expected_version || 0) + 1,
            };

            return json(200, { data: key });
        }

        if ((match = path.match(/^\/keys\/([^/]+)$/))) {
            return keys[match[1]]
                ? json(200, { data: keys[match[1]] })
                : json(404, { detail: 'Not found.' });
        }

        throw new Error('Unexpected ' + init.method + ' ' + path);
    };

    const client = plugin.createClient({
        url: 'https://l.test/',
        project: 'checkout',
        token: TOKEN,
        fetch,
    });

    return { keys, calls, client };
}

async function importFrame(doc, api) {
    const plan = await plugin.planImport({
        root: doc.root,
        selection: [doc.frame],
        client: api.client,
        namespace: 'figma',
    });

    return {
        plan,
        result: await plugin.applyImport({
            root: doc.root,
            client: api.client,
            plan,
        }),
    };
}

function localeInput(doc, api, locales) {
    return {
        root: doc.root,
        selection: [doc.frame],
        client: api.client,
        locales,
    };
}

async function applyLocales(doc, api, locales) {
    const plan = await plugin.planLocales(localeInput(doc, api, locales));
    const report = await plugin.applyLocales({
        root: doc.root,
        plan,
        getNode: async (id) =>
            all(doc.root).find((node) => node.id === id) || null,
        loadFont: async (font) => {
            if (font.family === 'Brand') {
                throw new Error('Font not available');
            }

            loaded.add(font.family);
        },
    });

    return { plan, report };
}

void test('text layers are found through nested groups and frames, in layer order', () => {
    const { frame } = document();

    assert.deepEqual(
        plugin.textLayers(frame).map((node) => node.name),
        ['Title', 'Cancel', 'Total', 'Cancel again', 'Spacer'],
    );
    assert.equal(plugin.slug('Total: {amount}'), 'total_amount');
    assert.equal(plugin.slug('Ação já!'), 'acao_ja');
    assert.equal(plugin.slug('!!!'), 'text');
});

void test('the preview writes nothing, and repeated labels share one key', async () => {
    const doc = document();
    const api = server();
    const before = snapshot(doc.root);
    const plan = await plugin.planImport({
        root: doc.root,
        selection: [doc.frame],
        client: api.client,
        namespace: 'figma',
    });

    assert.equal(snapshot(doc.root), before);
    assert.ok(api.calls.every((call) => call.init.method === 'GET'));
    assert.deepEqual(
        plan.items.map((item) => [item.id, item.action]),
        [
            ['figma:pay_now', 'create'],
            ['figma:cancel', 'create'],
            ['figma:total_amount', 'create'],
            ['figma:cancel', 'same'],
        ],
    );
});

void test('import creates each key once with its base text and leaves the original frame untouched', async () => {
    const doc = document();
    const api = server();
    const before = snapshot(doc.frame);
    const { result } = await importFrame(doc, api);

    assert.deepEqual(Object.keys(api.keys).sort(), [
        'figma:cancel',
        'figma:pay_now',
        'figma:total_amount',
    ]);
    assert.equal(api.keys['figma:pay_now'].translations.en.value, 'Pay now');
    assert.deepEqual(result, {
        created: 3,
        updated: 0,
        linked: 4,
        conflicts: [],
    });
    assert.equal(
        api.calls.filter((call) => call.init.method === 'POST').length,
        3,
    );
    assert.equal(snapshot(doc.frame), before);
});

void test('a rerun creates no duplicate keys and updates a layer whose text changed', async () => {
    const doc = document();
    const api = server();
    await importFrame(doc, api);
    const title = plugin.textLayers(doc.frame)[0];
    title._characters = 'Pay today';
    const { plan, result } = await importFrame(doc, api);

    assert.deepEqual(
        plan.items.map((item) => item.action),
        ['update', 'same', 'same', 'same'],
    );
    assert.deepEqual(Object.keys(api.keys).sort(), [
        'figma:cancel',
        'figma:pay_now',
        'figma:total_amount',
    ]);
    assert.equal(api.keys['figma:pay_now'].translations.en.value, 'Pay today');
    assert.deepEqual(result, {
        created: 0,
        updated: 1,
        linked: 0,
        conflicts: [],
    });
});

void test('another file with the same labels links to the existing keys; a different text gets its own key', async () => {
    const api = server();
    await importFrame(document(), api);
    const other = document();
    plugin.textLayers(other.frame)[1]._characters = 'Cancel!';
    const { plan } = await importFrame(other, api);

    assert.deepEqual(
        plan.items.map((item) => [item.id, item.action]),
        [
            ['figma:pay_now', 'same'],
            ['figma:cancel_2', 'create'],
            ['figma:total_amount', 'same'],
            ['figma:cancel', 'same'],
        ],
    );
});

void test('a key changed in Locally since the preview is reported, not overwritten', async () => {
    const doc = document();
    const api = server();
    await importFrame(doc, api);
    plugin.textLayers(doc.frame)[0]._characters = 'Pay today';
    const plan = await plugin.planImport({
        root: doc.root,
        selection: [doc.frame],
        client: api.client,
        namespace: 'figma',
    });
    // A translator edits the base text between preview and import.
    api.keys['figma:pay_now'].translations.en = {
        value: 'Pay securely',
        state: 'approved',
        version: 2,
    };
    const result = await plugin.applyImport({
        root: doc.root,
        client: api.client,
        plan,
    });

    assert.equal(
        api.keys['figma:pay_now'].translations.en.value,
        'Pay securely',
    );
    assert.equal(result.updated, 0);
    assert.deepEqual(
        result.conflicts.map((conflict) => conflict.id),
        ['figma:pay_now'],
    );
});

void test('a key created with another text since the preview is a conflict', async () => {
    const doc = document();
    const api = server();
    const plan = await plugin.planImport({
        root: doc.root,
        selection: [doc.frame],
        client: api.client,
        namespace: 'figma',
    });
    api.keys['figma:cancel'] = {
        id: 'figma:cancel',
        version: 1,
        translations: { en: { value: 'Abort', state: 'approved', version: 1 } },
    };
    const result = await plugin.applyImport({
        root: doc.root,
        client: api.client,
        plan,
    });

    // Both "Cancel" layers stay unmapped; nothing overwrote the other key.
    assert.deepEqual(
        result.conflicts.map((conflict) => conflict.id),
        ['figma:cancel', 'figma:cancel'],
    );
    assert.equal(api.keys['figma:cancel'].translations.en.value, 'Abort');
    assert.equal(
        plugin.readMap(doc.root).layers[plugin.textLayers(doc.frame)[1].id],
        undefined,
    );
});

void test('each language gets one copy; absent translations and missing fonts keep the base text', async () => {
    const doc = document();
    const api = server();
    await importFrame(doc, api);
    api.keys['figma:pay_now'].translations['pt-BR'] = {
        value: 'Pagar agora',
        state: 'approved',
        version: 1,
    };
    api.keys['figma:cancel'].translations['pt-BR'] = {
        value: 'Cancelar',
        state: 'approved',
        version: 1,
    };
    api.keys['figma:total_amount'].translations['pt-BR'] = {
        value: 'Total: {amount}',
        state: 'approved',
        version: 1,
    };
    api.keys['figma:cancel'].translations.es = {
        value: 'Cancelar',
        state: 'draft',
        version: 1,
    };
    const before = snapshot(doc.frame);
    const { plan, report } = await applyLocales(doc, api, ['pt-BR', 'es']);

    assert.deepEqual(
        plan.locales[0].frames[0].layers.map((layer) => layer.status),
        [
            'translated',
            'translated',
            'missing-font',
            'translated',
            'not-imported',
        ],
    );
    // A draft is not approved, so Spanish has no translation yet.
    assert.ok(
        plan.locales[1].frames[0].layers.every(
            (layer) => layer.status !== 'translated',
        ),
    );
    assert.deepEqual(report, [
        {
            frame: 'Checkout',
            locale: 'pt-BR',
            translated: 3,
            kept: 1,
            fontsMissing: 1,
        },
        // Nothing to write in Spanish, so the missing font does not matter.
        {
            frame: 'Checkout',
            locale: 'es',
            translated: 0,
            kept: 5,
            fontsMissing: 0,
        },
    ]);
    assert.equal(snapshot(doc.frame), before);

    const copies = doc.page.children.filter((node) => node !== doc.frame);
    assert.deepEqual(
        copies.map((copy) => copy.name),
        ['Checkout [pt-BR]', 'Checkout [es]'],
    );
    assert.deepEqual(
        plugin.textLayers(copies[0]).map((node) => node.characters),
        ['Pagar agora', 'Cancelar', 'Total: {amount}', 'Cancelar', '  '],
    );
    assert.equal(plugin.textLayers(copies[1])[0].characters, 'Pay now');
    assert.notEqual(copies[0].x, doc.frame.x);
});

void test('applying a language again replaces its copy instead of adding another', async () => {
    const doc = document();
    const api = server();
    await importFrame(doc, api);
    api.keys['figma:cancel'].translations['pt-BR'] = {
        value: 'Cancelar',
        state: 'approved',
        version: 1,
    };
    await applyLocales(doc, api, ['pt-BR']);
    api.keys['figma:pay_now'].translations['pt-BR'] = {
        value: 'Pagar agora',
        state: 'approved',
        version: 1,
    };
    await applyLocales(doc, api, ['pt-BR']);

    const copies = doc.page.children.filter((node) => node !== doc.frame);
    assert.equal(copies.length, 1);
    assert.equal(plugin.textLayers(copies[0])[0].characters, 'Pagar agora');
});

void test('the token is never stored in the file, and the plugin ships no credentials', async () => {
    const doc = document();
    const api = server();
    await importFrame(doc, api);
    await applyLocales(doc, api, ['pt-BR']);

    all(doc.root).forEach((node) =>
        assert.doesNotMatch(JSON.stringify(node.data), /lcl_/),
    );
    ['code.js', 'ui.html', 'manifest.json'].forEach((file) => {
        assert.doesNotMatch(
            readFileSync(join(__dirname, '..', file), 'utf8'),
            /lcl_[A-Za-z0-9]/,
        );
    });
});
