/**
 * Plural helpers for ICU messages such as `{count, plural, one {# item} other {# items}}`. The plural
 * categories each language needs come from the browser's CLDR data (Intl.PluralRules).
 */

export type PluralVariable = {
    name: string;
    type: 'plural' | 'selectordinal';
    /** Option text by selector, e.g. { one: '# item', other: '# items', '=0': 'none' }. */
    options: Record<string, string>;
};

const ORDER = ['zero', 'one', 'two', 'few', 'many', 'other'];

/** Index of the `}` that closes the `{` at `open`, or -1. */
function closing(text: string, open: number): number {
    let depth = 0;

    for (let at = open; at < text.length; at++) {
        if (text[at] === '{') {
            depth++;
        } else if (text[at] === '}' && --depth === 0) {
            return at;
        }
    }

    return -1;
}

/** Every plural and selectordinal variable in a message, nested ones included. */
export function pluralVariables(message: string): PluralVariable[] {
    const found: PluralVariable[] = [];
    const start = /\{\s*([A-Za-z_]\w*)\s*,\s*(plural|selectordinal)\s*,/g;

    for (let match = start.exec(message); match; match = start.exec(message)) {
        const end = closing(message, match.index);

        if (end === -1) {
            continue;
        }

        const body = message.slice(start.lastIndex, end);
        const options: Record<string, string> = {};
        let at = 0;

        while (at < body.length) {
            const head = /^\s*(?:offset:\d+\s*)?(=?[\w-]+)\s*\{/.exec(
                body.slice(at),
            );

            if (!head) {
                break;
            }

            const open = at + head[0].length - 1;
            const close = closing(body, open);

            if (close === -1) {
                break;
            }

            options[head[1]] = body.slice(open + 1, close);
            at = close + 1;
        }

        found.push({
            name: match[1],
            type: match[2] as PluralVariable['type'],
            options,
        });
    }

    return found;
}

function rules(locale: string, type: PluralVariable['type']): Intl.PluralRules {
    return new Intl.PluralRules(locale.replace('_', '-'), {
        type: type === 'selectordinal' ? 'ordinal' : 'cardinal',
    });
}

/** The categories a language needs, in CLDR order (`other` last). */
export function pluralCategories(
    locale: string,
    type: PluralVariable['type'] = 'plural',
): string[] {
    const categories = rules(locale, type).resolvedOptions().pluralCategories;

    return ORDER.filter((category) =>
        categories.includes(category as Intl.LDMLPluralRule),
    );
}

/** A few numbers that fall in each category, to show translators what each form is for. */
export function pluralExamples(
    locale: string,
    type: PluralVariable['type'] = 'plural',
): Record<string, number[]> {
    const pluralRules = rules(locale, type);
    const examples: Record<string, number[]> = {};

    for (const n of [...Array(201).keys(), 1000000]) {
        const category = pluralRules.select(n);
        examples[category] ??= [];

        if (examples[category].length < 3) {
            examples[category].push(n);
        }
    }

    return examples;
}

/**
 * A plural message with every category the language needs, starting from the base text's options
 * (the matching category, else `other`) so the translator replaces text instead of writing syntax.
 */
export function pluralTemplate(base: PluralVariable, locale: string): string {
    const exact = Object.keys(base.options).filter((selector) =>
        selector.startsWith('='),
    );
    const options = [...exact, ...pluralCategories(locale, base.type)].map(
        (selector) =>
            `${selector} {${base.options[selector] ?? base.options.other ?? '#'}}`,
    );

    return `{${base.name}, ${base.type}, ${options.join(' ')}}`;
}
