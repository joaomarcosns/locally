import { Form, Head, router, usePage } from '@inertiajs/react';
import { Check, Copy, Hash, Plus, Webhook } from 'lucide-react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTranslations } from '@/hooks/use-translations';
import { index, show, webhooks as webhooksPage } from '@/routes/projects';
import { destroy, store } from '@/routes/webhooks';
import type { Project } from '@/types';

type Delivery = {
    id: string;
    action: string;
    attempt: number;
    succeeded: boolean;
    response_status: number | null;
    error: string | null;
    duration_ms: number;
    attempted_at: string;
};

type WebhookRow = {
    id: string;
    type: 'generic' | 'slack';
    url: string | null;
    channel: string | null;
    label: string;
    events: string[];
    deliveries: Delivery[];
};

type Props = {
    project: Project;
    webhooks: WebhookRow[];
    events: string[];
};

const EVENT_HINTS: Record<string, string> = {
    translation: 'A text is saved, reviewed, or approved.',
    key: 'A key is added, changed, deleted, or restored.',
    import: 'An import finishes.',
    project: 'Project settings or languages change.',
};

function EventsFieldset({
    events,
    error,
}: {
    events: string[];
    error?: string;
}) {
    const t = useTranslations();

    return (
        <fieldset className="grid gap-3">
            <legend className="mb-3 text-sm font-medium">{t('Events')}</legend>
            {events.map((name) => (
                <label key={name} className="flex items-start gap-3 text-sm">
                    <Checkbox
                        name="events[]"
                        value={name}
                        defaultChecked={name === 'translation'}
                        className="mt-0.5"
                    />
                    <span>
                        <span className="font-mono text-xs">{name}.*</span>
                        <span className="block text-muted-foreground">
                            {t(EVENT_HINTS[name] ?? '')}
                        </span>
                    </span>
                </label>
            ))}
            <InputError message={error} />
        </fieldset>
    );
}

