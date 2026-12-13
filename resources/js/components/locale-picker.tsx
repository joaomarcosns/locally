import { usePage } from '@inertiajs/react';
import { Plus, X } from 'lucide-react';
import { useId, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslations } from '@/hooks/use-translations';
import {
    COMMON_LOCALES,
    LOCALE_PATTERN,
    localeName,
    normalizeLocale,
} from '@/lib/locales';

type Props = {
    /** Field name; each locale is sent as name[]. */
    name: string;
    value: string[];
    onChange: (locales: string[]) => void;
    /** Shown first and not removable (the base locale). */
    locked?: string;
    disabled?: boolean;
};

export default function LocalePicker({
    name,
    value,
    onChange,
    locked,
    disabled = false,
}: Props) {
    const t = useTranslations();
    const { locale } = usePage().props;
    const listId = useId();
    const [draft, setDraft] = useState('');
    const [error, setError] = useState<string | null>(null);

    const add = () => {
        const tag = normalizeLocale(draft);

        if (!tag) {
            return;
        }

        if (!LOCALE_PATTERN.test(tag)) {
            setError(t('Use a language code like en, pt-BR, or zh-Hans.'));

            return;
        }

        if (!value.includes(tag)) {
            onChange([...value, tag]);
        }

        setDraft('');
        setError(null);
    };

    return (
        <div className="grid gap-3">
            <ul className="flex flex-wrap gap-2">
                {value.map((tag) => (
                    <li
                        key={tag}
                        className="flex h-8 items-center gap-2 rounded-md border bg-card pr-1 pl-2.5 text-sm"
                    >
                        <input type="hidden" name={`${name}[]`} value={tag} />
                        <span className="font-mono text-xs text-brand">
                            {tag}
                        </span>
                        <span className="text-muted-foreground">
                            {localeName(tag, locale)}
                        </span>
                        {tag === locked ? (
                            <span className="px-1.5 font-mono text-[10.5px] text-muted-foreground uppercase">
                                {t('base')}
                            </span>
                        ) : (
                            <button
                                type="button"
                                disabled={disabled}
                                onClick={() =>
                                    onChange(
                                        value.filter((item) => item !== tag),
                                    )
                                }
                                className="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-50"
                                aria-label={t('Remove :locale', {
                                    locale: tag,
                                })}
                            >
                                <X className="size-3.5" />
                            </button>
                        )}
                    </li>
                ))}
            </ul>

            {!disabled && (
                <div className="flex gap-2">
                    <Input
                        list={listId}
                        value={draft}
                        onChange={(event) => setDraft(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                add();
                            }
                        }}
                        placeholder={t('Add a language, e.g. es or pt-BR')}
                        aria-label={t('Add a language')}
                        aria-invalid={!!error}
                        className="h-9 max-w-xs"
                    />
                    <datalist id={listId}>
                        {COMMON_LOCALES.filter(
                            (tag) => !value.includes(tag),
                        ).map((tag) => (
                            <option key={tag} value={tag}>
                                {localeName(tag, locale)}
                            </option>
                        ))}
                    </datalist>
                    <Button
                        type="button"
                        variant="outline"
                        className="h-9"
                        onClick={add}
                    >
                        <Plus />
                        {t('Add')}
                    </Button>
                </div>
            )}
            {error && <p className="text-sm text-destructive">{error}</p>}
        </div>
    );
}
