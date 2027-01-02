import { Form, router, usePage } from '@inertiajs/react';
import { Bot, History, RotateCcw, User } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import InputError from '@/components/input-error';
import KeyComments from '@/components/key-comments';
import KeyContext from '@/components/key-context';
import KeyScreenshots from '@/components/key-screenshots';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import {
    LENGTH_PLATFORM_NAMES,
    LENGTH_PLATFORMS,
} from '@/lib/length-platforms';
import { history, update as updateKey } from '@/routes/keys';
import { update } from '@/routes/translations';
import type { ActivityEvent, Translation, TranslationKeyRow } from '@/types';

const ACTION_LABELS: Record<string, string> = {
    'translation.updated': 'changed a translation',
    'translation.state_changed': 'changed a translation’s state',
    'key.created': 'added a key',
    'key.updated': 'changed a key',
    'key.deleted': 'deleted a key',
    'key.restored': 'restored a key',
    'key.merged': 'merged a key into main',
    'key.screenshot_added': 'added a screenshot',
    'key.screenshot_removed': 'removed a screenshot',
    'key.comment_added': 'commented on a key',
    'key.comment_removed': 'removed a comment',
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
    canEdit: boolean;
    canEditLocale: (locale: string) => boolean;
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
    canEdit,
    canEditLocale,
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
    const versions = `${row?.version}-${row?.base?.version}-${row?.target?.version}`;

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
                                {row.max_length !== null &&
                                    ` · ${t('Max :count characters', { count: String(row.max_length) })}`}
                            </SheetDescription>
                        </SheetHeader>

                        {canEdit && (
                            <Form
                                key={row.version}
                                {...updateKey.form([
                                    teamSlug,
                                    projectSlug,
                                    row.id,
                                ])}
                                options={{
                                    preserveScroll: true,
                                    preserveState: true,
                                }}
                                transform={(data) => ({
                                    ...data,
                                    tags: String(data.tags ?? '')
                                        .split(',')
                                        .map((tag) => tag.trim().toLowerCase())
                                        .filter(Boolean),
                                })}
                                className="grid gap-3 border-b p-4"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <input
                                            type="hidden"
                                            name="version"
                                            value={row.version}
                                        />
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="key-description">
                                                {t(
                                                    'Description for translators',
                                                )}
                                            </Label>
                                            <textarea
                                                id="key-description"
                                                name="description"
                                                rows={2}
                                                maxLength={1000}
                                                defaultValue={
                                                    row.description ?? ''
                                                }
                                                className="w-full rounded-md border bg-card px-3 py-2 text-sm"
                                            />
                                            <InputError
                                                message={errors.description}
                                            />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="key-tags">
                                                {t('Tags')}
                                            </Label>
                                            <Input
                                                id="key-tags"
                                                name="tags"
                                                defaultValue={row.tags.join(
                                                    ', ',
                                                )}
                                                placeholder="mobile, checkout"
                                            />
                                            <p className="text-xs text-muted-foreground">
                                                {t(
                                                    'Separate tags with commas. Lowercase letters, numbers, - and _.',
                                                )}
                                            </p>
                                            <InputError
                                                message={
                                                    errors.tags ??
                                                    Object.entries(errors).find(
                                                        ([field]) =>
                                                            field.startsWith(
                                                                'tags.',
                                                            ),
                                                    )?.[1]
                                                }
                                            />
                                        </div>
                                        <fieldset className="grid gap-1.5">
                                            <legend className="mb-1.5 text-sm font-medium">
                                                {t('Limits by platform')}
                                            </legend>
                                            <div className="flex gap-3">
                                                {LENGTH_PLATFORMS.map(
                                                    (platform) => (
                                                        <div
                                                            key={platform}
                                                            className="grid gap-1"
                                                        >
                                                            <Label
                                                                htmlFor={`key-limit-${platform}`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                {
                                                                    LENGTH_PLATFORM_NAMES[
                                                                        platform
                                                                    ]
                                                                }
                                                            </Label>
                                                            <Input
                                                                id={`key-limit-${platform}`}
                                                                name={`length_limits[${platform}]`}
                                                                type="number"
                                                                min={1}
                                                                max={10000}
                                                                defaultValue={
                                                                    row
                                                                        .length_limits[
                                                                        platform
                                                                    ] ?? ''
                                                                }
                                                                placeholder={t(
                                                                    'Max length',
                                                                )}
                                                                className="w-28"
                                                            />
                                                        </div>
                                                    ),
                                                )}
                                            </div>
                                            <p className="text-xs text-muted-foreground">
                                                {t(
                                                    'A platform left empty uses the max length.',
                                                )}
                                            </p>
                                            <InputError
                                                message={
                                                    Object.entries(errors).find(
                                                        ([field]) =>
                                                            field.startsWith(
                                                                'length_limits',
                                                            ),
                                                    )?.[1]
                                                }
                                            />
                                        </fieldset>
                                        <div className="flex items-end gap-3">
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="key-max-length">
                                                    {t('Max length')}
                                                </Label>
                                                <Input
                                                    id="key-max-length"
                                                    name="max_length"
                                                    type="number"
                                                    min={1}
                                                    max={10000}
                                                    defaultValue={
                                                        row.max_length ?? ''
                                                    }
                                                    placeholder={t('No limit')}
                                                    className="w-32"
                                                />
                                            </div>
                                            <Button
                                                variant="outline"
                                                disabled={processing}
                                            >
                                                {processing && <Spinner />}
                                                {t('Save key')}
                                            </Button>
                                        </div>
                                        <InputError
                                            message={
                                                errors.max_length ??
                                                errors.version
                                            }
                                        />
                                    </>
                                )}
                            </Form>
                        )}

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

                        <KeyScreenshots
                            key={row.id}
                            teamSlug={teamSlug}
                            projectSlug={projectSlug}
                            keyId={row.id}
                            canEdit={canEdit}
                        />

                        <KeyComments
                            key={row.id}
                            teamSlug={teamSlug}
                            projectSlug={projectSlug}
                            keyId={row.id}
                        />

                        {targetLocale !== baseLocale && (
                            <KeyContext
                                teamSlug={teamSlug}
                                projectSlug={projectSlug}
                                row={row}
                                locale={targetLocale}
                                canEdit={canEditLocale(targetLocale)}
                            />
                        )}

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
                                            canEditLocale(locale) &&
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
