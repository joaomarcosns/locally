import { usePage } from '@inertiajs/react';
import { useCallback } from 'react';

export type TranslateFn = (
    key: string,
    replace?: Record<string, string | number>,
) => string;

/**
 * Translates English source text with the JSON lines the server shares for the
 * browser's language (lang/<locale>.json). Unknown keys come back unchanged, and
 * `:name` placeholders are replaced the same way Laravel's __() does.
 */
export function useTranslations(): TranslateFn {
    const { translations } = usePage().props;

    return useCallback(
        (key, replace = {}) =>
            Object.entries(replace).reduce(
                (line, [name, value]) =>
                    line.replaceAll(`:${name}`, String(value)),
                translations[key] ?? key,
            ),
        [translations],
    );
}
