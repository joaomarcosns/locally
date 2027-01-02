import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { parseArgs } from 'node:util';
import { DEFAULT_FUNCTIONS, scan } from './scan.js';

const HELP = `Usage: locally <command> [options]

Commands:
  pull                 Download every project language into "path".
  push                 Upload one language file and wait for the import.
  scan                 Compare the keys your code uses with the project's keys.
  branches             List the project's translation branches.
  merge                Merge --branch into main (preview first; conflicts need --prefer).
  delete-branch        Discard --branch and its keys (needs --yes). Main is never touched.

Options:
  --config <file>      Config file (default: locally.json).
  --drafts             pull: include drafts and reviewed texts, not only approved ones.
  --locale <tag>       push: the language to upload (default: the base language).
  --mode <mode>        push: add_missing (default) or overwrite. Then sends
                       descriptions and tags from "metadata" in the config, if set.
  --src <dir>          scan: a folder to read (repeatable; default: "scan.src" from the config, or .).
  --fail-on-unused     scan: also fail when project keys are not found in the code.
  --json               scan: print the result as JSON.
  --branch <name>      push, scan, merge, delete-branch: work on this translation branch
                       instead of main. pull always reads main.
  --prefer <side>      merge: resolve every conflict with "branch" or "main".
  --dry-run            merge: print the preview and change nothing.
  --yes                delete-branch: confirm the deletion.
  -h, --help           Show this help.

Environment:
  LOCALLY_TOKEN        API token for the project (required).
  LOCALLY_URL          Overrides "url" from the config file.
`;

const ALL_STATES = 'draft,reviewed,approved,outdated';

const COMMANDS = ['pull', 'push', 'scan', 'branches', 'merge', 'delete-branch'];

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
                src: { type: 'string', multiple: true },
                'fail-on-unused': { type: 'boolean', default: false },
                json: { type: 'boolean', default: false },
                branch: { type: 'string' },
                prefer: { type: 'string' },
                'dry-run': { type: 'boolean', default: false },
                yes: { type: 'boolean', default: false },
                help: { type: 'boolean', short: 'h', default: false },
            },
        });
        const command = positionals[0];

        if (values.help || !COMMANDS.includes(command)) {
            log(HELP);

            return values.help ? 0 : 1;
        }

        const client = await createClient(values.config, io, values.branch);

        if (command === 'branches') {
            return await listBranches(client, log);
        }

        if (command === 'merge' || command === 'delete-branch') {
            if (!client.branch) {
                throw new Error(`${command} needs --branch <name> (not main).`);
            }

            return command === 'merge'
                ? await mergeBranch(client, values, log)
                : await deleteBranch(client, values, log);
        }

        if (command === 'scan') {
            return await scanCommand(
                client,
                values,
                log,
                io.cwd ?? process.cwd(),
            );
        }

        return command === 'pull'
            ? await pull(client, values, log)
            : await push(client, values, log, io.sleep);
    } catch (error) {
        log(`locally: ${error.message}`);

        return 1;
    }
}

async function createClient(configFile, io, branch) {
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
        // Main is the default, so "main" means no branch: docs/api/README.md#branches.
        branch: branch && branch !== 'main' ? branch : null,
        fileFor: (locale) =>
            resolve(cwd, config.path.replaceAll('{locale}', locale)),
        metadataFile: config.metadata && resolve(cwd, config.metadata),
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
    if (client.branch) {
        throw new Error(
            'pull reads main: branch keys reach the export once merged.',
        );
    }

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

    if (client.branch) {
        form.set('branch', client.branch);
    }

    if (client.config.namespace) {
        form.set('namespace', client.config.namespace);
    }

    let { data: job } = await (
        await client.call('/imports', { method: 'POST', body: form })
    ).json();
    log(
        `Importing ${file} into ${locale}${client.branch ? ` on ${client.branch}` : ''}…`,
    );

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

    const failed = client.metadataFile ? await pushMetadata(client, log) : 0;

    return rejected > 0 || failed > 0 ? 1 : 0;
}

/**
 * Send descriptions and tags from the "metadata" file. Only the fields an entry names are sent, so tags,
 * max_length, or texts set in Locally are never cleared by omission; unchanged keys are not touched.
 */
async function pushMetadata(client, log) {
    const entries = JSON.parse(await readFile(client.metadataFile, 'utf8'));
    const keys = new Map((await allKeys(client)).map((key) => [key.id, key]));
    let updated = 0;
    let failed = 0;

    for (const [name, fields] of Object.entries(entries)) {
        const id = name.includes(':')
            ? name
            : `${client.config.namespace ?? 'common'}:${name}`;
        const key = keys.get(id);
        const patch = Object.fromEntries(
            ['description', 'tags']
                .filter((field) => field in (fields ?? {}))
                .map((field) => [field, fields[field]]),
        );
        const same = (field) =>
            JSON.stringify(patch[field] ?? (field === 'tags' ? [] : null)) ===
            JSON.stringify(key[field]);

        if (!key) {
            log(`  metadata ${id}: not found in the project.`);
            failed++;
            continue;
        }

        if (Object.keys(patch).every(same)) {
            continue;
        }

        try {
            await client.call(`/keys/${encodeURIComponent(id)}`, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    ...patch,
                    expected_version: key.version,
                    ...(client.branch && { branch: client.branch }),
                }),
            });
            updated++;
        } catch (error) {
            log(`  metadata ${id}: ${error.message}`);
            failed++;
        }
    }

    log(
        `Updated metadata of ${updated} keys${failed ? `, ${failed} failed` : ''}.`,
    );

    return failed;
}

