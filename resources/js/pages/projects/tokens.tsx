import { Form, Head, router, usePage } from '@inertiajs/react';
import { Check, Copy, KeyRound, Plus } from 'lucide-react';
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
import { index, show, tokens as tokensPage } from '@/routes/projects';
import { destroy, store } from '@/routes/tokens';
import type { ApiTokenRow, Project } from '@/types';

type Props = {
    project: Project;
    tokens: ApiTokenRow[];
    scopes: string[];
};

const SCOPE_HINTS: Record<string, string> = {
    'translations:read': 'Read keys and translations; export files.',
    'translations:write': 'Create keys, change translations, import files.',
    'keys:delete': 'Delete and restore keys. Leave it off for CI tokens.',
    'audit:read': 'Read the project’s audit log.',
    'screenshots:write':
        'Attach screenshots to keys, for the JS SDK in development only.',
};

export default function ProjectTokens({ project, tokens, scopes }: Props) {
    const t = useTranslations();
    const page = usePage();
    const teamSlug = page.props.currentTeam!.slug;
    const [newToken, setNewToken] = useState<string | null>(null);
    const [copied, copy] = useClipboard();

    // The plain token arrives once, as flashed data, and is never sent again.
    useEffect(
        () =>
            router.on('flash', (event) => {
                const token = (event as CustomEvent).detail?.flash?.newToken;

                if (typeof token === 'string') {
                    setNewToken(token);
                }
            }),
        [],
    );

    return (
        <>
            <Head title={t('API tokens')} />

            <div className="mx-auto w-full max-w-[1080px] px-5 py-8 lg:px-10 lg:py-12">
                <header className="space-y-1.5">
                    <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                        {project.slug}
                    </p>
                    <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em] lg:text-[34px] lg:leading-[40px]">
                        {t('API tokens')}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Tokens let build pipelines, CLIs, apps, and agents use the API for this project only.',
                        )}
                    </p>
                </header>

                <div className="mt-10 max-w-2xl space-y-12">
                    {newToken && (
                        <div
                            role="status"
                            className="space-y-3 rounded-xl border border-brand/40 bg-brand/5 p-4"
                        >
                            <p className="text-sm font-medium">
                                {t(
                                    'Copy this token now. It will not be shown again.',
                                )}
                            </p>
                            <div className="flex gap-2">
                                <Input
                                    readOnly
                                    value={newToken}
                                    className="font-mono text-xs"
                                    onFocus={(event) => event.target.select()}
                                />
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => copy(newToken)}
                                >
                                    {copied === newToken ? <Check /> : <Copy />}
                                    {copied === newToken
                                        ? t('Copied')
                                        : t('Copy')}
                                </Button>
                            </div>
                        </div>
                    )}

                    <section className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('New token')}
                            description={t(
                                'Give each token only the scopes it needs. An app that only reads strings needs translations:read.',
                            )}
                        />
                        <Form
                            {...store.form([teamSlug, project.slug])}
                            resetOnSuccess
                            options={{ preserveScroll: true }}
                            className="space-y-5"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="name">
                                            {t('Name')}
                                        </Label>
                                        <Input
                                            id="name"
                                            name="name"
                                            required
                                            maxLength={100}
                                            placeholder="GitHub Actions"
                                        />
                                        <InputError message={errors.name} />
                                    </div>

                                    <fieldset className="grid gap-3">
                                        <legend className="mb-3 text-sm font-medium">
                                            {t('Scopes')}
                                        </legend>
                                        {scopes.map((scope) => (
                                            <label
                                                key={scope}
                                                className="flex items-start gap-3 text-sm"
                                            >
                                                <Checkbox
                                                    name="scopes[]"
                                                    value={scope}
                                                    defaultChecked={
                                                        scope ===
                                                        'translations:read'
                                                    }
                                                    className="mt-0.5"
                                                />
                                                <span>
                                                    <span className="font-mono text-xs">
                                                        {scope}
                                                    </span>
                                                    <span className="block text-muted-foreground">
                                                        {t(
                                                            SCOPE_HINTS[
                                                                scope
                                                            ] ?? '',
                                                        )}
                                                    </span>
                                                </span>
                                            </label>
                                        ))}
                                        <InputError message={errors.scopes} />
                                    </fieldset>

                                    <Button disabled={processing}>
                                        {processing ? <Spinner /> : <Plus />}
                                        {t('Create token')}
                                    </Button>
                                </>
                            )}
                        </Form>
                    </section>

                    <section className="space-y-4 border-t border-border/70 pt-12">
                        <Heading variant="small" title={t('Active tokens')} />
                        {tokens.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('No tokens yet.')}
                            </p>
                        ) : (
                            <ul className="divide-y rounded-xl border bg-card">
                                {tokens.map((token) => (
                                    <li
                                        key={token.id}
                                        className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm"
                                    >
                                        <div className="space-y-1">
                                            <p className="flex items-center gap-2 font-medium">
                                                <KeyRound className="size-4 text-muted-foreground" />
                                                {token.name}
                                                <span className="font-mono text-xs text-muted-foreground">
                                                    {token.prefix}…
                                                </span>
                                            </p>
                                            <p className="font-mono text-xs text-muted-foreground">
                                                {token.scopes.join(' · ')}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {token.last_used_at
                                                    ? t('Last used :date', {
                                                          date: new Date(
                                                              token.last_used_at,
                                                          ).toLocaleString(
                                                              page.props.locale,
                                                          ),
                                                      })
                                                    : t('Never used')}
                                            </p>
                                        </div>
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => {
                                                if (
                                                    confirm(
                                                        t(
                                                            'Revoke :name? Anything using it stops working at once.',
                                                            {
                                                                name: token.name,
                                                            },
                                                        ),
                                                    )
                                                ) {
                                                    router.delete(
                                                        destroy([
                                                            teamSlug,
                                                            project.slug,
                                                            token.id,
                                                        ]),
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    );
                                                }
                                            }}
                                        >
                                            {t('Revoke')}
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

ProjectTokens.layout = (props: {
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
            title: 'API tokens',
            href: props.currentTeam
                ? tokensPage([props.currentTeam.slug, props.project.slug])
                : '/',
        },
    ],
});
