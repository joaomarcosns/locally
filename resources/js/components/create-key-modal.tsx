import { Form, useHttp, usePage } from '@inertiajs/react';
import { Sparkles } from 'lucide-react';
import type { ChangeEvent, PropsWithChildren } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { localeName } from '@/lib/locales';
import { store, suggest } from '@/routes/keys';
import type { Project } from '@/types/projects';

type Props = PropsWithChildren<{
    teamSlug: string;
    project: Project;
    canSuggest: boolean;
    /** The branch to add the key on; main when absent. */
    branch?: string | null;
}>;

type Fields = {
    namespace: string;
    key: string;
    value: string;
    description: string;
    locales: string[];
};

const textarea = 'w-full rounded-md border bg-card px-3 py-2 text-sm';

export default function CreateKeyModal({
    teamSlug,
    project,
    canSuggest,
    branch = null,
    children,
}: Props) {
    const t = useTranslations();
    const interfaceLocale = usePage().props.locale;
    const projectSlug = project.slug;
    const baseLocale = project.base_locale;
    const targets = project.locales.filter((tag) => tag !== baseLocale);
    const [open, setOpen] = useState(false);

    const [translations, setTranslations] = useState<Record<string, string>>(
        {},
    );
    const [suggestError, setSuggestError] = useState<string | null>(null);
    // The key fields live here so the AI request can send them; the Form still submits them by name.
    const fields = useHttp<Fields, { translations: Record<string, string> }>({
        namespace: '',
        key: '',
        value: '',
        description: '',
        locales: targets,
    });

    const field = (name: 'namespace' | 'key' | 'value' | 'description') => ({
        id: name,
        name,
        value: fields.data[name],
        onChange: (
            event: ChangeEvent<HTMLInputElement | HTMLTextAreaElement>,
        ) => fields.setData(name, event.target.value),
    });

    const generate = async () => {
        setSuggestError(null);
        // Send the project languages as they are now, not as they were when the dialog mounted.
        fields.transform((data) => ({ ...data, locales: targets }));

        try {
            const response = await fields.post(
                suggest.url([teamSlug, projectSlug]),
            );
            // Only fill empty languages: never overwrite what the person typed.
            setTranslations((current) => {
                const next = { ...current };

                for (const [tag, text] of Object.entries(
                    response.translations,
                )) {
                    if (!next[tag]?.trim()) {
                        next[tag] = text;
                    }
                }

                return next;
            });
        } catch {
            setSuggestError(
                t(
                    'Could not generate translations right now. Try again in a moment.',
                ),
            );
        }
    };

    const reset = () => {
        fields.reset();
        fields.clearErrors();
        setTranslations({});
        setSuggestError(null);
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);

                if (!next) {
                    reset();
                }
            }}
        >
            <DialogTrigger asChild>{children}</DialogTrigger>
            <DialogContent className="sm:max-w-4xl">
                <Form
                    {...store.form([teamSlug, projectSlug])}
                    options={{ preserveScroll: true }}
                    className="space-y-5"
                    onSuccess={() => {
                        setOpen(false);
                        reset();
                    }}
                >
                    {({ errors, processing }) => (
                        <>
                            <DialogHeader>
                                <DialogTitle>{t('New key')}</DialogTitle>
                                {branch && (
                                    <input
                                        type="hidden"
                                        name="branch"
                                        value={branch}
                                    />
                                )}
                                <DialogDescription>
                                    {t(
                                        'Your app looks up text by namespace and key, like checkout:button.pay.',
                                    )}
                                </DialogDescription>
                            </DialogHeader>

                            <div className="grid gap-6 md:grid-cols-2">
                                <div className="space-y-5">
                                    <div className="grid grid-cols-[2fr_3fr] gap-3">
                                        <div className="grid content-start gap-2">
                                            <Label htmlFor="namespace">
                                                {t('Namespace')}
                                            </Label>
                                            <Input
                                                {...field('namespace')}
                                                placeholder="common"
                                                className="font-mono"
                                            />
                                            <InputError
                                                message={errors.namespace}
                                            />
                                        </div>
                                        <div className="grid content-start gap-2">
                                            <Label htmlFor="key">
                                                {t('Key')}
                                            </Label>
                                            <Input
                                                {...field('key')}
                                                placeholder="button.pay"
                                                className="font-mono"
                                                required
                                                autoFocus
                                            />
                                            <InputError message={errors.key} />
                                        </div>
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="value">
                                            {t('Text in :locale', {
                                                locale: localeName(
                                                    baseLocale,
                                                    interfaceLocale,
                                                ),
                                            })}
                                        </Label>
                                        <textarea
                                            {...field('value')}
                                            rows={4}
                                            placeholder={t('Pay {amount} now')}
                                            className={textarea}
                                        />
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'Variables use ICU: {name}, or {count, plural, one {# item} other {# items}}.',
                                            )}
                                        </p>
                                        <InputError message={errors.value} />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="description">
                                            {t('Context for translators')}
                                        </Label>
                                        <textarea
                                            {...field('description')}
                                            rows={2}
                                            placeholder={t(
                                                'Where the text appears, length limits…',
                                            )}
                                            className={textarea}
                                        />
                                        <InputError
                                            message={errors.description}
                                        />
                                    </div>
                                </div>

                                {targets.length > 0 && (
                                    <div className="space-y-3 md:border-l md:pl-6">
                                        <div className="flex items-center justify-between gap-3">
                                            <div>
                                                <p className="text-sm font-medium">
                                                    {t('Translations')}
                                                </p>
                                                <p className="text-xs text-muted-foreground">
                                                    {t(
                                                        'Optional. Saved as drafts for review.',
                                                    )}
                                                </p>
                                            </div>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                onClick={generate}
                                                disabled={
                                                    !canSuggest ||
                                                    fields.processing ||
                                                    !fields.data.value.trim()
                                                }
                                            >
                                                {fields.processing ? (
                                                    <Spinner />
                                                ) : (
                                                    <Sparkles />
                                                )}
                                                {t('Generate with AI')}
                                            </Button>
                                        </div>
                                        {!canSuggest ? (
                                            <p className="text-xs text-muted-foreground">
                                                {t(
                                                    'To generate translations with AI, a team owner or admin adds a key in the team settings.',
                                                )}
                                            </p>
                                        ) : (
                                            !fields.data.value.trim() && (
                                                <p className="text-xs text-muted-foreground">
                                                    {t(
                                                        'Write the base text first.',
                                                    )}
                                                </p>
                                            )
                                        )}
                                        <InputError
                                            message={suggestError ?? undefined}
                                        />

                                        <div className="max-h-[50vh] space-y-4 overflow-y-auto pr-1">
                                            {targets.map((tag) => {
                                                const name = `translations[${tag}]`;

                                                return (
                                                    <div
                                                        key={tag}
                                                        className="grid gap-2"
                                                    >
                                                        <Label htmlFor={name}>
                                                            {localeName(
                                                                tag,
                                                                interfaceLocale,
                                                            )}{' '}
                                                            <span className="font-mono text-xs text-muted-foreground">
                                                                {tag}
                                                            </span>
                                                        </Label>
                                                        <textarea
                                                            id={name}
                                                            name={name}
                                                            rows={3}
                                                            value={
                                                                translations[
                                                                    tag
                                                                ] ?? ''
                                                            }
                                                            onChange={(e) =>
                                                                setTranslations(
                                                                    (
                                                                        current,
                                                                    ) => ({
                                                                        ...current,
                                                                        [tag]: e
                                                                            .target
                                                                            .value,
                                                                    }),
                                                                )
                                                            }
                                                            className={textarea}
                                                        />
                                                        <InputError
                                                            message={
                                                                errors[
                                                                    `translations.${tag}` as keyof typeof errors
                                                                ]
                                                            }
                                                        />
                                                    </div>
                                                );
                                            })}
                                            <InputError
                                                message={errors.translations}
                                            />
                                        </div>
                                    </div>
                                )}
                            </div>

                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        {t('Cancel')}
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner />}
                                    {t('Add key')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
