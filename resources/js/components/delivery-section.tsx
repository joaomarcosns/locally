import { router } from '@inertiajs/react';
import { Check, Copy, Trash2 } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTranslations } from '@/hooks/use-translations';
import { delivery } from '@/routes/projects';
import { destroy, store } from '@/routes/releases';
import type { Project } from '@/types';

export type Release = {
    id: string;
    name: string;
    keys: number;
    locales: string[];
    created_by: string;
    created_at: string | null;
};

/**
 * Settings → Delivery link: a public, read-only URL per language that apps fetch at runtime.
 * `url` holds `__LOCALE__` where the language tag goes.
 */
export default function DeliverySection({
    teamSlug,
    project,
    url,
    releases,
}: {
    teamSlug: string;
    project: Project;
    url: string | null;
    releases: Release[];
}) {
    const t = useTranslations();
    const [copied, copy] = useClipboard();
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const [name, setName] = useState('');
    const [nameError, setNameError] = useState<string | undefined>();
    const releaseUrl = (release: string) =>
        `${example}?release=${encodeURIComponent(release)}`;

    const freeze = () =>
        router.post(
            store.url([teamSlug, project.slug]),
            { name },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onError: (errors) => setNameError(errors.name),
                onSuccess: () => {
                    setName('');
                    setNameError(undefined);
                },
                onFinish: () => setProcessing(false),
            },
        );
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

                    <div className="space-y-3 pt-4">
                        <h3 className="text-sm font-medium">{t('Versions')}</h3>
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'Freeze what the link serves now under a name, such as the app version. Apps that ask for it with ?release= keep those texts while you go on editing.',
                            )}
                        </p>
                        <form
                            className="flex gap-2"
                            onSubmit={(event) => {
                                event.preventDefault();
                                freeze();
                            }}
                        >
                            <Input
                                value={name}
                                onChange={(event) =>
                                    setName(event.target.value)
                                }
                                placeholder="v2.3"
                                aria-label={t('Version name')}
                                maxLength={40}
                                className="max-w-48"
                            />
                            <Button
                                type="submit"
                                variant="outline"
                                disabled={processing || name.trim() === ''}
                            >
                                {t('Freeze version')}
                            </Button>
                        </form>
                        <InputError message={nameError} />
                        {releases.length > 0 && (
                            <ul className="divide-y divide-border/70 rounded-md border border-border/70 text-sm">
                                {releases.map((release) => (
                                    <li
                                        key={release.id}
                                        className="flex items-center gap-3 px-3 py-2"
                                    >
                                        <span className="font-mono font-medium">
                                            {release.name}
                                        </span>
                                        <span className="flex-1 truncate text-xs text-muted-foreground">
                                            {t(':count keys · :name · :date', {
                                                count: release.keys,
                                                name: release.created_by,
                                                date: release.created_at
                                                    ? new Date(
                                                          release.created_at,
                                                      ).toLocaleDateString()
                                                    : '',
                                            })}
                                        </span>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            onClick={() =>
                                                copy(releaseUrl(release.name))
                                            }
                                        >
                                            {copied ===
                                            releaseUrl(release.name) ? (
                                                <Check />
                                            ) : (
                                                <Copy />
                                            )}
                                            {t('Copy link')}
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t(
                                                'Delete version :name',
                                                {
                                                    name: release.name,
                                                },
                                            )}
                                            disabled={processing}
                                            onClick={() =>
                                                confirm(
                                                    t(
                                                        'Delete this version? Apps asking for it get 404.',
                                                    ),
                                                ) &&
                                                router.delete(
                                                    destroy.url([
                                                        teamSlug,
                                                        project.slug,
                                                        release.id,
                                                    ]),
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <Trash2 />
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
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
