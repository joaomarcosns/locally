import { router } from '@inertiajs/react';
import { BookA, Repeat } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { useTranslations } from '@/hooks/use-translations';
import { context } from '@/routes/keys';
import { update } from '@/routes/translations';
import type { TranslationKeyRow } from '@/types';

type Context = {
    glossary: {
        term: string;
        translation: string | null;
        note: string | null;
    }[];
    memory: { value: string; project: string; key: string; score: number }[];
};

/**
 * In the key panel: glossary terms the base text uses, and approved translations of the same text in the
 * team's other keys, with a button to use one.
 */
export default function KeyContext({
    teamSlug,
    projectSlug,
    row,
    locale,
    canEdit,
}: {
    teamSlug: string;
    projectSlug: string;
    row: TranslationKeyRow;
    locale: string;
    canEdit: boolean;
}) {
    const t = useTranslations();
    const [data, setData] = useState<Context | null>(null);

    useEffect(() => {
        const controller = new AbortController();

        fetch(
            context.url([teamSlug, projectSlug, row.id], { query: { locale } }),
            {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            },
        )
            .then((response) => (response.ok ? response.json() : null))
            .then(setData)
            .catch(() => !controller.signal.aborted && setData(null));

        return () => controller.abort();
    }, [teamSlug, projectSlug, row.id, row.base?.value, locale]);

    if (!data || (data.glossary.length === 0 && data.memory.length === 0)) {
        return null;
    }

    const use = (value: string) =>
        router.put(
            update.url([teamSlug, projectSlug, row.id, locale]),
            { value, version: row.target?.version ?? null },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => toast.success(t('Text saved.')),
                onError: (errors) =>
                    toast.error(
                        errors.version ?? errors.value ?? t('Could not save.'),
                    ),
            },
        );

    return (
        <section className="grid gap-4 border-b p-4 text-sm">
            {data.glossary.length > 0 && (
                <div>
                    <h3 className="mb-2 flex items-center gap-2 font-medium">
                        <BookA className="size-4" />
                        {t('Glossary')}
                    </h3>
                    <ul className="space-y-1">
                        {data.glossary.map((term) => (
                            <li key={term.term}>
                                <span className="font-medium">{term.term}</span>
                                {' → '}
                                {term.translation ?? (
                                    <span className="text-muted-foreground">
                                        {t('keep as is')}
                                    </span>
                                )}
                                {term.note && (
                                    <span className="block text-xs text-muted-foreground">
                                        {term.note}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {data.memory.length > 0 && (
                <div>
                    <h3 className="mb-2 flex items-center gap-2 font-medium">
                        <Repeat className="size-4" />
                        {t('Translation memory')}
                    </h3>
                    <ul className="space-y-2">
                        {data.memory.map((match) => (
                            <li
                                key={match.value}
                                className="flex items-start justify-between gap-3"
                            >
                                <div className="min-w-0">
                                    <p className="break-words" lang={locale}>
                                        {match.value}
                                    </p>
                                    <p className="font-mono text-xs text-muted-foreground">
                                        {match.score}% · {match.project} ·{' '}
                                        {match.key}
                                    </p>
                                </div>
                                {canEdit &&
                                    row.target?.value !== match.value && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => use(match.value)}
                                        >
                                            {t('Use this text')}
                                        </Button>
                                    )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </section>
    );
}
