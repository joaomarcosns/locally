import { Form, Head, Link, usePage } from '@inertiajs/react';
import { KeyRound, Webhook as WebhookIcon } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import LocalePicker from '@/components/locale-picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { localeName } from '@/lib/locales';
import DeliverySection, { type Release } from '@/components/delivery-section';
import GitHubSection, {
    type GitHubSettings,
} from '@/components/github-section';
import {
    fallbacks,
    index,
    localeAccess,
    settings,
    tokens,
    update,
    webhooks,
} from '@/routes/projects';
import type { Project } from '@/types';

type Member = { id: string; name: string; locales: string[] | null };

type Props = {
    project: Project;
    canUpdate: boolean;
    members: Member[];
    deliveryUrl: string | null;
    releases: Release[];
    github: GitHubSettings | null;
};

export default function ProjectSettings({
    project,
    canUpdate,
    members,
    deliveryUrl,
    releases,
    github,
}: Props) {
    const t = useTranslations();
    const { currentTeam, locale } = usePage().props;
    const teamSlug = currentTeam!.slug;
    const [locales, setLocales] = useState(project.locales);
    const [base, setBase] = useState(project.base_locale);
    const targets = project.locales.filter(
        (tag) => tag !== project.base_locale,
    );

    return (
        <>
            <Head title={t(':project settings', { project: project.name })} />

            <div className="mx-auto w-full max-w-[1080px] px-5 py-8 lg:px-10 lg:py-12">
                <header className="space-y-1.5">
                    <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                        {project.slug}
                    </p>
                    <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em] lg:text-[34px] lg:leading-[40px]">
                        {project.name}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {canUpdate
                            ? t(
                                  'Name, languages, and review rules for this project.',
                              )
                            : t(
                                  'Only team owners and admins can change these settings.',
                              )}
                    </p>
                </header>

                <Form
                    {...update.form([teamSlug, project.slug])}
                    // The key resets local state when the saved project comes back with a new version.
                    key={project.version}
                    options={{ preserveScroll: true }}
                    className="mt-10 max-w-2xl space-y-12 [&>section+section]:border-t [&>section+section]:border-border/70 [&>section+section]:pt-12"
                >
                    {({ errors, processing }) => (
                        <>
                            <input
                                type="hidden"
                                name="version"
                                value={project.version}
                            />

                            {errors.version && (
                                <div
                                    role="alert"
                                    className="rounded-lg border border-destructive/30 bg-destructive/10 px-3.5 py-3 text-sm"
                                >
                                    {errors.version}
                                </div>
                            )}

                            <section className="space-y-6">
                                <Heading variant="small" title="General" />
                                <div className="grid gap-2">
                                    <Label htmlFor="name">{t('Name')}</Label>
                                    <Input
                                        id="name"
                                        name="name"
                                        defaultValue={project.name}
                                        disabled={!canUpdate}
                                        required
                                    />
                                    <InputError message={errors.name} />
                                </div>
                            </section>

                            <section className="space-y-6">
                                <Heading
                                    variant="small"
                                    title="Languages"
                                    description="Removing a language hides it from the editor and exports. Its translations are kept."
                                />
                                <div className="grid gap-2">
                                    <Label htmlFor="base_locale">
                                        {t('Base language')}
                                    </Label>
                                    <select
                                        id="base_locale"
                                        name="base_locale"
                                        value={base}
                                        disabled={!canUpdate}
                                        onChange={(event) =>
                                            setBase(event.target.value)
                                        }
                                        className="h-9 max-w-xs rounded-md border bg-card px-3 text-sm disabled:opacity-60"
                                    >
                                        {locales.map((tag) => (
                                            <option key={tag} value={tag}>
                                                {localeName(tag, locale)} ({tag}
                                                )
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={errors.base_locale} />
                                </div>
                                <div className="grid gap-2">
                                    <Label>{t('Project languages')}</Label>
                                    <LocalePicker
                                        name="locales"
                                        value={locales}
                                        onChange={setLocales}
                                        locked={base}
                                        disabled={!canUpdate}
                                    />
                                    <InputError
                                        message={
                                            errors.locales ??
                                            Object.entries(errors).find(
                                                ([field]) =>
                                                    field.startsWith(
                                                        'locales.',
                                                    ),
                                            )?.[1]
                                        }
                                    />
                                </div>
                            </section>

                            <section className="space-y-6">
                                <Heading
                                    variant="small"
                                    title="Review"
                                    description="Owners and admins approve translations before apps can download them."
                                />
                                <label className="flex items-start gap-3">
                                    <input
                                        type="hidden"
                                        name="require_review"
                                        value="0"
                                    />
                                    <Checkbox
                                        name="require_review"
                                        value="1"
                                        defaultChecked={project.require_review}
                                        disabled={!canUpdate}
                                        className="mt-0.5"
                                    />
                                    <span className="grid gap-1">
                                        <span className="text-sm font-medium">
                                            {t('Require review')}
                                        </span>
                                        <span className="text-sm text-muted-foreground">
                                            {t(
                                                'When off, translations are available to apps as soon as they are saved.',
                                            )}
                                        </span>
                                    </span>
                                </label>
                            </section>

                            {canUpdate && (
                                <section>
                                    <Button type="submit" disabled={processing}>
                                        {processing && <Spinner />}
                                        {t('Save')}
                                    </Button>
                                </section>
                            )}
                        </>
                    )}
                </Form>

                {canUpdate && targets.length > 1 && (
                    <section className="mt-12 max-w-2xl space-y-6 border-t border-border/70 pt-12">
                        <Heading
                            variant="small"
                            title={t('Fallback languages')}
                            description={t(
                                'Where a language has no approved text, exports and apps use its fallback, then the base language. Nothing is copied.',
                            )}
                        />
                        <Form
                            {...fallbacks.form([teamSlug, project.slug])}
                            key={`fallbacks-${project.version}`}
                            options={{ preserveScroll: true }}
                            className="grid gap-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="version"
                                        value={project.version}
                                    />
                                    {targets.map((tag) => (
                                        <div
                                            key={tag}
                                            className="grid gap-2 sm:grid-cols-[12rem_1fr] sm:items-center"
                                        >
                                            <Label htmlFor={`fallback-${tag}`}>
                                                {localeName(tag, locale)} ({tag}
                                                )
                                            </Label>
                                            <select
                                                id={`fallback-${tag}`}
                                                name={`fallbacks[${tag}]`}
                                                defaultValue={
                                                    project.fallback_locales[
                                                        tag
                                                    ] ?? ''
                                                }
                                                className="h-9 max-w-xs rounded-md border bg-card px-3 text-sm"
                                            >
                                                <option value="">
                                                    {t(
                                                        'Base language (:locale)',
                                                        {
                                                            locale: project.base_locale,
                                                        },
                                                    )}
                                                </option>
                                                {targets
                                                    .filter(
                                                        (other) =>
                                                            other !== tag,
                                                    )
                                                    .map((other) => (
                                                        <option
                                                            key={other}
                                                            value={other}
                                                        >
                                                            {localeName(
                                                                other,
                                                                locale,
                                                            )}{' '}
                                                            ({other})
                                                        </option>
                                                    ))}
                                            </select>
                                        </div>
                                    ))}
                                    <InputError
                                        message={
                                            errors.fallbacks ?? errors.version
                                        }
                                    />
                                    <div>
                                        <Button
                                            variant="outline"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('Save fallbacks')}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    </section>
                )}

                {canUpdate && (
                    <DeliverySection
                        teamSlug={teamSlug}
                        project={project}
                        url={deliveryUrl}
                        releases={releases}
                    />
                )}

                {github && (
                    <GitHubSection
                        teamSlug={teamSlug}
                        project={project}
                        github={github}
                    />
                )}

                {canUpdate && members.length > 0 && (
                    <section className="mt-12 max-w-2xl space-y-6 border-t border-border/70 pt-12">
                        <Heading
                            variant="small"
                            title={t('Language access')}
                            description={t(
                                'Limit a member to some languages. Owners and admins always edit every language.',
                            )}
                        />
                        <ul className="divide-y rounded-xl border bg-card">
                            {members.map((member) => (
                                <li key={member.id} className="p-4">
                                    <Form
                                        {...localeAccess.form([
                                            teamSlug,
                                            project.slug,
                                            member.id,
                                        ])}
                                        key={`${member.id}-${project.version}`}
                                        options={{ preserveScroll: true }}
                                        className="grid gap-3"
                                    >
                                        {({ errors, processing }) => (
                                            <>
                                                <input
                                                    type="hidden"
                                                    name="version"
                                                    value={project.version}
                                                />
                                                <div className="flex flex-wrap items-center justify-between gap-3">
                                                    <p className="font-medium">
                                                        {member.name}
                                                    </p>
                                                    <label className="flex items-center gap-2 text-sm">
                                                        <Checkbox
                                                            name="all"
                                                            value="1"
                                                            defaultChecked={
                                                                member.locales ===
                                                                null
                                                            }
                                                        />
                                                        {t('All languages')}
                                                    </label>
                                                </div>
                                                <div className="flex flex-wrap gap-x-4 gap-y-2">
                                                    {project.locales.map(
                                                        (tag) => (
                                                            <label
                                                                key={tag}
                                                                className="flex items-center gap-2 text-sm"
                                                            >
                                                                <Checkbox
                                                                    name="locales[]"
                                                                    value={tag}
                                                                    defaultChecked={
                                                                        member.locales?.includes(
                                                                            tag,
                                                                        ) ??
                                                                        false
                                                                    }
                                                                />
                                                                <span className="font-mono text-xs">
                                                                    {tag}
                                                                </span>
                                                            </label>
                                                        ),
                                                    )}
                                                </div>
                                                <InputError
                                                    message={
                                                        errors.locales ??
                                                        errors.version
                                                    }
                                                />
                                                <div>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={processing}
                                                    >
                                                        {processing && (
                                                            <Spinner />
                                                        )}
                                                        {t('Save access')}
                                                    </Button>
                                                </div>
                                            </>
                                        )}
                                    </Form>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {canUpdate && (
                    <section className="mt-12 max-w-2xl space-y-6 border-t border-border/70 pt-12">
                        <Heading
                            variant="small"
                            title={t('API access')}
                            description={t(
                                'Create tokens for build pipelines, CLIs, apps, and agents that use the API.',
                            )}
                        />
                        <div className="flex flex-wrap gap-2">
                            <Button variant="outline" asChild>
                                <Link href={tokens([teamSlug, project.slug])}>
                                    <KeyRound />
                                    {t('API tokens')}
                                </Link>
                            </Button>
                            <Button variant="outline" asChild>
                                <Link href={webhooks([teamSlug, project.slug])}>
                                    <WebhookIcon />
                                    {t('Webhooks')}
                                </Link>
                            </Button>
                        </div>
                    </section>
                )}
            </div>
        </>
    );
}

ProjectSettings.layout = (props: {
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
                ? settings([props.currentTeam.slug, props.project.slug])
                : '/',
        },
    ],
});
