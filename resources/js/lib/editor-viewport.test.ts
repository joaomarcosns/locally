import { describe, expect, it } from 'vite-plus/test';
import {
    adjacentRowId,
    editorQuery,
    nextEditableLocale,
    viewportSegments,
} from './editor-viewport';
import type { ViewportSegment } from './editor-viewport';

const rows = (segments: ViewportSegment[]) =>
    segments.flatMap((segment) => ('index' in segment ? [segment.index] : []));

const height = (segments: ViewportSegment[], heights: number[]) =>
    segments.reduce(
        (total, segment) =>
            total + ('gap' in segment ? segment.gap : heights[segment.index]),
        0,
    );

describe('viewportSegments', () => {
    const heights = Array.from({ length: 20_000 }, (_, i) =>
        i % 7 === 0 ? 120 : 64,
    );

    it('renders a bounded window of a large list and keeps its full height', () => {
        const segments = viewportSegments(heights, 0, 640, 5);

        expect(rows(segments).length).toBeLessThan(25);
        expect(rows(segments)[0]).toBe(0);
        expect(height(segments, heights)).toBe(
            heights.reduce((a, b) => a + b, 0),
        );
    });

    it('moves the window with the scroll position', () => {
        const top = heights.slice(0, 10_000).reduce((a, b) => a + b, 0);
        const rendered = rows(viewportSegments(heights, top, 640, 5));

        expect(rendered).toContain(10_000);
        expect(rendered).not.toContain(0);
        expect(rendered.length).toBeLessThan(25);
        // Stable order: indexes only go up, so row ids keep their DOM order.
        expect(rendered).toEqual([...rendered].sort((a, b) => a - b));
    });

    it('keeps pinned rows (an open editor or focus) rendered off screen, with gaps around them', () => {
        const segments = viewportSegments(
            heights,
            0,
            640,
            5,
            [15_000, -1, 99_999],
        );

        expect(rows(segments)).toContain(15_000);
        expect(rows(segments)).not.toContain(14_999);
        expect(height(segments, heights)).toBe(
            heights.reduce((a, b) => a + b, 0),
        );
    });

    it('handles an empty list', () => {
        expect(viewportSegments([], 0, 640)).toEqual([]);
    });
});

describe('keyboard navigation across off-screen rows', () => {
    const ids = Array.from({ length: 5_000 }, (_, i) => `row-${i}`);
    const heights = ids.map(() => 64);

    it('moves to the row above or below and stops at either end of the page', () => {
        expect(adjacentRowId(ids, 'row-10', 'ArrowDown')).toBe('row-11');
        expect(adjacentRowId(ids, 'row-10', 'ArrowUp')).toBe('row-9');
        expect(adjacentRowId(ids, 'row-0', 'ArrowUp')).toBeNull();
        expect(adjacentRowId(ids, 'row-4999', 'ArrowDown')).toBeNull();
        expect(adjacentRowId(ids, 'missing', 'ArrowDown')).toBeNull();
        expect(adjacentRowId(ids, undefined, 'ArrowDown')).toBeNull();
        expect(adjacentRowId(ids, 'row-10', 'Enter')).toBeNull();
    });

    it('renders each row ArrowDown reaches past the window while the scroll position stays put', () => {
        // The page as the editor builds it: the focused row and the pending focus target are pinned.
        let focused = 'row-0';
        const firstRendered = rows(viewportSegments(heights, 0, 640, 6));

        for (let step = 0; step < 100; step++) {
            const next = adjacentRowId(ids, focused, 'ArrowDown')!;
            const rendered = rows(
                viewportSegments(heights, 0, 640, 6, [
                    ids.indexOf(focused),
                    ids.indexOf(next),
                ]),
            );

            expect(rendered).toContain(ids.indexOf(next));
            expect(rendered.length).toBeLessThanOrEqual(
                firstRendered.length + 2,
            );
            focused = next;
        }

        expect(focused).toBe('row-100');
        expect(firstRendered).not.toContain(100);
    });

    it('renders the row ArrowUp reaches above a window scrolled far down', () => {
        const top = 4_000 * 64;
        const rendered = rows(viewportSegments(heights, top, 640, 6));
        const above = ids.indexOf(
            adjacentRowId(ids, `row-${rendered[0]}`, 'ArrowUp')!,
        );

        expect(rendered).not.toContain(above);
        expect(
            rows(viewportSegments(heights, top, 640, 6, [rendered[0], above])),
        ).toContain(above);
    });
});

describe('nextEditableLocale', () => {
    const targets = ['de', 'es', 'fr', 'pt-BR'];

    it('skips languages the person cannot edit and stops at the end', () => {
        const canEdit = (tag: string) => tag !== 'es';

        expect(nextEditableLocale(targets, 'de', canEdit)).toBe('fr');
        expect(nextEditableLocale(targets, 'fr', canEdit)).toBe('pt-BR');
        expect(nextEditableLocale(targets, 'pt-BR', canEdit)).toBeNull();
        expect(nextEditableLocale(targets, 'de', () => false)).toBeNull();
    });
});

describe('editorQuery', () => {
    const current = {
        locale: 'pt-BR',
        state: 'draft',
        search: '',
        tag: null,
        namespace: 'checkout',
    };

    it('drops the cursor when a filter changes', () => {
        expect(editorQuery(current, { namespace: 'common' })).toEqual({
            locale: 'pt-BR',
            state: 'draft',
            search: null,
            tag: null,
            namespace: 'common',
            after: null,
            before: null,
        });
    });

    it('keeps a cursor the change carries', () => {
        expect(
            editorQuery(current, { locale: 'es', after: 'abc' }),
        ).toMatchObject({ locale: 'es', namespace: 'checkout', after: 'abc' });
    });
});
