// Locally Figma plugin: imports selected text layers as keys and applies each language to a copy of the frame.
// Figma runs this file as is (no build step, so no modules and no ?. or ??); Node requires it in the tests.

const MAP = 'locally';
const SLUG_LENGTH = 50;

/** Text layers under a node, depth first, in layer order, so a copy of a frame lists them in the same order. */
function textLayers(node) {
    if (node.type === 'TEXT') {
        return [node];
    }

    const layers = [];
    (node.children || []).forEach(function (child) {
        textLayers(child).forEach(function (layer) {
            layers.push(layer);
        });
    });

    return layers;
}

function slug(text) {
    const value = text
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, SLUG_LENGTH)
        .replace(/_+$/, '');

    return value || 'text';
}

/**
 * Which key each layer is and which copy each frame has, stored on the document rather than on the layers, so the
 * original frame is never written to. Node ids are stable within a file.
 */
function readMap(root) {
    const stored = root.getPluginData(MAP);
    const map = stored ? JSON.parse(stored) : {};

    return { layers: map.layers || {}, copies: map.copies || {} };
}

function writeMap(root, map) {
    root.setPluginData(MAP, JSON.stringify(map));
}

/** The Locally API calls the plugin needs, with a project token that has translations:read and translations:write. */
function createClient(options) {
    const base =
        options.url.replace(/\/+$/, '') +
        '/api/v1/projects/' +
        encodeURIComponent(options.project);

    async function request(method, path, body) {
        const init = {
            method: method,
            headers: {
                Authorization: 'Bearer ' + options.token,
                Accept: 'application/json',
            },
        };

        if (body !== undefined) {
            init.headers['Content-Type'] = 'application/json';
            init.body = JSON.stringify(body);
        }

        const response = await options.fetch(base + path, init);
        const text = await response.text();

        return {
            status: response.status,
            body: text ? JSON.parse(text) : null,
        };
    }

    function fail(response) {
        const detail =
            response.body && (response.body.detail || response.body.message);

        return new Error(
            'Locally answered ' +
                response.status +
                (detail ? ': ' + detail : '.'),
        );
    }

    function keyPath(id) {
        return '/keys/' + encodeURIComponent(id);
    }

    return {
        async project() {
            const response = await request('GET', '');

            if (response.status !== 200) {
                throw fail(response);
            }

            return response.body.data;
        },
        /** The key, or null when the project has none with that id. */
        async key(id) {
            const response = await request('GET', keyPath(id));

            if (response.status === 404) {
                return null;
            }

            if (response.status !== 200) {
                throw fail(response);
            }

            return response.body.data;
        },
        /** Returns { status, key?, error? }: 201 created, 409 exists (someone else created it), other: error. */
        async createKey(namespace, key, locale, text) {
            const translations = {};
            translations[locale] = text;
            const response = await request('POST', '/keys', {
                namespace: namespace,
                key: key,
                tags: ['figma'],
                translations: translations,
            });

            return response.status === 201
                ? { status: 201, key: response.body.data }
                : { status: response.status, error: fail(response).message };
        },
        /** Returns { status, key?, error? }: 200 saved, 409 stale expected_version, other: error. */
        async saveText(id, locale, text, expectedVersion) {
            const response = await request(
                'PUT',
                keyPath(id) + '/translations/' + encodeURIComponent(locale),
                { value: text, expected_version: expectedVersion },
            );

            return response.status === 200
                ? { status: 200, key: response.body.data }
                : { status: response.status, error: fail(response).message };
        },
        /** Approved texts of one language by "namespace:key", without fallback, so absent translations stay absent. */
        async translations(locale) {
            const response = await request(
                'GET',
                '/locales/' +
                    encodeURIComponent(locale) +
                    '/translations?format=json-flat&fallback=false',
            );

            if (response.status !== 200) {
                throw fail(response);
            }

            return response.body;
        },
    };
}

function baseOf(key, locale) {
    return key && key.translations[locale] ? key.translations[locale] : null;
}

/**
 * Preview of the import: one item per text layer with the key it maps to and what the import would do.
 * Actions: create (new key), update (the layer's key has another base text), same (the key already has this text).
 */
