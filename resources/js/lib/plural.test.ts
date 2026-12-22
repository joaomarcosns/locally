import { describe, expect, it } from 'vite-plus/test';
import {
    pluralCategories,
    pluralExamples,
    pluralTemplate,
    pluralVariables,
} from './plural';

describe('pluralVariables', () => {
    it('reads each plural with its options, nested ones and exact selectors included', () => {
        const message =
            '{name}, you have {count, plural, =0 {nothing} one {# item} other {# items in {place, select, cart {your cart} other {a list}}}}. {rank, selectordinal, one {#st} other {#th}}';

        expect(pluralVariables(message)).toEqual([
            {
                name: 'count',
                type: 'plural',
                options: {
                    '=0': 'nothing',
                    one: '# item',
                    other: '# items in {place, select, cart {your cart} other {a list}}',
                },
            },
            {
                name: 'rank',
                type: 'selectordinal',
                options: { one: '#st', other: '#th' },
            },
        ]);
    });

    it('ignores plain variables, selects and broken messages', () => {
        expect(pluralVariables('Pay {amount}')).toEqual([]);
        expect(
            pluralVariables('{gender, select, male {He} other {They}}'),
        ).toEqual([]);
        expect(pluralVariables('{count, plural, one {# item')).toEqual([]);
    });
});

describe('pluralCategories', () => {
    it('follows each language', () => {
        expect(pluralCategories('en')).toEqual(['one', 'other']);
        expect(pluralCategories('ja')).toEqual(['other']);
        expect(pluralCategories('ru')).toEqual(['one', 'few', 'many', 'other']);
        expect(pluralCategories('en', 'selectordinal')).toEqual([
            'one',
            'two',
            'few',
            'other',
        ]);
    });

    it('gives numbers for each form', () => {
        expect(pluralExamples('ru').few).toEqual([2, 3, 4]);
    });
});

describe('pluralTemplate', () => {
    it('lists the target language forms, filled with the base text', () => {
        const [count] = pluralVariables(
            '{count, plural, =0 {Empty} one {# item} other {# items}}',
        );

        expect(pluralTemplate(count, 'ru')).toBe(
            '{count, plural, =0 {Empty} one {# item} few {# items} many {# items} other {# items}}',
        );
    });
});
