import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { parseArgs } from 'node:util';

const HELP = `Usage: locally <command> [options]

Commands:
  pull                 Download every project language into "path".
  push                 Upload one language file and wait for the import.

Options:
  --config <file>      Config file (default: locally.json).
  --drafts             pull: include drafts and reviewed texts, not only approved ones.
  --locale <tag>       push: the language to upload (default: the base language).
  --mode <mode>        push: add_missing (default) or overwrite.
  -h, --help           Show this help.

Environment:
  LOCALLY_TOKEN        API token for the project (required).
  LOCALLY_URL          Overrides "url" from the config file.
`;

const ALL_STATES = 'draft,reviewed,approved,outdated';

/**
 * Run the CLI. Returns the exit code instead of exiting, so tests can call it.
 *
 * @param {string[]} argv
 * @param {{ fetch?: typeof fetch, env?: Record<string, string | undefined>, cwd?: string, log?: (line: string) => void, sleep?: (ms: number) => Promise<void> }} [io]
 */
export async function run(argv, io = {}) {
    const log = io.log ?? console.log;

    try {
        const { values, positionals } = parseArgs({
            args: argv,
            allowPositionals: true,
            options: {
                config: { type: 'string', default: 'locally.json' },
                drafts: { type: 'boolean', default: false },
                locale: { type: 'string' },
                mode: { type: 'string', default: 'add_missing' },
                help: { type: 'boolean', short: 'h', default: false },
            },
        });
        const command = positionals[0];

        if (values.help || !['pull', 'push'].includes(command)) {
            log(HELP);

            return values.help ? 0 : 1;
        }

        const client = await createClient(values.config, io);

        return command === 'pull'
            ? await pull(client, values, log)
            : await push(client, values, log, io.sleep);
    } catch (error) {
        log(`locally: ${error.message}`);

        return 1;
    }
}

async function createClient(configFile, io) {
    const cwd = io.cwd ?? process.cwd();
    const env = io.env ?? process.env;
    const config = JSON.parse(await readFile(resolve(cwd, configFile), 'utf8'));
    const url = env.LOCALLY_URL ?? config.url;

    for (const [name, value] of Object.entries({
        url,
        project: config.project,
        path: config.path,
    })) {
        if (!value) {
            throw new Error(`"${name}" is missing from ${configFile}.`);
        }
    }

    if (!config.path.includes('{locale}')) {
        throw new Error(
            '"path" must contain {locale}, for example src/locales/{locale}.json.',
        );
    }

    if (!env.LOCALLY_TOKEN) {
        throw new Error('Set LOCALLY_TOKEN to an API token for the project.');
    }

    const base = `${url.replace(/\/$/, '')}/api/v1/projects/${encodeURIComponent(config.project)}`;
    const doFetch = io.fetch ?? fetch;

    return {
        config: { format: 'json', ...config },
        fileFor: (locale) =>
            resolve(cwd, config.path.replaceAll('{locale}', locale)),
        async call(path, init = {}) {
            const response = await doFetch(`${base}${path}`, {
                ...init,
                headers: {
                    Authorization: `Bearer ${env.LOCALLY_TOKEN}`,
                    Accept: 'application/json',
                    ...init.headers,
                },
            });

            if (!response.ok) {
                // Errors are RFC 9457 problem details: docs/api/README.md#errors.
                const problem = await response.json().catch(() => ({}));
                throw new Error(
                    `${response.status} ${problem.title ?? response.statusText}${problem.detail ? `: ${problem.detail}` : ''}`,
                );
            }

            return response;
        },
    };
}

async function pull(client, options, log) {
    const { data: project } = await (await client.call('/')).json();

    for (const locale of project.locales) {
        const query = new URLSearchParams({ format: client.config.format });

        if (options.drafts) {
            query.set('states', ALL_STATES);
        }

        if (client.config.namespace) {
            query.set('namespace', client.config.namespace);
        }

        const body = await (
            await client.call(
                `/locales/${encodeURIComponent(locale)}/translations?${query}`,
            )
        ).text();
        const file = client.fileFor(locale);
        await mkdir(dirname(file), { recursive: true });
        await writeFile(file, body);
        log(`${locale} → ${file}`);
    }

    return 0;
}

async function push(
    client,
    options,
    log,
    sleep = (ms) => new Promise((done) => setTimeout(done, ms)),
) {
    if (!['add_missing', 'overwrite'].includes(options.mode)) {
        throw new Error('--mode must be add_missing or overwrite.');
    }

    const locale =
        options.locale ??
        (await (await client.call('/')).json()).data.base_locale;
    const file = client.fileFor(locale);
    const form = new FormData();
    form.set(
        'file',
        new Blob([await readFile(file)]),
        file.split(/[\\/]/).pop(),
    );
    form.set('locale', locale);
    form.set('format', client.config.format);
    form.set('mode', options.mode);

    if (client.config.namespace) {
        form.set('namespace', client.config.namespace);
    }

    let { data: job } = await (
        await client.call('/imports', { method: 'POST', body: form })
    ).json();
    log(`Importing ${file} into ${locale}…`);

    // shortcut: fixed one-second polling for up to ten minutes; fine for files of thousands of keys.
    for (
        let tries = 0;
        !['completed', 'failed'].includes(job.status) && tries < 600;
        tries++
    ) {
        await sleep(1000);
        ({ data: job } = await (
            await client.call(`/imports/${job.id}`)
        ).json());
    }

    if (job.status !== 'completed') {
        log(
            `Import ${job.status === 'failed' ? 'failed' : 'did not finish'}${job.error ? `: ${job.error}` : '.'}`,
        );

        return 1;
    }

    const {
        created = 0,
        updated = 0,
        skipped = 0,
        rejected = 0,
    } = job.counts ?? {};
    log(
        `Created ${created}, updated ${updated}, skipped ${skipped}, rejected ${rejected}.`,
    );

    for (const row of job.rejected_rows ?? []) {
        log(`  rejected ${row.key}: ${row.reason}`);
    }

    return rejected > 0 ? 1 : 0;
}
