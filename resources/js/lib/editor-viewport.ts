/** One piece of a virtualised list: a rendered row, or empty space standing in for the rows skipped. */
export type ViewportSegment = { index: number } | { gap: number };

export type EditorQuery = {
    locale: string;
    state: string | null;
    search: string | null;
    tag: string | null;
    namespace: string | null;
    /** A translation branch; null or absent is main. */
    branch?: string | null;
    after: string | null;
    before: string | null;
};

function sum(heights: number[], from: number, to: number): number {
    let total = 0;

    for (let i = from; i < to; i++) {
        total += heights[i];
    }

    return total;
}

/**
 * Rows to render for a scrolled list: those in view plus `overscan` on each side, plus pinned rows (an open
 * editor or the focused cell) wherever they are, so a dirty draft or focus survives scrolling. Gaps between
 * rendered rows keep the full scroll height, so the DOM stays bounded however long the list is.
 */
export function viewportSegments(
    heights: number[],
    scrollTop: number,
    viewportHeight: number,
    overscan = 5,
    pinned: number[] = [],
): ViewportSegment[] {
    let start = 0;
    let top = 0;

    while (start < heights.length && top + heights[start] <= scrollTop) {
        top += heights[start];
        start++;
    }

    let end = start;
    let bottom = top;

    while (end < heights.length && bottom < scrollTop + viewportHeight) {
        bottom += heights[end];
        end++;
    }

    const indexes = new Set<number>();

    for (
        let i = Math.max(0, start - overscan);
        i < Math.min(heights.length, end + overscan);
        i++
    ) {
        indexes.add(i);
    }

    pinned
        .filter((i) => i >= 0 && i < heights.length)
        .forEach((i) => indexes.add(i));

    const segments: ViewportSegment[] = [];
    let next = 0;

    for (const index of [...indexes].sort((a, b) => a - b)) {
        if (index > next) {
            segments.push({ gap: sum(heights, next, index) });
        }

        segments.push({ index });
        next = index + 1;
    }

    if (next < heights.length) {
        segments.push({ gap: sum(heights, next, heights.length) });
    }

    return segments;
}

/** The row an arrow key moves focus to (the one above or below), or null at either end of the page. */
export function adjacentRowId(
    rowIds: string[],
    current: string | undefined,
    key: string,
): string | null {
    const index = current === undefined ? -1 : rowIds.indexOf(current);
    const step = key === 'ArrowDown' ? 1 : key === 'ArrowUp' ? -1 : 0;

    if (index < 0 || step === 0) {
        return null;
    }

    return rowIds[index + step] ?? null;
}

/** The next target language after `current` this person may edit, or null at the end (Tab then leaves as usual). */
export function nextEditableLocale(
    targets: string[],
    current: string,
    canEdit: (locale: string) => boolean,
): string | null {
    return (
        targets
            .slice(targets.indexOf(current) + 1)
            .find((tag) => canEdit(tag)) ?? null
    );
}

/**
 * The editor URL query for a change. A changed filter or language starts again from the first page: the cursor
 * is dropped unless the change carries one.
 */
export function editorQuery(
    current: Omit<EditorQuery, 'after' | 'before'>,
    next: Partial<EditorQuery>,
): EditorQuery {
    return {
        ...current,
        search: current.search || null,
        after: null,
        before: null,
        ...next,
    };
}