/** Every key of the project (or of the configured namespace), page by page: docs/api/README.md#pagination. */
async function allKeys(client) {
    const keys = [];
    const query = new URLSearchParams({ limit: '500' });

    if (client.branch) {
        query.set('branch', client.branch);
    }

    if (client.config.namespace) {
        query.set('namespace', client.config.namespace);
    }

    for (let cursor = null; ;) {
        if (cursor) {
            query.set('cursor', cursor);
        }

        const page = await (await client.call(`/keys?${query}`)).json();
        keys.push(...page.data);
        cursor = page.next_cursor;

        if (!cursor) {
            return keys;
        }
    }
}

async function scanCommand(client, options, log, cwd) {
    const settings = client.config.scan ?? {};
    const projectKeys = (await allKeys(client)).map((key) => key.id);

    const result = await scan({
        roots: (options.src ?? settings.src ?? ['.']).map((dir) =>
            resolve(cwd, dir),
        ),
        cwd,
        functions: settings.functions ?? DEFAULT_FUNCTIONS,
        defaultNamespace: client.config.namespace ?? 'common',
        namespace: client.config.namespace,
        projectKeys,
    });

    if (options.json) {
        log(JSON.stringify(result, null, 2));
    } else {
        log(
            `Scanned ${result.files} files against ${projectKeys.length} keys.`,
        );
        log(`Used in code but missing in Locally (${result.missing.length}):`);

        for (const { key, places } of result.missing) {
            log(
                `  ${key}  ${places.slice(0, 3).join(', ')}${places.length > 3 ? ` (+${places.length - 3})` : ''}`,
            );
        }

        // Keys built at runtime cannot be seen, so these are candidates, not proof.
        log(`In Locally but not found in code (${result.unused.length}):`);

        for (const key of result.unused) {
            log(`  ${key}`);
        }
    }

    return result.missing.length > 0 ||
        (options['fail-on-unused'] && result.unused.length > 0)
        ? 1
        : 0;
}

async function listBranches(client, log) {
    const { data } = await (await client.call('/branches')).json();

    if (data.length === 0) {
        log('No branches: every key is on main.');
    }

    for (const branch of data) {
        log(`${branch.name}  ${branch.keys} keys`);
    }

    return 0;
}

/**
 * Preview the merge, then publish every key of the branch into main. A conflict (main changed a text the branch
 * also changed) needs --prefer; the server checks main's versions again, so a text changed meanwhile is a 409.
 */
async function mergeBranch(client, options, log) {
    if (options.prefer && !['branch', 'main'].includes(options.prefer)) {
        throw new Error('--prefer must be branch or main.');
    }

    const query = new URLSearchParams({ branch: client.branch });
    const { data: preview } = await (
        await client.call(`/branches/merge?${query}`)
    ).json();
    const { created, updated, unchanged, conflict } = preview.counts;
    log(
        `${client.branch} → main: ${created} new, ${updated} updated, ${unchanged} unchanged, ${conflict} in conflict.`,
    );

    const conflicts = preview.keys.flatMap((row) =>
        row.translations
            .filter((translation) => translation.change === 'conflict')
            .map((translation) => ({ key: row.key, ...translation })),
    );

    for (const item of conflicts) {
        log(
            `  conflict ${item.key} [${item.locale}]: branch ${JSON.stringify(item.branch)}, main ${JSON.stringify(item.main)}`,
        );
    }

    if (options['dry-run']) {
        return 0;
    }

    if (conflicts.length > 0 && !options.prefer) {
        log(
            'Choose a side for the conflicts with --prefer branch or --prefer main.',
        );

        return 1;
    }

    const { data: result } = await (
        await client.call('/branches/merge', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                branch: client.branch,
                keys: preview.keys.map((row) => row.key),
                choices: conflicts.map((item) => ({
                    key: item.key,
                    locale: item.locale,
                    choice: options.prefer,
                    version: item.version,
                })),
            }),
        })
    ).json();
    log(`Merged ${result.merged.length} keys into main.`);

    for (const key of result.conflicts) {
        log(
            `  ${key} changed on main during the merge and stayed on the branch; run merge again.`,
        );
    }

    return result.conflicts.length > 0 ? 1 : 0;
}

async function deleteBranch(client, options, log) {
    if (!options.yes) {
        log(
            `This discards ${client.branch} and all its keys. Run again with --yes to confirm.`,
        );

        return 1;
    }

    const query = new URLSearchParams({ branch: client.branch });
    const { data } = await (
        await client.call(`/branches?${query}`, { method: 'DELETE' })
    ).json();
    log(
        `Deleted ${client.branch} and its ${data.deleted} keys. Main is unchanged.`,
    );

    return 0;
}
