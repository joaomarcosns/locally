import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import PluralHelp from '@/components/plural-help';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import { update } from '@/routes/translations';
import type { Translation } from '@/types';

type Props = {
    teamSlug: string;
    projectSlug: string;
    keyId: string;
    locale: string;
    translation: Translation | null;
    placeholder: string;
    maxLength?: number | null;
    readOnly?: boolean;
    /** The base text, for the plural helper on other languages. */
    baseText?: string | null;
    /** Told when the editor opens or closes, so a virtualised list keeps an open (maybe dirty) cell rendered. */
    onEditingChange?: (editing: boolean) => void;
    /** Tab in the open editor: saves a changed draft, then moves on. Without it Tab leaves the cell as usual. */
    onTabNext?: () => void;
    /** Names of other people who have this key open; the open editor warns before saving. */
    othersEditing?: string[];
};

/**
 * Inline editor for one translation. Enter saves, Shift+Enter adds a line, Esc cancels.
 * The save sends the version the translator started from, so a concurrent save is reported, not overwritten.
 */
export default function TranslationCell({
    teamSlug,
    projectSlug,
    keyId,
    locale,
    translation,
    placeholder,
    maxLength = null,
    readOnly = false,
    baseText = null,
    onEditingChange,
    onTabNext,
    othersEditing = [],
}: Props) {
    const t = useTranslations();
    const [editing, setEditing] = useState(false);
    const [draft, setDraft] = useState(translation?.value ?? '');
    const [startVersion, setStartVersion] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [conflict, setConflict] = useState(false);
    const [saving, setSaving] = useState(false);
    const field = useRef<HTMLTextAreaElement>(null);
    const reportEditing = useRef(onEditingChange);
    reportEditing.current = onEditingChange;

    useEffect(() => {
        if (!editing) {
            return;
        }

        reportEditing.current?.(true);

        return () => reportEditing.current?.(false);
    }, [editing]);

    useEffect(() => {
        if (editing) {
            field.current?.focus();
            field.current?.select();
        }
    }, [editing]);

    const start = () => {
        setDraft(translation?.value ?? '');
        setStartVersion(translation?.version ?? null);
        setError(null);
        setConflict(false);
        setEditing(true);
    };

    const save = (then?: () => void) => {
        if (draft.trim() === '' || draft === translation?.value) {
            setEditing(false);
            then?.();

            return;
        }

        setSaving(true);
        router.put(
            update.url([teamSlug, projectSlug, keyId, locale]),
            { value: draft, version: startVersion },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    setEditing(false);
                    setError(null);
                    then?.();
                },
                onError: (errors) => {
                    setError(errors.version ?? errors.value ?? null);
                    setConflict(!!errors.version);
                },
                onFinish: () => setSaving(false),
            },
        );
    };

    // A conflict reloads the row with the other person's save: the next save is checked against theirs.
    useEffect(() => {
        if (conflict) {
            setStartVersion(translation?.version ?? null);
        }
    }, [conflict, translation?.version]);

    if (readOnly) {
        return (
            <p
                title={t('You cannot edit this language.')}
                className={cn(
                    'px-2 py-1.5 text-sm break-words whitespace-pre-wrap',
                    !translation && 'text-muted-foreground/70 italic',
                )}
            >
                {translation?.value ?? '—'}
            </p>
        );
    }

    if (!editing) {
        return (
            <button
                type="button"
                onClick={start}
                className={cn(
                    'w-full rounded-md px-2 py-1.5 text-left text-sm break-words whitespace-pre-wrap hover:bg-muted/70',
                    !translation && 'text-muted-foreground/70 italic',
                )}
            >
                {translation?.value ?? placeholder}
            </button>
        );
    }

    return (
        <div className="grid gap-1.5">
            <textarea
                ref={field}
                value={draft}
                rows={Math.min(6, Math.max(2, draft.split('\n').length))}
                readOnly={saving}
                aria-label={t('Translation in :locale', { locale })}
                aria-invalid={!!error}
                onChange={(event) => setDraft(event.target.value)}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' && !event.shiftKey) {
                        event.preventDefault();
                        save();
                    } else if (
                        event.key === 'Tab' &&
                        !event.shiftKey &&
                        onTabNext
                    ) {
                        event.preventDefault();
                        save(onTabNext);
                    } else if (event.key === 'Escape') {
                        setEditing(false);
                    }
                }}
                className="w-full resize-y rounded-md border border-brand/50 bg-card px-2 py-1.5 text-sm ring-3 ring-brand/15 outline-none aria-invalid:border-destructive aria-invalid:ring-destructive/15"
            />
            {baseText && (
                <PluralHelp
                    baseText={baseText}
                    draft={draft}
                    locale={locale}
                    onInsert={(text) => {
                        const at =
                            field.current?.selectionStart ?? draft.length;
                        const end = field.current?.selectionEnd ?? at;
                        // Replaces the selection, so a selected draft is swapped for the template.
                        setDraft(draft.slice(0, at) + text + draft.slice(end));
                    }}
                />
            )}
            {othersEditing.length > 0 && !error && (
                <p role="status" className="text-xs text-review">
                    {t(
                        'Also editing this key: :names. If they save first, you will choose which text to keep.',
                        { names: othersEditing.join(', ') },
                    )}
                </p>
            )}
            {error ? (
                <div className="grid gap-1 text-xs">
                    <p className="text-destructive">{error}</p>
                    {conflict && translation && (
                        <p className="rounded-md bg-muted px-2 py-1.5 whitespace-pre-wrap text-muted-foreground">
                            <span className="font-medium text-foreground">
                                {t('Their text:')}
                            </span>{' '}
                            {translation.value}
                        </p>
                    )}
                </div>
            ) : (
                <p className="flex gap-2 text-[11px] text-muted-foreground">
                    {maxLength !== null && (
                        <span
                            className={cn(
                                'tabular-nums',
                                characters(draft) > maxLength &&
                                    'font-medium text-review',
                            )}
                        >
                            {characters(draft)}/{maxLength}
                        </span>
                    )}
                    {saving
                        ? t('Saving…')
                        : t(
                              'Enter to save · Shift+Enter for a new line · Esc to cancel',
                          )}
                </p>
            )}
        </div>
    );
}

/** Characters as the server counts them (code points, like mb_strlen), so an emoji counts once. */
function characters(text: string): number {
    return Array.from(text).length;
}