async function planImport(input) {
    const project = await input.client.project();
    const locale = project.base_locale;
    const map = readMap(input.root);
    const fetched = {};
    const planned = {}; // key id → text this run gives it
    const byText = {}; // text → key id, so repeated labels share one key
    const items = [];

    async function load(id) {
        if (!(id in fetched)) {
            fetched[id] = await input.client.key(id);
        }

        return fetched[id];
    }

    function claim(id, text) {
        return planned[id] === undefined || planned[id] === text;
    }

    const layers = [];
    input.selection.forEach(function (node) {
        textLayers(node).forEach(function (layer) {
            layers.push(layer);
        });
    });

    for (const node of layers) {
        const text = node.characters;

        if (text.trim() === '') {
            continue;
        }

        let id = null;
        let key = null;
        const bound = map.layers[node.id];

        if (bound && claim(bound, text)) {
            key = await load(bound);
            id = key ? bound : null;
        }

        if (id === null && byText[text]) {
            id = byText[text];
            key = fetched[id];
        }

        for (let n = 1; id === null; n++) {
            const candidate =
                input.namespace + ':' + slug(text) + (n > 1 ? '_' + n : '');
            const existing = claim(candidate, text)
                ? await load(candidate)
                : false;

            if (
                existing === null ||
                (existing &&
                    baseOf(existing, locale) &&
                    baseOf(existing, locale).value === text)
            ) {
                id = candidate;
                key = existing;
            }
        }

        const base = baseOf(key, locale);
        let action = 'same';

        if (planned[id] === undefined) {
            action =
                key === null
                    ? 'create'
                    : base && base.value === text
                      ? 'same'
                      : 'update';
        }

        planned[id] = text;
        byText[text] = byText[text] || id;
        items.push({
            nodeId: node.id,
            layer: node.name,
            text: text,
            id: id,
            action: action,
            before: base ? base.value : null,
            expectedVersion: base ? base.version : null,
        });
    }

    return { locale: locale, items: items };
}

/** Writes the previewed plan. A key someone changed since the preview is reported, never overwritten. */
async function applyImport(input) {
    const map = readMap(input.root);
    const locale = input.plan.locale;
    const failed = {}; // key id → message
    const result = { created: 0, updated: 0, linked: 0, conflicts: [] };

    for (const item of input.plan.items) {
        const separator = item.id.indexOf(':');
        let response = null;

        if (item.action === 'create') {
            response = await input.client.createKey(
                item.id.slice(0, separator),
                item.id.slice(separator + 1),
                locale,
                item.text,
            );

            if (response.status === 409) {
                // Created since the preview: fine when it has this text, a conflict otherwise.
                const base = baseOf(await input.client.key(item.id), locale);
                response =
                    base && base.value === item.text
                        ? { status: 200 }
                        : {
                              status: 409,
                              error:
                                  'Key ' +
                                  item.id +
                                  ' was created with another text since the preview.',
                          };
            } else if (response.status === 201) {
                result.created++;
            }
        } else if (item.action === 'update') {
            response = await input.client.saveText(
                item.id,
                locale,
                item.text,
                item.expectedVersion,
            );

            if (response.status === 200) {
                result.updated++;
            }
        }

        if (response && response.status >= 300) {
            failed[item.id] = response.error;
        }

        if (failed[item.id]) {
            result.conflicts.push({
                nodeId: item.nodeId,
                id: item.id,
                error: failed[item.id],
            });
            continue;
        }

        if (map.layers[item.nodeId] !== item.id) {
            result.linked++;
        }

        map.layers[item.nodeId] = item.id;
    }

    writeMap(input.root, map);

    return result;
}

/** Preview of each language on each selected frame: the text every layer would get, or why it keeps its own. */
async function planLocales(input) {
    const map = readMap(input.root);
    const locales = [];

    for (const locale of input.locales) {
        const texts = await input.client.translations(locale);
        const frames = input.selection.map(function (frame) {
            return {
                frameId: frame.id,
                name: frame.name,
                layers: textLayers(frame).map(function (node) {
                    const id = map.layers[node.id] || null;
                    const to =
                        id && typeof texts[id] === 'string' ? texts[id] : null;
                    let status = 'translated';

                    if (id === null) {
                        status = 'not-imported';
                    } else if (to === null) {
                        status = 'missing';
                    } else if (node.hasMissingFont) {
                        status = 'missing-font';
                    }

                    return {
                        nodeId: node.id,
                        id: id,
                        from: node.characters,
                        to: to,
                        status: status,
                    };
                }),
            };
        });
        locales.push({ locale: locale, frames: frames });
    }

    return { locales: locales };
}

/**
 * Creates one copy of each frame per language and writes the translations into the copy. A rerun replaces that
 * language's earlier copy. The original frame is only read.
 */
