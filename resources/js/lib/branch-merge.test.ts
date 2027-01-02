import { describe, expect, it } from 'vitest';
import { mergePayload } from './branch-merge';
import type { MergePreview } from './branch-merge';

const preview: MergePreview = {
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
                {
                    locale: 'pt-BR',
                    change: 'updated',
                    branch: 'Pagar já',
                    main: 'Pagar',
                    version: 1,
                },
            ],
        },
    ],
};

describe('mergePayload', () => {
    it('waits for a choice on every selected conflict', () => {
        expect(
            mergePayload(preview, new Set(['auth:title', 'checkout:pay']), {}),
        ).toBeNull();
    });

    it('sends the selected keys and each choice with the main version it was made against', () => {
        expect(
            mergePayload(preview, new Set(['auth:title', 'checkout:pay']), {
                'checkout:pay|en': 'main',
            }),
        ).toEqual({
            branch: 'feature/login',
            keys: ['auth:title', 'checkout:pay'],
            choices: [
                {
                    key: 'checkout:pay',
                    locale: 'en',
                    choice: 'main',
                    version: 3,
                },
            ],
        });
    });

    it('ignores conflicts of keys left out of the merge', () => {
        expect(mergePayload(preview, new Set(['auth:title']), {})).toEqual({
            branch: 'feature/login',
            keys: ['auth:title'],
            choices: [],
        });
    });
});
