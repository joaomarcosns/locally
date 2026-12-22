import { readdir, readFile, stat } from 'node:fs/promises';
import { extname, join, relative } from 'node:path';

/** Calls that take a key as their first argument: i18next, vue-i18n, Laravel, Flutter's easy_localization. */
export const DEFAULT_FUNCTIONS = [
    't',
    '$t',
    'i18n.t',
    '__',
    'trans',
    'trans_choice',
    '@lang',
    'tr',
    'translate',
];

const EXTENSIONS = new Set([
    '.js',
    '.jsx',
    '.mjs',
    '.cjs',
    '.ts',
    '.tsx',
    '.vue',
    '.svelte',
    '.html',
    '.php',
    '.dart',
    '.kt',
    '.java',
    '.swift',
    '.py',
    '.rb',
]);

const SKIP = new Set([
    'node_modules',
    'vendor',
    '.git',
    'dist',
    'build',
    '.next',
    '.nuxt',
    'coverage',
    'storage',
    '.dart_tool',
    'Pods',
]);

const MAX_BYTES = 1024 * 1024;

/**
 * Regex for `fn('key')`, `fn("key")`, `fn(\`key\`)`, and Dart's `'key'.tr()`.
 *
 * @param {string[]} functions
 */
export function usagePattern(functions) {
    const names = functions
        .map((name) => name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
        .join('|');

    return new RegExp(
        `(?:(?<![\\w$.])(?:${names})\\(\\s*(['"\`])((?:(?!\\1)[^\\\\\\n]|\\\\.)+)\\1)|(?:(['"])([^'"\\n]+)\\3\\.tr\\()`,
        'g',
    );
}

/**
 * Keys used in one file's text, with their line numbers. Keys built at runtime (`t(\`${x}.title\`)`) are skipped.
 *
 * @param {string} text
 * @param {RegExp} pattern
 * @returns {{ key: string, line: number }[]}
 */
export function keysIn(text, pattern) {
    const found = [];

    for (const match of text.matchAll(pattern)) {
        const key = match[2] ?? match[4];

        if (key.includes('${') || /\s/.test(key)) {
            continue;
        }

        found.push({
            key,
            line: text.slice(0, match.index).split('\n').length,
        });
    }

    return found;
}

/**
 * `ns:key` as Locally names keys; a key without a namespace belongs to the default one.
 *
 * @param {string} key
 * @param {string} defaultNamespace
 */
export function normalize(key, defaultNamespace) {
    return key.includes(':') ? key : `${defaultNamespace}:${key}`;
}

/**
 * Every source file under the given folders.
 *
 * @param {string[]} roots
 * @returns {AsyncGenerator<string>}
 */
export async function* sourceFiles(roots) {
    for (const root of roots) {
        const entries = await readdir(root, { withFileTypes: true }).catch(
            () => [],
        );

        for (const entry of entries) {
            const path = join(root, entry.name);

            if (entry.isDirectory() && !SKIP.has(entry.name)) {
                yield* sourceFiles([path]);
            } else if (
                entry.isFile() &&
                EXTENSIONS.has(extname(entry.name)) &&
                (await stat(path)).size <= MAX_BYTES
            ) {
                yield path;
            }
        }
    }
}

/**
 * Compare the keys the code uses with the project's keys.
 *
 * @param {{ roots: string[], cwd: string, functions: string[], defaultNamespace: string, projectKeys: Iterable<string>, namespace?: string }} options
 */
export async function scan({
    roots,
    cwd,
    functions,
    defaultNamespace,
    projectKeys,
    namespace,
}) {
    const pattern = usagePattern(functions);
    const used = new Map();
    let files = 0;

    for await (const file of sourceFiles(roots)) {
        files++;

        for (const { key, line } of keysIn(
            await readFile(file, 'utf8'),
            pattern,
        )) {
            const id = normalize(key, defaultNamespace);

            // With a namespace in the config, other namespaces belong to other tools or files.
            if (namespace && !id.startsWith(`${namespace}:`)) {
                continue;
            }

            if (!used.has(id)) {
                used.set(id, []);
            }

            used.get(id).push(`${relative(cwd, file)}:${line}`);
        }
    }

    const known = new Set(projectKeys);

    return {
        files,
        missing: [...used]
            .filter(([id]) => !known.has(id))
            .map(([id, places]) => ({ key: id, places }))
            .sort((a, b) => a.key.localeCompare(b.key)),
        unused: [...known].filter((id) => !used.has(id)).sort(),
    };
}