async function applyLocales(input) {
    const map = readMap(input.root);
    const report = [];

    for (let index = 0; index < input.plan.locales.length; index++) {
        const entry = input.plan.locales[index];

        for (const planned of entry.frames) {
            const frame = await input.getNode(planned.frameId);

            if (!frame) {
                continue;
            }

            const copies = map.copies[frame.id] || {};
            const previous = copies[entry.locale]
                ? await input.getNode(copies[entry.locale])
                : null;

            if (previous && !previous.removed) {
                previous.remove();
            }

            const copy = frame.clone();
            copy.name = frame.name + ' [' + entry.locale + ']';
            copy.x = frame.x + (frame.width + 80) * (index + 1);
            copy.y = frame.y;
            const targets = textLayers(copy);
            const counts = {
                frame: frame.name,
                locale: entry.locale,
                translated: 0,
                kept: 0,
                fontsMissing: 0,
            };

            for (let i = 0; i < planned.layers.length; i++) {
                const layer = planned.layers[i];
                const target = targets[i];

                if (layer.status !== 'translated' || !target) {
                    counts[
                        layer.status === 'missing-font'
                            ? 'fontsMissing'
                            : 'kept'
                    ]++;
                    continue;
                }

                try {
                    const fonts = target.getRangeAllFontNames(
                        0,
                        target.characters.length,
                    );
                    await Promise.all(fonts.map(input.loadFont));
                    target.characters = layer.to;
                    counts.translated++;
                } catch {
                    counts.fontsMissing++;
                }
            }

            copies[entry.locale] = copy.id;
            map.copies[frame.id] = copies;
            report.push(counts);
        }
    }

    writeMap(input.root, map);

    return report;
}

if (typeof module !== 'undefined') {
    module.exports = {
        textLayers,
        slug,
        readMap,
        createClient,
        planImport,
        applyImport,
        planLocales,
        applyLocales,
    };
}

if (typeof figma !== 'undefined') {
    let importPlan = null;
    let localePlan = null;

    const client = async function () {
        const settings = await figma.clientStorage.getAsync('settings');

        if (!settings || !settings.token) {
            throw new Error('Save the Locally URL, project and token first.');
        }

        return createClient({
            url: settings.url,
            project: settings.project,
            token: settings.token,
            fetch: fetch,
        });
    };

    const settings = async function () {
        const stored = (await figma.clientStorage.getAsync('settings')) || {};

        return {
            url: stored.url || '',
            project: stored.project || '',
            namespace: stored.namespace || 'figma',
            hasToken: Boolean(stored.token),
        };
    };

    figma.showUI(__html__, { width: 380, height: 520 });
    void settings().then(function (value) {
        figma.ui.postMessage({ type: 'settings', settings: value });
    });

    figma.ui.onmessage = async function (message) {
        try {
            const selection = figma.currentPage.selection.slice();

            if (message.type === 'save-settings') {
                const stored =
                    (await figma.clientStorage.getAsync('settings')) || {};
                // The token stays in this computer's plugin storage, never in the Figma file.
                await figma.clientStorage.setAsync('settings', {
                    url: message.url,
                    project: message.project,
                    namespace: message.namespace,
                    token: message.token || stored.token,
                });
                figma.ui.postMessage({
                    type: 'settings',
                    settings: await settings(),
                });
            } else if (message.type === 'preview-import') {
                const stored = await settings();
                importPlan = await planImport({
                    root: figma.root,
                    selection: selection,
                    client: await client(),
                    namespace: stored.namespace,
                });
                figma.ui.postMessage({ type: 'import-plan', plan: importPlan });
            } else if (message.type === 'apply-import' && importPlan) {
                const result = await applyImport({
                    root: figma.root,
                    client: await client(),
                    plan: importPlan,
                });
                importPlan = null;
                figma.ui.postMessage({ type: 'import-result', result: result });
            } else if (message.type === 'preview-locales') {
                localePlan = await planLocales({
                    root: figma.root,
                    selection: selection,
                    client: await client(),
                    locales: message.locales,
                });
                figma.ui.postMessage({ type: 'locale-plan', plan: localePlan });
            } else if (message.type === 'apply-locales' && localePlan) {
                const report = await applyLocales({
                    root: figma.root,
                    plan: localePlan,
                    getNode: function (id) {
                        return figma.getNodeByIdAsync(id);
                    },
                    loadFont: function (font) {
                        return figma.loadFontAsync(font);
                    },
                });
                localePlan = null;
                figma.ui.postMessage({ type: 'locale-result', report: report });
            }
        } catch (error) {
            figma.ui.postMessage({ type: 'error', message: error.message });
        }
    };
}
