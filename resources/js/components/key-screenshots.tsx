import { router } from '@inertiajs/react';
import { Image, ImagePlus, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { destroy, index, store } from '@/routes/keys/screenshots';

type Screenshot = { id: string; name: string; url: string };

type Props = {
    teamSlug: string;
    projectSlug: string;
    keyId: string;
    canEdit: boolean;
};

/**
 * Pictures of where the key's text appears. Everyone on the project sees them; people who can change the
 * project add and remove them.
 */
export default function KeyScreenshots({
    teamSlug,
    projectSlug,
    keyId,
    canEdit,
}: Props) {
    const t = useTranslations();
    const input = useRef<HTMLInputElement>(null);
    const [screenshots, setScreenshots] = useState<Screenshot[] | null>(null);
    const [busy, setBusy] = useState(false);
    const [reload, setReload] = useState(0);

    useEffect(() => {
        const controller = new AbortController();

        fetch(index.url([teamSlug, projectSlug, keyId]), {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                return response.json();
            })
            .then((body: { screenshots: Screenshot[] }) =>
                setScreenshots(body.screenshots),
            )
            .catch((error: unknown) => {
                if (!controller.signal.aborted) {
                    console.error(error);
                    setScreenshots([]);
                }
            });

        return () => controller.abort();
    }, [teamSlug, projectSlug, keyId, reload]);

    const options = {
        preserveScroll: true,
        preserveState: true,
        onError: (errors: Record<string, string>) =>
            toast.error(
                errors.screenshot ?? t('Could not save the screenshot.'),
            ),
        onSuccess: () => setReload((count) => count + 1),
        onFinish: () => setBusy(false),
    };

    const upload = (file: File) => {
        setBusy(true);
        router.post(
            store.url([teamSlug, projectSlug, keyId]),
            { screenshot: file },
            { ...options, forceFormData: true },
        );
    };

    const remove = (screenshot: Screenshot) => {
        setBusy(true);
        router.delete(
            destroy.url([teamSlug, projectSlug, keyId, screenshot.id]),
            options,
        );
    };

    if (screenshots !== null && screenshots.length === 0 && !canEdit) {
        return null;
    }

    return (
        <section className="border-b p-4">
            <div className="mb-3 flex items-center justify-between gap-2">
                <h3 className="flex items-center gap-2 text-sm font-medium">
                    <Image className="size-4" />
                    {t('Screenshots')}
                </h3>
                {canEdit && (
                    <>
                        <input
                            ref={input}
                            type="file"
                            accept="image/png,image/jpeg,image/webp"
                            className="hidden"
                            onChange={(event) => {
                                const file = event.target.files?.[0];
                                event.target.value = '';

                                if (file) {
                                    upload(file);
                                }
                            }}
                        />
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={busy}
                            onClick={() => input.current?.click()}
                        >
                            {busy ? <Spinner /> : <ImagePlus />}
                            {t('Add screenshot')}
                        </Button>
                    </>
                )}
            </div>

            {screenshots === null ? (
                <Spinner />
            ) : screenshots.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Show translators where this text appears. PNG, JPG or WebP, up to 5 MB.',
                    )}
                </p>
            ) : (
                <ul className="grid grid-cols-2 gap-2">
                    {screenshots.map((screenshot) => (
                        <li
                            key={screenshot.id}
                            className="group relative overflow-hidden rounded-md border"
                        >
                            <a
                                href={screenshot.url}
                                target="_blank"
                                rel="noreferrer"
                            >
                                <img
                                    src={screenshot.url}
                                    alt={screenshot.name}
                                    loading="lazy"
                                    className="aspect-video w-full bg-muted object-contain"
                                />
                            </a>
                            {canEdit && (
                                <Button
                                    variant="secondary"
                                    size="icon"
                                    disabled={busy}
                                    aria-label={t('Remove :name', {
                                        name: screenshot.name,
                                    })}
                                    onClick={() => remove(screenshot)}
                                    className="absolute top-1 right-1 size-7 opacity-0 group-hover:opacity-100 focus-visible:opacity-100"
                                >
                                    <Trash2 className="size-3.5" />
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
