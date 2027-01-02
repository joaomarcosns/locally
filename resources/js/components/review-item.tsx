import { router } from '@inertiajs/react';
import { Check, Pencil } from 'lucide-react';
import { useState } from 'react';
import TranslationStateBadge from '@/components/translation-state-badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { approve } from '@/routes/translations';
import type { TranslationKeyRow } from '@/types';

type Props = {
    row: TranslationKeyRow & { translated_by: string | null };
    teamSlug: string;
    projectSlug: string;
    baseLocale: string;
    locale: string;
    canReview: boolean;
    selected?: boolean;
    onSelectedChange?: (selected: boolean) => void;
    /** Why the last bulk review skipped this row. */
    failure?: string | null;
};

export default function ReviewItem({
    row,
    teamSlug,
    projectSlug,
    baseLocale,
    locale,
    canReview,
    selected = false,
    onSelectedChange,
    failure = null,
}: Props) {
    const t = useTranslations();
    const target = row.target!;
    const [editing, setEditing] = useState(false);
    const [draft, setDraft] = useState(target.value);
    const [error, setError] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);

    const submit = (value: string | null) => {
        setProcessing(true);
        router.post(
            approve.url([teamSlug, projectSlug, row.id, locale]),
            { version: target.version, value },
            {
                preserveScroll: true,
                onError: (errors) =>
                    setError(errors.version ?? errors.value ?? null),
                onFinish: () => setProcessing(false),
            },
        );
    };

    const warnings = [
        row.missing_variables.length > 0 &&
            t('Missing :variables.', {
                variables: row.missing_variables
                    .map((name) => `{${name}}`)
                    .join(', '),
            }),
        row.unknown_variables.length > 0 &&
            t('Not in the base text: :variables.', {
                variables: row.unknown_variables
                    .map((name) => `{${name}}`)
                    .join(', '),
            }),
    ].filter(Boolean);

    return (
        <li className="grid gap-4 p-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] lg:gap-6">
            <div className="grid content-start gap-1.5">
                <div className="flex items-start gap-2.5">
                    {canReview && onSelectedChange && (
                        <Checkbox
                            checked={selected}
                            onCheckedChange={(checked) =>
                                onSelectedChange(checked === true)
                            }
                            aria-label={t('Select :key', {
                                key: `${row.namespace}:${row.key}`,
                            })}
                            className="mt-0.5"
                        />
                    )}
                    <p className="font-mono text-[12.5px] break-all">
                        <span className="text-muted-foreground">
                            {row.namespace}:
                        </span>
                        {row.key}
                    </p>
                </div>
                {row.description && (
                    <p className="text-xs text-muted-foreground">
                        {row.description}
                    </p>
                )}
                <p className="mt-1 font-mono text-[10.5px] tracking-[0.06em] text-muted-foreground uppercase">
                    {baseLocale} · {t('base')}
                </p>
                <p className="text-sm whitespace-pre-wrap">
                    {row.base?.value ?? '—'}
                </p>
            </div>

            <div className="grid content-start gap-1.5">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <TranslationStateBadge state={target.state} />
                    {target.state === 'outdated' && (
                        <span className="text-xs text-muted-foreground">
                            {t('The base text changed after approval.')}
                        </span>
                    )}
                    {row.translated_by && (
                        <span className="text-xs text-muted-foreground">
                            {t('by :name', { name: row.translated_by })}
                        </span>
                    )}
                </div>
                {editing ? (
                    <textarea
                        value={draft}
                        autoFocus
                        rows={Math.min(
                            6,
                            Math.max(2, draft.split('\n').length),
                        )}
                        onChange={(event) => setDraft(event.target.value)}
                        aria-label={t('Translation in :locale', { locale })}
                        className="w-full rounded-md border border-brand/50 bg-card px-2 py-1.5 text-sm ring-3 ring-brand/15 outline-none"
                    />
                ) : (
                    <p className="text-sm whitespace-pre-wrap">
                        {target.value}
                    </p>
                )}
                {warnings.length > 0 && (
                    <p className="text-xs text-review">{warnings.join(' ')}</p>
                )}
                {(error ?? failure) && (
                    <p className="text-xs text-destructive">
                        {error ?? failure}
                    </p>
                )}
            </div>

            {canReview && (
                <div className="flex items-start gap-2 lg:flex-col lg:items-stretch">
                    {editing ? (
                        <>
                            <Button
                                size="sm"
                                disabled={processing || draft.trim() === ''}
                                onClick={() => submit(draft)}
                            >
                                {processing ? <Spinner /> : <Check />}
                                {t('Save and approve')}
                            </Button>
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => {
                                    setEditing(false);
                                    setDraft(target.value);
                                }}
                            >
                                {t('Cancel')}
                            </Button>
                        </>
                    ) : (
                        <>
                            <Button
                                size="sm"
                                disabled={processing}
                                onClick={() => submit(null)}
                            >
                                {processing ? <Spinner /> : <Check />}
                                {t('Approve')}
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => setEditing(true)}
                            >
                                <Pencil />
                                {t('Edit')}
                            </Button>
                        </>
                    )}
                </div>
            )}
        </li>
    );
}
