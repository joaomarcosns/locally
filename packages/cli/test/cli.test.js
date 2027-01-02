import assert from 'node:assert/strict';
import { mkdir, mkdtemp, readFile, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { run } from '../src/cli.js';

const project = {
    data: { slug: 'checkout', base_locale: 'en', locales: ['en', 'pt-BR'] },
};

async function setup(routes) {
    const cwd = await mkdtemp(join(tmpdir(), 'locally-cli-'));
    await writeFile(
        join(cwd, 'locally.json'),
        JSON.stringify({
            url: 'https://l.test/',
            project: 'checkout',
            path: 'locales/{locale}.json',
        }),
    );
    const calls = [];
    const lines = [];
    const fetch = async (url, init = {}) => {
        calls.push({ url, init });
        const [status, body] = routes(url, init);

        return new Response(
            typeof body === 'string' ? body : JSON.stringify(body),
            { status },
        );
    };

    return {
        cwd,
        calls,
        lines,
        io: {
            cwd,
            fetch,
            env: { LOCALLY_TOKEN: 'lcl_test' },
            log: (line) => lines.push(line),
            sleep: async () => {},
        },
    };
}

void test('pull writes every project language, with the token and the drafts filter', async () => {
    const { cwd, calls, io } = await setup((url) =>
        url.endsWith('/projects/checkout/')
            ? [200, project]
            : [
                  200,
                  url.includes('/pt-BR/') ? '{"pay":"Pagar"}' : '{"pay":"Pay"}',
              ],
    );

    assert.equal(await run(['pull', '--drafts'], io), 0);
    assert.equal(
        await readFile(join(cwd, 'locales/pt-BR.json'), 'utf8'),
        '{"pay":"Pagar"}',
    );
    assert.equal(
        await readFile(join(cwd, 'locales/en.json'), 'utf8'),
        '{"pay":"Pay"}',
    );
    assert.equal(
        calls[1].url,
        'https://l.test/api/v1/projects/checkout/locales/en/translations?format=json&states=draft%2Creviewed%2Capproved%2Coutdated',
    );
    assert.equal(calls[0].init.headers.Authorization, 'Bearer lcl_test');
});

void test('push uploads the base language, waits for the import, and fails on rejected rows', async () => {
    let polls = 0;
    const { cwd, calls, lines, io } = await setup((url, init) => {
        if (url.endsWith('/projects/checkout/')) return [200, project];
        if (init.method === 'POST')
            return [202, { data: { id: 'imp1', status: 'queued' } }];
        polls++;

        return [
            200,
            {
                data: {
                    id: 'imp1',
                    status: polls < 2 ? 'running' : 'completed',
                    counts: { created: 1, rejected: 1 },
                    rejected_rows: [{ key: 'Bad:x', reason: 'Bad key' }],
                },
            },
        ];
    });
    await mkdir(join(cwd, 'locales'));
    await writeFile(join(cwd, 'locales/en.json'), '{"pay":"Pay"}');

    assert.equal(await run(['push'], io), 1);
    const form = calls.find((call) => call.init.method === 'POST').init.body;
    assert.equal(form.get('locale'), 'en');
    assert.equal(form.get('mode'), 'add_missing');
    assert.equal(await form.get('file').text(), '{"pay":"Pay"}');
    assert.equal(polls, 2);
    assert.ok(lines.includes('  rejected Bad:x: Bad key'));
    // Old configs without "metadata" never read or patch keys.
    assert.ok(calls.every((call) => !call.url.includes('/keys')));
});

void test('push sends only the descriptions and tags in the metadata file, skipping unchanged keys', async () => {
    const keys = [
        {
            id: 'checkout:button.pay',
            description: 'Old',
            tags: ['web'],
            max_length: 20,
            version: 3,
        },
        {
            id: 'common:hello',
            description: 'Greeting — olá 👋',
            tags: [],
            max_length: null,
            version: 1,
        },
        {
            id: 'common:bye',
            description: null,
            tags: ['mobile'],
            max_length: null,
            version: 7,
        },
    ];
    const { cwd, calls, lines, io } = await setup((url, init) => {
        if (url.endsWith('/projects/checkout/')) return [200, project];
        if (url.endsWith('/imports'))
            return [
                202,
                {
                    data: {
                        id: 'imp1',
                        status: 'completed',
                        counts: { created: 0 },
                    },
                },
            ];
        if (url.includes('/keys?'))
            return [200, { data: keys, next_cursor: null }];
        if (init.method === 'PATCH') return [200, { data: {} }];

        return [404, { title: 'Not Found' }];
    });
    await writeFile(
        join(cwd, 'locally.json'),
        JSON.stringify({
            url: 'https://l.test/',
            project: 'checkout',
            path: 'locales/{locale}.json',
            metadata: 'locales/metadata.json',
        }),
    );
    await mkdir(join(cwd, 'locales'));
    await writeFile(join(cwd, 'locales/en.json'), '{}');
    await writeFile(
        join(cwd, 'locales/metadata.json'),
        JSON.stringify({
            'checkout:button.pay': { description: 'Pagar — 支払う' },
            hello: { description: 'Greeting — olá 👋', tags: [] },
            bye: { tags: ['mobile', 'critical'] },
        }),
    );

    assert.equal(await run(['push'], io), 0);
    const patches = calls.filter((call) => call.init.method === 'PATCH');
    assert.deepEqual(
        patches.map((call) => [call.url, JSON.parse(call.init.body)]),
        [
            [
                'https://l.test/api/v1/projects/checkout/keys/checkout%3Abutton.pay',
                { description: 'Pagar — 支払う', expected_version: 3 },
            ],
            [
                'https://l.test/api/v1/projects/checkout/keys/common%3Abye',
                { tags: ['mobile', 'critical'], expected_version: 7 },
            ],
        ],
    );
    assert.equal(patches[0].init.headers['Content-Type'], 'application/json');
    assert.equal(lines.at(-1), 'Updated metadata of 2 keys.');
});

void test('push fails when a metadata key is missing or its patch conflicts', async () => {
    const { cwd, lines, io } = await setup((url, init) => {
        if (url.endsWith('/projects/checkout/')) return [200, project];
        if (url.endsWith('/imports'))
            return [202, { data: { id: 'imp1', status: 'completed' } }];
        if (url.includes('/keys?'))
            return [
                200,
                {
                    data: [
                        {
                            id: 'common:hello',
                            description: null,
                            tags: [],
                            version: 1,
                        },
                    ],
                    next_cursor: null,
                },
            ];
        if (init.method === 'PATCH')
            return [409, { title: 'The key changed since you read it' }];

        return [404, {}];
    });
    await writeFile(
        join(cwd, 'locally.json'),
        JSON.stringify({
            url: 'https://l.test/',
            project: 'checkout',
            path: 'locales/{locale}.json',
            metadata: 'meta.json',
        }),
    );
    await mkdir(join(cwd, 'locales'));
    await writeFile(join(cwd, 'locales/en.json'), '{}');
    await writeFile(
        join(cwd, 'meta.json'),
        JSON.stringify({
            hello: { description: 'Hi' },
            'common:gone': { tags: [] },
        }),
    );

    assert.equal(await run(['push'], io), 1);
    assert.ok(
        lines.includes(
            '  metadata common:hello: 409 The key changed since you read it',
        ),
    );
    assert.ok(
        lines.includes('  metadata common:gone: not found in the project.'),
    );
    assert.equal(lines.at(-1), 'Updated metadata of 0 keys, 2 failed.');
});

void test('errors are reported, not thrown', async () => {
    const { lines, io } = await setup(() => [
        401,
        { title: 'Unauthenticated', detail: 'The token is not valid.' },
    ]);

    assert.equal(await run(['pull'], io), 1);
    assert.equal(
        lines.at(-1),
        'locally: 401 Unauthenticated: The token is not valid.',
    );
    assert.equal(await run(['pull'], { ...io, env: {} }), 1);
    assert.equal(
        lines.at(-1),
        'locally: Set LOCALLY_TOKEN to an API token for the project.',
    );
});

void test('scan reports keys the code uses that the project lacks, and project keys the code never uses', async () => {
    const { cwd, calls, lines, io } = await setup((url) =>
        url.includes('cursor=page2')
            ? [200, { data: [{ id: 'common:old.title' }], next_cursor: null }]
            : [
                  200,
                  {
                      data: [
                          { id: 'checkout:button.pay' },
                          { id: 'common:button.back' },
                      ],
                      next_cursor: 'page2',
                  },
              ],
    );
    await mkdir(join(cwd, 'src/node_modules/lib'), { recursive: true });
    await writeFile(
        join(cwd, 'src/cart.tsx'),
        [
            "const pay = t('checkout:button.pay');",
            'const back = i18n.t("button.back");',
            "const total = t('checkout:total', { count });",
            'const dynamic = t(`checkout:${name}`);',
            "const notAKey = format('checkout:ignored');",
        ].join('\n'),
    );
    await writeFile(join(cwd, 'src/home.dart'), "Text('checkout:hero'.tr())");
    await writeFile(
        join(cwd, 'src/node_modules/lib/index.js'),
        "t('vendor:key')",
    );

    assert.equal(await run(['scan', '--src', 'src'], io), 1);
    assert.ok(calls[0].url.endsWith('/keys?limit=500'));
    assert.ok(calls[1].url.endsWith('/keys?limit=500&cursor=page2'));
    assert.deepEqual(lines, [
        'Scanned 2 files against 3 keys.',
        'Used in code but missing in Locally (2):',
        '  checkout:hero  src/home.dart:1',
        '  checkout:total  src/cart.tsx:3',
        'In Locally but not found in code (1):',
        '  common:old.title',
    ]);
});

void test('scan passes when every used key exists, unless unused keys must fail too', async () => {
    const { cwd, io } = await setup(() => [
        200,
        {
            data: [{ id: 'common:hello' }, { id: 'common:bye' }],
            next_cursor: null,
        },
    ]);
    await writeFile(join(cwd, 'app.js'), "t('hello')");

    assert.equal(await run(['scan'], io), 0);
    assert.equal(await run(['scan', '--fail-on-unused'], io), 1);
});

void test('--branch scopes push, metadata and scan to the branch, and pull refuses it', async () => {
    const { cwd, calls, lines, io } = await setup((url, init) => {
        if (url.endsWith('/projects/checkout/')) return [200, project];
        if (url.endsWith('/imports'))
            return [202, { data: { id: 'imp1', status: 'completed' } }];
        if (url.includes('/keys?'))
            return [
                200,
                {
                    data: [
                        {
                            id: 'common:pay',
                            description: null,
                            tags: [],
                            version: 2,
                        },
                    ],
                    next_cursor: null,
                },
            ];
        if (init.method === 'PATCH') return [200, { data: {} }];

        return [404, {}];
    });
    await mkdir(join(cwd, 'locales'));
    await writeFile(join(cwd, 'locales/en.json'), '{"pay":"Pay"}');
    await writeFile(
        join(cwd, 'meta.json'),
        '{"pay":{"description":"Pay button"}}',
    );
    await writeFile(
        join(cwd, 'locally.json'),
        JSON.stringify({
            url: 'https://l.test',
            project: 'checkout',
            path: 'locales/{locale}.json',
            metadata: 'meta.json',
        }),
    );

    assert.equal(await run(['push', '--branch', 'feature/login'], io), 0);
    const form = calls.find((call) => call.url.endsWith('/imports')).init.body;
    assert.equal(form.get('branch'), 'feature/login');
    assert.ok(
        calls.some((call) =>
            call.url.includes('/keys?limit=500&branch=feature%2Flogin'),
        ),
    );
    const patch = calls.find((call) => call.init.method === 'PATCH');
    assert.equal(JSON.parse(patch.init.body).branch, 'feature/login');
    assert.ok(lines.some((line) => line.includes('on feature/login')));

    // "main" is main: nothing is sent.
    calls.length = 0;
    assert.equal(await run(['push', '--branch', 'main'], io), 0);
    assert.equal(
        calls
            .find((call) => call.url.endsWith('/imports'))
            .init.body.get('branch'),
        null,
    );

    assert.equal(await run(['pull', '--branch', 'feature/login'], io), 1);
    assert.ok(lines.at(-1).includes('pull reads main'));
});

const mergePreview = {
    data: {
        branch: 'feature/login',
        counts: { created: 1, updated: 0, unchanged: 0, conflict: 1 },
        keys: [
            {
                key: 'auth:title',
                change: 'created',
                translations: [
                    {
                        locale: 'en',
                        change: 'added',
                        branch: 'Sign in',
                        main: null,
                        version: null,
                    },
                ],
            },
            {
                key: 'checkout:pay',
                change: 'conflict',
                translations: [
                    {
                        locale: 'en',
                        change: 'conflict',
                        branch: 'Pay now',
                        main: 'Pay',
                        version: 3,
                    },
                ],
            },
        ],
    },
};

void test('merge previews, stops on conflicts without --prefer, and sends each choice with its main version', async () => {
    const { calls, lines, io } = await setup((url, init) => {
        if (url.includes('/branches/merge?')) return [200, mergePreview];
        if (url.endsWith('/branches/merge') && init.method === 'POST')
            return [
                200,
                {
                    data: {
                        merged: ['auth:title', 'checkout:pay'],
                        conflicts: [],
                    },
                },
            ];

        return [404, {}];
    });

    assert.equal(await run(['merge'], io), 1);
    assert.ok(lines.at(-1).includes('needs --branch'));

    assert.equal(await run(['merge', '--branch', 'feature/login'], io), 1);
    assert.ok(
        lines.some((line) =>
            line.includes(
                'conflict checkout:pay [en]: branch "Pay now", main "Pay"',
            ),
        ),
    );
    assert.ok(calls.every((call) => call.init.method !== 'POST'));

    assert.equal(
        await run(
            [
                'merge',
                '--branch',
                'feature/login',
                '--dry-run',
                '--prefer',
                'main',
            ],
            io,
        ),
        0,
    );
    assert.ok(calls.every((call) => call.init.method !== 'POST'));

    assert.equal(
        await run(
            ['merge', '--branch', 'feature/login', '--prefer', 'main'],
            io,
        ),
        0,
    );
    const post = calls.find((call) => call.init.method === 'POST');
    assert.deepEqual(JSON.parse(post.init.body), {
        branch: 'feature/login',
        keys: ['auth:title', 'checkout:pay'],
        choices: [
            { key: 'checkout:pay', locale: 'en', choice: 'main', version: 3 },
        ],
    });
    assert.ok(calls[0].url.endsWith('/branches/merge?branch=feature%2Flogin'));
    assert.equal(lines.at(-1), 'Merged 2 keys into main.');
});

void test('merge fails when main changed during the merge, and reports the 409 problem', async () => {
    let posted = false;
    const { lines, io } = await setup((url, init) => {
        if (init.method === 'POST') {
            posted = true;

            return [
                409,
                {
                    title: 'The branch conflicts with main',
                    detail: 'Preview the merge again.',
                },
            ];
        }

        return [200, mergePreview];
    });

    assert.equal(
        await run(
            ['merge', '--branch', 'feature/login', '--prefer', 'branch'],
            io,
        ),
        1,
    );
    assert.ok(posted);
    assert.equal(
        lines.at(-1),
        'locally: 409 The branch conflicts with main: Preview the merge again.',
    );
});

void test('delete-branch needs --yes and never deletes main', async () => {
    const { calls, lines, io } = await setup(() => [
        200,
        { data: { deleted: 2 } },
    ]);

    assert.equal(
        await run(['delete-branch', '--branch', 'feature/login'], io),
        1,
    );
    assert.equal(calls.length, 0);

    assert.equal(
        await run(['delete-branch', '--branch', 'main', '--yes'], io),
        1,
    );
    assert.equal(calls.length, 0);

    assert.equal(
        await run(['delete-branch', '--branch', 'feature/login', '--yes'], io),
        0,
    );
    assert.equal(calls[0].init.method, 'DELETE');
    assert.ok(calls[0].url.endsWith('/branches?branch=feature%2Flogin'));
    assert.equal(
        lines.at(-1),
        'Deleted feature/login and its 2 keys. Main is unchanged.',
    );
});

void test('branches lists each branch with its key count', async () => {
    const { lines, io } = await setup(() => [
        200,
        { data: [{ name: 'feature/login', keys: 3 }] },
    ]);

    assert.equal(await run(['branches'], io), 0);
    assert.equal(lines.at(-1), 'feature/login  3 keys');
});
