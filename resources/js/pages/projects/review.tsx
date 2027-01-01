import { Head, Link, router, usePage } from '@inertiajs/react';
import { Check, CheckCheck, Languages, Undo2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import ReviewItem from '@/components/review-item';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { localeName } from '@/lib/locales';
import { cn } from '@/lib/utils';
import { index, review, show } from '@/routes/projects';
import type { Project, TranslationKeyRow } from '@/types';

type Row = TranslationKeyRow & { translated_by: string | null };

type ReviewResult = {
    key: string;
    locale: string;
    status:
        | 'approved'
        | 'returned'
        | 'conflict'
        | 'duplicate'
        | 'not_found'
        | 'invalid';
};

type Props = {
    project: Project;
    targetLocale: string;
    counts: Record<string, number>;
    keys: {
        data: Row[];
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    canReview: boolean;
};

export default function ReviewQueue({
    project,
    targetLocale: locale,
    counts,
    keys,
    canReview,
}: Props) {
    const t = useTranslations();
    const page = usePage();
    const teamSlug = page.props.currentTeam!.slug;
    const interfaceLocale = page.props.locale;
    const targets = Object.keys(counts);
    const [selected, setSelected] = useState<string[]>([]);
    const [failures, setFailures] = useState<Record<string, string>>({});
    const [summary, setSummary] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);
    // Only rows on this page and language count; the rest left the queue or belong to another page.
    const chosen = keys.data.filter((row) => selected.includes(row.id));
    const allChosen = chosen.length > 0 && chosen.length === keys.data.length;

    // The result of a bulk review arrives once, as flashed data: a status per key and locale.
    useEffect(
        () =>
            router.on('flash', (event) => {
                const results = (event as CustomEvent).detail?.flash
                    ?.reviewResults as ReviewResult[] | undefined;

                if (!Array.isArray(results)) {
                    return;
                }

                const messages: Record<string, string> = {
                    conflict: t(
                        'This translation changed since you opened the queue. Check the new text before approving.',
                    ),
                    not_found: t(
                        'This translation is no longer in this project.',
                    ),
                    invalid: t('This translation cannot be reviewed here.'),
                };
                const failed = results.filter(
                    (result) => result.status in messages,
                );
                const done = results.filter((result) =>
                    ['approved', 'returned'].includes(result.status),
                ).length;

                // Failed rows stay selected, so a retry is one click once the reviewer has checked them.
                setSelected(failed.map((result) => result.key));
                setFailures(
                    Object.fromEntries(
                        failed.map((result) => [
                            result.key,
                            messages[result.status],
                        ]),
                    ),
                );
                setSummary(
                    failed.length === 0
                        ? t(':count reviewed.', { count: done })
                        : t(
                              ':done reviewed. :failed could not be reviewed and stay selected.',
                              { done, failed: failed.length },
                          ),
                );
            }),
        [t],
    );

    const reviewSelected = (decision: 'approve' | 'return') => {
        setProcessing(true);
        setFailures({});
        setSummary(null);
        // shortcut: the bulk POST shares the queue's path, and the generated route files are not rebuilt in
        // CI; switch to reviewSelected from @/routes/translations once they are.
        router.post(
            review.url([teamSlug, project.slug]),
            {
                decision,
                rows: chosen.map((row) => ({
                    key: row.id,
                    locale,
                    version: row.target!.version,
                })),
            },
            {
                preserveScroll: true,
                onError: () =>
                    setSummary(t('The selection could not be reviewed.')),
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <>
            <Head title={t('Review · :project', { project: project.name })} />

            <div className="mx-auto w-full max-w-[1080px] px-5 py-8 lg:px-10 lg:py-10">
                <header className="flex flex-wrap items-end justify-between gap-4">
                    <div className="space-y-1.5">
                        <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                            {project.name}
                        </p>
                        <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em]">
                            {t('Review')}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            {canReview
                                ? t(
                                      'Approve translations so apps can use them. Oldest first.',
                                  )
                                : t(
                                      'Owners and admins approve translations. You can see what is waiting.',
                                  )}
                        </p>
                    </div>
                    <Button variant="outline" asChild>
                        <Link href={show([teamSlug, project.slug])}>
                            <Languages />
                            {t('Open the editor')}
                        </Link>
                    </Button>
                </header>

                {!project.require_review && (
                    <p className="mt-6 rounded-lg border bg-muted/40 px-3.5 py-3 text-sm text-muted-foreground">
                        {t(
                            'Review is optional in this project: apps already get drafts.',
                        )}
                    </p>
                )}

                {targets.length > 0 && (
                    <nav
                        aria-label={t('Languages')}
                        className="mt-8 flex gap-1 overflow-x-auto border-b"
                    >
                        {targets.map((tag) => (
                            <Link
                                key={tag}
                                href={review([teamSlug, project.slug], {
                                    query: { locale: tag },
                                })}
                                preserveScroll
                                aria-current={
                                    tag === locale ? 'page' : undefined
                                }
                                className={cn(
                                    '-mb-px flex items-center gap-2 border-b-2 px-3 py-2 text-sm whitespace-nowrap',
                                    tag === locale
                                        ? 'border-brand font-medium text-foreground'
                                        : 'border-transparent text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {localeName(tag, interfaceLocale)}
                                <span className="font-mono text-xs text-muted-foreground">
                                    {tag}
                                </span>
                                <span
                                    className={cn(
                                        'rounded-full px-1.5 font-mono text-[11px]',
                                        counts[tag] > 0
                                            ? 'bg-review/15 text-review'
                                            : 'bg-muted text-muted-foreground',
                                    )}
                                >
                                    {counts[tag]}
                                </span>
                            </Link>
                        ))}
                    </nav>
                )}

                {keys.data.length === 0 ? (
                    <div className="mt-6 flex flex-col items-start gap-3 rounded-xl border bg-card px-5 py-12 sm:items-center sm:text-center">
                        <span className="flex size-10 items-center justify-center rounded-lg bg-approved/15 text-approved">
                            <CheckCheck className="size-5" />
                        </span>
                        <p className="font-medium">
                            {targets.length === 0
                                ? t(
                                      'This project has no languages to review yet.',
                                  )
                                : t('Nothing to review in :language.', {
                                      language: localeName(
                                          locale,
                                          interfaceLocale,
                                      ),
                                  })}
                        </p>
                    </div>
                ) : (
                    <>
                        {canReview && (
                            <div className="mt-6 flex flex-wrap items-center gap-3">
                                <label className="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        checked={
                                            allChosen ||
                                            (chosen.length > 0 &&
                                                'indeterminate')
                                        }
                                        onCheckedChange={(checked) =>
                                            setSelected(
                                                checked === true
                                                    ? keys.data.map(
                                                          (row) => row.id,
                                                      )
                                                    : [],
                                            )
                                        }
                                    />
                                    {chosen.length > 0
                                        ? t(':count selected', {
                                              count: chosen.length,
                                          })
                                        : t('Select all on this page')}
                                </label>
                                <div className="ml-auto flex gap-2">
                                    <Button
                                        size="sm"
                                        disabled={
                                            processing || chosen.length === 0
                                        }
                                        onClick={() =>
                                            reviewSelected('approve')
                                        }
                                    >
                                        {processing ? <Spinner /> : <Check />}
                                        {t('Approve selected')}
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={
                                            processing || chosen.length === 0
                                        }
                                        onClick={() => reviewSelected('return')}
                                    >
                                        <Undo2 />
                                        {t('Return for correction')}
                                    </Button>
                                </div>
                                {summary && (
                                    <p
                                        role="status"
                                        className="w-full text-sm text-muted-foreground"
                                    >
                                        {summary}
                                    </p>
                                )}
                            </div>
                        )}
                        <ul
                            className={cn(
                                'divide-y rounded-xl border bg-card',
                                canReview ? 'mt-3' : 'mt-6',
                            )}
                        >
                            {keys.data.map((row) => (
                                <ReviewItem
                                    key={row.id}
                                    row={row}
                                    teamSlug={teamSlug}
                                    projectSlug={project.slug}
                                    baseLocale={project.base_locale}
                                    locale={locale}
                                    canReview={canReview}
                                    selected={selected.includes(row.id)}
                                    onSelectedChange={(checked) =>
                                        setSelected((current) =>
                                            checked
                                                ? [...current, row.id]
                                                : current.filter(
                                                      (id) => id !== row.id,
                                                  ),
                                        )
                                    }
                                    failure={failures[row.id] ?? null}
                                />
                            ))}
                        </ul>
                    </>
                )}

                {(keys.prev_page_url || keys.next_page_url) && (
                    <div className="mt-4 flex justify-end gap-2">
                        {keys.prev_page_url && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={keys.prev_page_url}>
                                    {t('Previous')}
                                </Link>
                            </Button>
                        )}
                        {keys.next_page_url && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={keys.next_page_url}>
                                    {t('Next')}
                                </Link>
                            </Button>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

ReviewQueue.layout = (props: {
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
            title: 'Review',
            href: props.currentTeam
                ? review([props.currentTeam.slug, props.project.slug])
                : '/',
        },
    ],
});
