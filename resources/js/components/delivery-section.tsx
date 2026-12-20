import { router } from '@inertiajs/react';
import { Check, Copy } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTranslations } from '@/hooks/use-translations';
import { delivery } from '@/routes/projects';
import type { Project } from '@/types';

/**
 * Settings → Delivery link: a public, read-only URL per language that apps fetch at runtime.
 * `url` holds `__LOCALE__` where the language tag goes.
 */
export default function DeliverySection({
    teamSlug,
    project,
    url,
}: {
    teamSlug: string;
    project: Project;
    url: string | null;
}) {
    const t = useTranslations();
    const [copied, copy] = useClipboard();
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const example = url?.replace('__LOCALE__', project.locales[0] ?? '');

    const submit = (enabled: boolean) =>
        router.put(
            delivery.url([teamSlug, project.slug]),
            { enabled, version: project.version },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onError: (errors) => setError(errors.version),
                onSuccess: () => setError(undefined),
                onFinish: () => setProcessing(false),
            },
        );

    return (
        <section className="mt-12 max-w-2xl space-y-6 border-t border-border/70 pt-12">
            <Heading
                variant="small"
                title={t('Delivery link')}
                description={t(
                    'A public, read-only address apps can fetch translations from without a token. It serves approved texts only and is cached for a minute.',
                )}
            />
            {example ? (
                <div className="space-y-3">
                    <div className="flex gap-2">
                        <Input
                            readOnly
                            value={example}
                            className="font-mono text-xs"
                            onFocus={(event) => event.target.select()}
                        />
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => copy(example)}
                        >
                            {copied === example ? <Check /> : <Copy />}
                            {copied === example ? t('Copied') : t('Copy')}
                        </Button>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'Change the last part to any project language: :locales.',
                            { locales: project.locales.join(', ') },
                        )}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={processing}
                            onClick={() =>
                                confirm(
                                    t(
                                        'Make a new link? The current one stops working at once.',
                                    ),
                                ) && submit(true)
                            }
                        >
                            {t('New link')}
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={processing}
                            onClick={() =>
                                confirm(
                                    t(
                                        'Turn the delivery link off? Apps using it stop getting translations.',
                                    ),
                                ) && submit(false)
                            }
                        >
                            {t('Turn off')}
                        </Button>
                    </div>
                </div>
            ) : (
                <Button
                    variant="outline"
                    disabled={processing}
                    onClick={() => submit(true)}
                >
                    {t('Turn on the delivery link')}
                </Button>
            )}
            <InputError message={error} />
        </section>
    );
}
