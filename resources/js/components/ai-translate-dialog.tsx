import { router, usePage } from '@inertiajs/react';
import { Sparkles } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { localeName } from '@/lib/locales';
import { estimate, store } from '@/routes/ai-translate';
import type { Project } from '@/types';

type Estimate = {
    keys: number;
    requests: number;
    input_tokens: number;
    output_tokens: number;
};

/**
 * "Translate missing with AI": pick a language, see how many keys and roughly how many tokens a run takes,
 * then queue it. Every result is a draft that still needs review.
 */
export default function AiTranslateDialog({
    teamSlug,
    project,
    locales,
}: {
    teamSlug: string;
    project: Project;
    locales: string[];
}) {
    const t = useTranslations();
    const interfaceLocale = usePage().props.locale;
    const [open, setOpen] = useState(false);
    const [locale, setLocale] = useState(locales[0] ?? '');
    const [result, setResult] = useState<Estimate | null>(null);
    const [processing, setProcessing] = useState(false);

    useEffect(() => {
        if (!open || !locale) {
            return;
        }

        let current = true;
        setResult(null);
        fetch(estimate.url([teamSlug, project.slug], { query: { locale } }), {
            headers: { Accept: 'application/json' },
        })
            .then((response) => (response.ok ? response.json() : null))
            .then((body) => current && setResult(body))
            .catch(() => current && setResult(null));

        return () => {
            current = false;
        };
    }, [open, locale, teamSlug, project.slug]);

    const number = (value: number) =>
        value.toLocaleString(interfaceLocale ?? undefined);

    const run = () =>
        router.post(
            store.url([teamSlug, project.slug]),
            { locale },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: () => setOpen(false),
            },
        );

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline">
                    <Sparkles />
                    {t('Translate missing')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {t('Translate missing texts with AI')}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            'Fills every key that has no text in the language with an AI draft. Drafts still need review before they ship.',
                        )}
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-2">
                    <Label htmlFor="ai-locale">{t('Language')}</Label>
                    <Select value={locale} onValueChange={setLocale}>
                        <SelectTrigger id="ai-locale" className="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {locales.map((tag) => (
                                <SelectItem key={tag} value={tag}>
                                    {localeName(tag, interfaceLocale)}{' '}
                                    <span className="font-mono text-xs text-muted-foreground">
                                        {tag}
                                    </span>
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
                <div className="rounded-xl border bg-muted/40 p-4 text-sm">
                    {result === null ? (
                        <Spinner />
                    ) : result.keys === 0 ? (
                        <p>{t('Nothing is missing in this language.')}</p>
                    ) : (
                        <div className="space-y-1">
                            <p className="font-medium">
                                {t(':keys keys in :requests requests', {
                                    keys: number(result.keys),
                                    requests: number(result.requests),
                                })}
                            </p>
                            <p className="text-muted-foreground">
                                {t(
                                    'About :input input and :output output tokens. The price depends on your AI provider and model.',
                                    {
                                        input: number(result.input_tokens),
                                        output: number(result.output_tokens),
                                    },
                                )}
                            </p>
                        </div>
                    )}
                </div>
                <DialogFooter className="gap-2">
                    <DialogClose asChild>
                        <Button variant="outline">{t('Cancel')}</Button>
                    </DialogClose>
                    <Button
                        disabled={processing || !result || result.keys === 0}
                        onClick={run}
                    >
                        {processing ? <Spinner /> : <Sparkles />}
                        {t('Translate')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
