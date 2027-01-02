import { Form, router, usePage } from '@inertiajs/react';
import { ExternalLink, GitPullRequest } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { destroy, store } from '@/routes/github';
import type { Project } from '@/types';

export type GitHubSettings = {
    available: boolean;
    installUrl: string | null;
    formats: string[];
    connection: {
        repository: string;
        base_branch: string;
        head_branch: string;
        path: string;
        format: string;
        status: 'active' | 'revoked';
        pull_request_number: number | null;
        pull_request_url: string | null;
        last_error: string | null;
        last_synced_at: string | null;
    } | null;
};

/**
 * Settings → GitHub: one repository, base branch and file layout. Approved translations go to one pull request
 * that Locally keeps up to date until it is merged.
 */
export default function GitHubSection({
    teamSlug,
    project,
    github,
}: {
    teamSlug: string;
    project: Project;
    github: GitHubSettings;
}) {
    const t = useTranslations();
    const callbackError = usePage().props.errors?.github;
    const [processing, setProcessing] = useState(false);
    const connection = github.connection;

    const disconnect = () =>
        router.delete(destroy.url([teamSlug, project.slug]), {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
        });

    return (
        <section className="mt-12 max-w-2xl space-y-6 border-t border-border/70 pt-12">
            <Heading
                variant="small"
                title={t('GitHub pull requests')}
                description={t(
                    'Approved translations go to one pull request in your repository, updated until it is merged.',
                )}
            />

            <InputError message={callbackError} />

            {!github.available ? (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'This server has no GitHub App configured. See the setup guide to add one.',
                    )}
                </p>
            ) : connection ? (
                <div className="space-y-4 rounded-xl border bg-card p-4">
                    <dl className="grid gap-2 text-sm sm:grid-cols-[10rem_1fr]">
                        <dt className="text-muted-foreground">
                            {t('Repository')}
                        </dt>
                        <dd className="font-mono">{connection.repository}</dd>
                        <dt className="text-muted-foreground">
                            {t('Base branch')}
                        </dt>
                        <dd className="font-mono">{connection.base_branch}</dd>
                        <dt className="text-muted-foreground">
                            {t('File path')}
                        </dt>
                        <dd className="font-mono">
                            {connection.path} ({connection.format})
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('Pull request')}
                        </dt>
                        <dd>
                            {connection.pull_request_url ? (
                                <a
                                    href={connection.pull_request_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex items-center gap-1 underline underline-offset-4"
                                >
                                    #{connection.pull_request_number}
                                    <ExternalLink className="size-3.5" />
                                </a>
                            ) : (
                                t(
                                    'None yet: one opens after the next approval.',
                                )
                            )}
                        </dd>
                    </dl>
                    {connection.status === 'revoked' && (
                        <p
                            role="alert"
                            className="rounded-lg border border-destructive/30 bg-destructive/10 px-3.5 py-3 text-sm"
                        >
                            {t(
                                'The GitHub App no longer reaches this repository. Disconnect, then connect again.',
                            )}
                        </p>
                    )}
                    {connection.status === 'active' &&
                        connection.last_error && (
                            <p className="text-sm text-destructive">
                                {t('Last sync failed: :error', {
                                    error: connection.last_error,
                                })}
                            </p>
                        )}
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={processing}
                        onClick={disconnect}
                    >
                        {processing && <Spinner />}
                        {t('Disconnect')}
                    </Button>
                </div>
            ) : (
                <Form
                    {...store.form([teamSlug, project.slug])}
                    options={{ preserveScroll: true }}
                    className="grid gap-4"
                >
                    {({ errors, processing: connecting }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="github-repository">
                                    {t('Repository')}
                                </Label>
                                <Input
                                    id="github-repository"
                                    name="repository"
                                    placeholder="acme/checkout-app"
                                    required
                                />
                                <InputError message={errors.repository} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="github-base-branch">
                                    {t('Base branch')}
                                </Label>
                                <Input
                                    id="github-base-branch"
                                    name="base_branch"
                                    defaultValue="main"
                                    required
                                />
                                <InputError message={errors.base_branch} />
                            </div>
                            <div className="grid gap-2 sm:grid-cols-[1fr_12rem] sm:gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="github-path">
                                        {t('File path')}
                                    </Label>
                                    <Input
                                        id="github-path"
                                        name="path"
                                        defaultValue="lang/{locale}.json"
                                        required
                                    />
                                    <InputError message={errors.path} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="github-format">
                                        {t('Format')}
                                    </Label>
                                    <select
                                        id="github-format"
                                        name="format"
                                        defaultValue="json"
                                        className="h-9 rounded-md border bg-card px-3 text-sm"
                                    >
                                        {github.formats.map((format) => (
                                            <option key={format} value={format}>
                                                {format}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={errors.format} />
                                </div>
                            </div>
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    '{locale} becomes each language tag. The base language file is never written.',
                                )}
                            </p>
                            <div className="flex flex-wrap gap-2">
                                <Button variant="outline" disabled={connecting}>
                                    {connecting ? (
                                        <Spinner />
                                    ) : (
                                        <GitPullRequest />
                                    )}
                                    {t('Connect with GitHub')}
                                </Button>
                                {github.installUrl && (
                                    <Button variant="ghost" asChild>
                                        <a
                                            href={github.installUrl}
                                            target="_blank"
                                            rel="noreferrer"
                                        >
                                            {t('Install the GitHub App')}
                                            <ExternalLink />
                                        </a>
                                    </Button>
                                )}
                            </div>
                        </>
                    )}
                </Form>
            )}
        </section>
    );
}
