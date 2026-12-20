import { router, usePage } from '@inertiajs/react';
import { Bot, History, RotateCcw, User } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { history } from '@/routes/keys';
import { update } from '@/routes/translations';
import type { ActivityEvent, Translation, TranslationKeyRow } from '@/types';

const ACTION_LABELS: Record<string, string> = {
    'translation.updated': 'changed a translation',
    'translation.state_changed': 'changed a translation’s state',
    'key.created': 'added a key',
};

function text(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return typeof value === 'string' ? value : JSON.stringify(value);
}

type Props = {
    teamSlug: string;
    projectSlug: string;
    baseLocale: string;
    targetLocale: string;
    row: TranslationKeyRow | null;
    onClose: () => void;
};

/**
 * The selected key's details and history, from the audit log. Restoring an older text saves it again as a
 * new change (checked against the current version and audited like any other save).
 */
export default function KeyHistorySheet({
    teamSlug,
    projectSlug,
    baseLocale,
    targetLocale,
    row,
    onClose,
}: Props) {
    const t = useTranslations();
    const { locale: interfaceLocale } = usePage().props;
    const [events, setEvents] = useState<ActivityEvent[] | null>(null);
    const [failed, setFailed] = useState(false);
    const [restoring, setRestoring] = useState<string | null>(null);
    const current: Record<string, Translation | null> = {
        [baseLocale]: row?.base ?? null,
        [targetLocale]: row?.target ?? null,
    };

    // Reload after every save of this key, so a restore shows up in the list.
    const versions = `${row?.base?.version}-${row?.target?.version}`;

    useEffect(() => {
        if (!row) {
            return;
        }

        const controller = new AbortController();

        fetch(history.url([teamSlug, projectSlug, row.id]), {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                return response.json();
            })
            .then((body: { events: ActivityEvent[] }) => {
                setEvents(body.events);
                setFailed(false);
            })
            .catch((error: unknown) => {
                if (!controller.signal.aborted) {
                    console.error(error);
                    setFailed(true);
                }
            });

        return () => controller.abort();
    }, [teamSlug, projectSlug, row?.id, versions]); // eslint-disable-line react-hooks/exhaustive-deps

    const restore = (event: ActivityEvent, value: string) => {
        const locale = event.subject.locale!;
        setRestoring(event.id);
        router.put(
            update.url([teamSlug, projectSlug, row!.id, locale]),
            { value, version: current[locale]?.version ?? null },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => toast.success(t('Text restored.')),
                onError: (errors) =>
                    toast.error(
                        errors.version ??
                            errors.value ??
                            t('Could not restore the text.'),
                    ),
                onFinish: () => setRestoring(null),
            },
        );
    };

    return (
        <Sheet
            open={row !== null}
            onOpenChange={(open) => {
                if (!open) {
                    setEvents(null);
                    onClose();
                }
            }}
        >
            <SheetContent className="w-full gap-0 overflow-y-auto sm:max-w-lg">
                {row && (
                    <>
                        <SheetHeader className="border-b">
                            <SheetTitle className="font-mono text-[14px] break-all">
                                <span className="text-muted-foreground">
                                    {row.namespace}:
                                </span>
                                {row.key}
                            </SheetTitle>
                            <SheetDescription>
                                {row.description ??
                                    t('No description for translators.')}
                            </SheetDescription>
                        </SheetHeader>

                        <dl className="grid gap-3 border-b p-4 text-sm">
                            {[baseLocale, targetLocale].map((locale) => (
                                <div key={locale}>
                                    <dt className="font-mono text-xs text-muted-foreground">
                                        {locale}
                                    </dt>
                                    <dd
                                        className="mt-0.5 break-words"
                                        lang={locale}
                                    >
                                        {current[locale]?.value ?? (
                                            <span className="text-muted-foreground">
                                                {t('missing')}
                                            </span>
                                        )}
                                    </dd>
                                </div>
                            ))}
                        </dl>

                        <section className="p-4">
                            <h3 className="mb-3 flex items-center gap-2 text-sm font-medium">
                                <History className="size-4" />
                                {t('History')}
                            </h3>

                            {failed ? (
                                <p className="text-sm text-destructive">
                                    {t(
                                        'Could not load the history. Try again.',
                                    )}
                                </p>
                            ) : events === null ? (
                                <Spinner />
                            ) : events.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('No changes recorded yet.')}
                                </p>
                            ) : (
                                <ol className="space-y-3">
                                    {events.map((event) => {
                                        const locale = event.subject.locale;
                                        const after =
                                            event.changes.value?.after;
                                        const canRestore =
                                            event.action ===
                                                'translation.updated' &&
                                            typeof after === 'string' &&
                                            locale !== null &&
                                            locale in current &&
                                            current[locale]?.value !== after;
                                        const Icon =
                                            event.actor.type === 'user'
                                                ? User
                                                : event.actor.type ===
                                                    'api_token'
                                                  ? Bot
                                                  : History;

                                        return (
                                            <li
                                                key={event.id}
                                                className="rounded-lg border px-3 py-2.5 text-sm"
                                            >
                                                <div className="flex flex-wrap items-center gap-x-1.5 gap-y-1 text-xs">
                                                    <Icon className="size-3.5 text-muted-foreground" />
                                                    <span className="font-medium">
                                                        {event.actor.display}
                                                    </span>
                                                    <span className="text-muted-foreground">
                                                        {t(
                                                            ACTION_LABELS[
                                                                event.action
                                                            ] ?? event.action,
                                                        )}
                                                    </span>
                                                    {locale && (
                                                        <Badge
                                                            variant="secondary"
                                                            className="font-mono"
                                                        >
                                                            {locale}
                                                        </Badge>
                                                    )}
                                                    <time
                                                        dateTime={
                                                            event.occurred_at
                                                        }
                                                        className="ml-auto text-muted-foreground tabular-nums"
                                                    >
                                                        {new Date(
                                                            event.occurred_at,
                                                        ).toLocaleString(
                                                            interfaceLocale,
                                                            {
                                                                dateStyle:
                                                                    'short',
                                                                timeStyle:
                                                                    'short',
                                                            },
                                                        )}
                                                    </time>
                                                </div>
                                                {Object.entries(
                                                    event.changes,
                                                ).map(([field, change]) => (
                                                    <p
                                                        key={field}
                                                        className="mt-1.5 break-words"
                                                    >
                                                        {field !== 'value' && (
                                                            <span className="mr-1 font-mono text-xs text-muted-foreground">
                                                                {field}
                                                            </span>
                                                        )}
                                                        {change.before !==
                                                            null &&
                                                            change.before !==
                                                                undefined && (
                                                                <>
                                                                    <span className="text-muted-foreground line-through">
                                                                        {text(
                                                                            change.before,
                                                                        )}
                                                                    </span>
                                                                    {' → '}
                                                                </>
                                                            )}
                                                        <span>
                                                            {text(change.after)}
                                                        </span>
                                                    </p>
                                                ))}
                                                {canRestore && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        className="mt-2 h-7"
                                                        disabled={
                                                            restoring !== null
                                                        }
                                                        onClick={() =>
                                                            restore(
                                                                event,
                                                                after,
                                                            )
                                                        }
                                                    >
                                                        <RotateCcw />
                                                        {t('Restore this text')}
                                                    </Button>
                                                )}
                                            </li>
                                        );
                                    })}
                                </ol>
                            )}
                        </section>
                    </>
                )}
            </SheetContent>
        </Sheet>
    );
}