export default function ProjectWebhooks({ project, webhooks, events }: Props) {
    const t = useTranslations();
    const { currentTeam, locale } = usePage().props;
    const teamSlug = currentTeam!.slug;
    const [newSecret, setNewSecret] = useState<string | null>(null);
    const [copied, copy] = useClipboard();

    // The signing secret arrives once, as flashed data.
    useEffect(
        () =>
            router.on('flash', (event) => {
                const secret = (event as CustomEvent).detail?.flash?.newSecret;

                if (typeof secret === 'string') {
                    setNewSecret(secret);
                }
            }),
        [],
    );

    return (
        <>
            <Head title={t('Webhooks')} />

            <div className="mx-auto w-full max-w-[1080px] px-5 py-8 lg:px-10 lg:py-12">
                <header className="space-y-1.5">
                    <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                        {project.slug}
                    </p>
                    <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em] lg:text-[34px] lg:leading-[40px]">
                        {t('Webhooks')}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Locally sends a signed POST to each address when something changes in this project.',
                        )}
                    </p>
                </header>

                <div className="mt-10 max-w-2xl space-y-12">
                    {newSecret && (
                        <div
                            role="status"
                            className="space-y-3 rounded-xl border border-brand/40 bg-brand/5 p-4"
                        >
                            <p className="text-sm font-medium">
                                {t(
                                    'Copy this signing secret now. It will not be shown again.',
                                )}
                            </p>
                            <div className="flex gap-2">
                                <Input
                                    readOnly
                                    value={newSecret}
                                    className="font-mono text-xs"
                                    onFocus={(event) => event.target.select()}
                                />
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => copy(newSecret)}
                                >
                                    {copied === newSecret ? (
                                        <Check />
                                    ) : (
                                        <Copy />
                                    )}
                                    {copied === newSecret
                                        ? t('Copied')
                                        : t('Copy')}
                                </Button>
                            </div>
                        </div>
                    )}

                    <section className="space-y-6">
                        <Heading variant="small" title={t('New webhook')} />
                        <Form
                            {...store.form([teamSlug, project.slug])}
                            resetOnSuccess
                            options={{ preserveScroll: true }}
                            className="space-y-5"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="url">
                                            {t('Address')}
                                        </Label>
                                        <Input
                                            id="url"
                                            name="url"
                                            type="url"
                                            required
                                            placeholder="https://example.com/hooks/locally"
                                        />
                                        <InputError message={errors.url} />
                                    </div>
                                    <EventsFieldset
                                        events={events}
                                        error={errors.events}
                                    />
                                    <Button disabled={processing}>
                                        {processing ? <Spinner /> : <Plus />}
                                        {t('Add webhook')}
                                    </Button>
                                </>
                            )}
                        </Form>
                    </section>

                    <section className="space-y-6 border-t border-border/70 pt-12">
                        <Heading
                            variant="small"
                            title="Slack channel"
                            description="Post a message with a link to the key or the review queue. Create an incoming webhook for the channel in Slack and paste its address here."
                        />
                        <Form
                            {...store.form([teamSlug, project.slug])}
                            resetOnSuccess
                            options={{ preserveScroll: true }}
                            className="space-y-5"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="type"
                                        value="slack"
                                    />
                                    <div className="grid gap-2">
                                        <Label htmlFor="channel">
                                            {t('Channel')}
                                        </Label>
                                        <Input
                                            id="channel"
                                            name="channel"
                                            required
                                            placeholder="#translations"
                                        />
                                        <InputError message={errors.channel} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="slack_url">
                                            {t('Incoming webhook address')}
                                        </Label>
                                        <Input
                                            id="slack_url"
                                            name="slack_url"
                                            type="password"
                                            autoComplete="off"
                                            required
                                            placeholder="https://hooks.slack.com/services/…"
                                        />
                                        <InputError
                                            message={errors.slack_url}
                                        />
                                    </div>
                                    <EventsFieldset
                                        events={events}
                                        error={errors.events}
                                    />
                                    <Button disabled={processing}>
                                        {processing ? <Spinner /> : <Plus />}
                                        {t('Connect Slack')}
                                    </Button>
                                </>
                            )}
                        </Form>
                    </section>

                    <section className="space-y-4 border-t border-border/70 pt-12">
                        <Heading variant="small" title={t('Webhooks')} />
                        {webhooks.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('No webhooks yet.')}
                            </p>
                        ) : (
                            <ul className="divide-y rounded-xl border bg-card">
                                {webhooks.map((webhook) => (
                                    <li
                                        key={webhook.id}
                                        className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm"
                                    >
                                        <div className="min-w-0 space-y-1">
                                            <p className="flex items-center gap-2 font-medium break-all">
                                                {webhook.type === 'slack' ? (
                                                    <Hash className="size-4 shrink-0 text-muted-foreground" />
                                                ) : (
                                                    <Webhook className="size-4 shrink-0 text-muted-foreground" />
                                                )}
                                                {webhook.label}
                                            </p>
                                            <p className="font-mono text-xs text-muted-foreground">
                                                {webhook.events
                                                    .map((name) => `${name}.*`)
                                                    .join(' · ')}
                                            </p>
                                            <details className="text-xs">
                                                <summary className="cursor-pointer text-muted-foreground">
                                                    {t('Recent deliveries')} (
                                                    {webhook.deliveries.length})
                                                </summary>
                                                {webhook.deliveries.length ===
                                                0 ? (
                                                    <p className="mt-2 text-muted-foreground">
                                                        {t('Nothing sent yet.')}
                                                    </p>
                                                ) : (
                                                    <ul className="mt-2 space-y-1 font-mono">
                                                        {webhook.deliveries.map(
                                                            (delivery) => (
                                                                <li
                                                                    key={
                                                                        delivery.id
                                                                    }
                                                                    className="flex flex-wrap gap-x-3"
                                                                >
                                                                    <span
                                                                        className={
                                                                            delivery.succeeded
                                                                                ? 'text-approved'
                                                                                : 'text-destructive'
                                                                        }
                                                                    >
                                                                        {delivery.succeeded
                                                                            ? (delivery.response_status ??
                                                                              'OK')
                                                                            : (delivery.error ??
                                                                              t(
                                                                                  'Failed',
                                                                              ))}
                                                                    </span>
                                                                    <span>
                                                                        {
                                                                            delivery.action
                                                                        }
                                                                    </span>
                                                                    <span className="text-muted-foreground">
                                                                        {t(
                                                                            'try :n',
                                                                            {
                                                                                n: delivery.attempt,
                                                                            },
                                                                        )}{' '}
                                                                        ·{' '}
                                                                        {
                                                                            delivery.duration_ms
                                                                        }{' '}
                                                                        ms ·{' '}
                                                                        {new Date(
                                                                            delivery.attempted_at,
                                                                        ).toLocaleString(
                                                                            locale,
                                                                        )}
                                                                    </span>
                                                                </li>
                                                            ),
                                                        )}
                                                    </ul>
                                                )}
                                            </details>
                                        </div>
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => {
                                                if (
                                                    confirm(
                                                        t(
                                                            'Delete the webhook for :url?',
                                                            {
                                                                url: webhook.label,
                                                            },
                                                        ),
                                                    )
                                                ) {
                                                    router.delete(
                                                        destroy([
                                                            teamSlug,
                                                            project.slug,
                                                            webhook.id,
                                                        ]),
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    );
                                                }
                                            }}
                                        >
                                            {t('Delete')}
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                </div>
            </div>
        </>
    );
}

ProjectWebhooks.layout = (props: {
    currentTeam?: { slug: string } | null;
    project: Project;
}) => ({
    breadcrumbs: [
        {
            title: 'Projects',
            href: props.currentTeam ? index(props.currentTeam.slug) : '/',
        },
        {
            title: props.project.name,
            href: props.currentTeam
                ? show([props.currentTeam.slug, props.project.slug])
                : '/',
        },
        {
            title: 'Webhooks',
            href: props.currentTeam
                ? webhooksPage([props.currentTeam.slug, props.project.slug])
                : '/',
        },
    ],
});
