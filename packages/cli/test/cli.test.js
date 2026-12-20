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
