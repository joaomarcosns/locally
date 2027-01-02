/** One key of a merge preview, as MergeBranch::preview returns it. */
export type MergeRow = {
    key: string;
    change: 'created' | 'updated' | 'unchanged' | 'conflict';
    translations: {
        locale: string;
        change: 'added' | 'updated' | 'unchanged' | 'conflict';
        branch: string;
        main: string | null;
        version: number | null;
    }[];
};

export type MergePreview = {
    branch: string;
    counts: Record<MergeRow['change'], number>;
    keys: MergeRow[];
};

export type Choice = 'branch' | 'main';

/** "key|locale", how a per-conflict choice is stored. */
export const choiceId = (key: string, locale: string) => `${key}|${locale}`;

/**
 * The merge request for the selected keys: each conflict with its choice and the main version it was made
 * against, or null while a selected conflict has no choice yet.
 */
export function mergePayload(
    preview: MergePreview,
    selected: Set<string>,
    choices: Record<string, Choice>,
): {
    branch: string;
    keys: string[];
    choices: {
        key: string;
        locale: string;
        choice: Choice;
        version: number | null;
    }[];
} | null {
    const rows = preview.keys.filter((row) => selected.has(row.key));
    const conflicts = rows.flatMap((row) =>
        row.translations
            .filter((translation) => translation.change === 'conflict')
            .map((translation) => ({
                key: row.key,
                locale: translation.locale,
                choice: choices[choiceId(row.key, translation.locale)],
                version: translation.version,
            })),
    );

    if (conflicts.some((conflict) => conflict.choice === undefined)) {
        return null;
    }

    return {
        branch: preview.branch,
        keys: rows.map((row) => row.key),
        choices: conflicts,
    };
}
