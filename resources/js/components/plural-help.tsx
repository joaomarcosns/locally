import { useTranslations } from '@/hooks/use-translations';
import {
    pluralCategories,
    pluralExamples,
    pluralTemplate,
    pluralVariables,
} from '@/lib/plural';
import { cn } from '@/lib/utils';

type Props = {
    baseText: string;
    draft: string;
    locale: string;
    onInsert: (text: string) => void;
};

/**
 * Under a translation whose base text has plurals: the forms this language needs (from CLDR), which ones the
 * draft already has, and a template to start from.
 */
export default function PluralHelp({
    baseText,
    draft,
    locale,
    onInsert,
}: Props) {
    const t = useTranslations();
    const base = pluralVariables(baseText);

    if (base.length === 0) {
        return null;
    }

    const written = pluralVariables(draft);

    return (
        <div className="grid gap-1.5 rounded-md border bg-muted/40 px-2 py-1.5 text-xs">
            {base.map((variable) => {
                const mine = written.find(
                    (item) => item.name === variable.name,
                );
                const needed = pluralCategories(locale, variable.type);
                const examples = pluralExamples(locale, variable.type);
                const extra = Object.keys(mine?.options ?? {}).filter(
                    (selector) =>
                        !selector.startsWith('=') && !needed.includes(selector),
                );

                return (
                    <div
                        key={variable.name}
                        className="flex flex-wrap items-center gap-1.5"
                    >
                        <span className="text-muted-foreground">
                            {t(':locale forms for', { locale })}{' '}
                            <code className="font-mono">{variable.name}</code>:
                        </span>
                        {needed.map((category) => {
                            const has = mine?.options[category] !== undefined;

                            return (
                                <span
                                    key={category}
                                    title={(examples[category] ?? []).join(
                                        ', ',
                                    )}
                                    className={cn(
                                        'rounded px-1.5 py-0.5 font-mono',
                                        has
                                            ? 'bg-approved/15 text-approved'
                                            : 'bg-review/15 text-review',
                                    )}
                                >
                                    {has ? '✓' : '+'} {category}
                                    {examples[category] && (
                                        <span className="ml-1 opacity-70">
                                            {examples[category].join(', ')}
                                        </span>
                                    )}
                                </span>
                            );
                        })}
                        {extra.map((category) => (
                            <span
                                key={category}
                                title={t('Not used in :locale', { locale })}
                                className="rounded px-1.5 py-0.5 font-mono text-muted-foreground line-through"
                            >
                                {category}
                            </span>
                        ))}
                        {!mine && (
                            <button
                                type="button"
                                onMouseDown={(event) => event.preventDefault()}
                                onClick={() =>
                                    onInsert(pluralTemplate(variable, locale))
                                }
                                className="rounded px-1.5 py-0.5 font-medium text-brand hover:bg-brand-soft"
                            >
                                {t('Insert plural template')}
                            </button>
                        )}
                    </div>
                );
            })}
        </div>
    );
}
