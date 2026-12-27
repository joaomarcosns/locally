import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowDownUp,
    BookA,
    CheckCheck,
    History,
    KeyRound,
    Plus,
    Search,
    Settings,
    Trash2,
    X,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import AiTranslateDialog from '@/components/ai-translate-dialog';
import CreateKeyModal from '@/components/create-key-modal';
import KeyHistorySheet from '@/components/key-history-sheet';
import TranslationCell from '@/components/translation-cell';
import TranslationStateBadge from '@/components/translation-state-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslations } from '@/hooks/use-translations';
import { LENGTH_PLATFORM_NAMES } from '@/lib/length-platforms';
import { localeName } from '@/lib/locales';
import { cn } from '@/lib/utils';
import { destroy } from '@/routes/keys';
import {
    activity,
    glossary,
    importMethod,
    index,
    review,
    settings,
    show,
} from '@/routes/projects';
import type { Project, TranslationKeyRow } from '@/types';

type Paginated<T> = {
    data: T[];
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
};

type Filters = { state: string | null; search: string; tag: string | null };

type Props = {
    project: Project;
    targetLocale: string;
    filters: Filters;
    keys: Paginated<TranslationKeyRow>;
    canDeleteKeys: boolean;
    canSuggest: boolean;
    editableLocales: string[] | null;
};

const STATES = [
    'missing',
    'draft',
    'reviewed',
    'approved',
    'outdated',
] as const;

const CHECK_LABELS: Record<TranslationKeyRow['checks'][number], string> = {
    too_long: 'Longer than :count characters on :platforms.',
    whitespace: 'Spaces at the start or end differ from the base text.',
    punctuation: 'Ending punctuation differs from the base text.',
    double_space: 'Has doubled spaces the base text does not have.',
    markup: 'HTML or Markdown tags differ from the base text.',
    numbers: 'Numbers differ from the base text.',
    urls: 'Links differ from the base text.',
};

export default function ProjectEditor({
    project,
    targetLocale: locale,
    filters,
    keys,
    canDeleteKeys,
    canSuggest,
    editableLocales,
}: Props) {
    const t = useTranslations();
    const page = usePage();
    const teamSlug = page.props.currentTeam!.slug;
    const interfaceLocale = page.props.locale;
    const targets = project.locales.filter(
        (tag) => tag !== project.base_locale,
    );
    const [search, setSearch] = useState(filters.search);
    const canEdit = (tag: string) =>
        editableLocales === null || editableLocales.includes(tag);
    const aiLocales = project.locales.filter(
        (tag) => tag !== project.base_locale && canEdit(tag),
    );
    const [openKeyId, setOpenKeyId] = useState<string | null>(null);
    // The open row comes from the latest props, so a save or restore shows in the panel at once.
    const openRow = keys.data.find((row) => row.id === openKeyId) ?? null;

    const visit = (next: Partial<Filters & { locale: string }>) =>
        router.get(
            show.url([teamSlug, project.slug], {
                query: {
                    locale,
                    state: filters.state,
                    search: filters.search || null,
                    tag: filters.tag,
                    ...next,
                },
            }),
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );

    // Search as the translator types, a moment after they stop.
    useEffect(() => {
        if (search === filters.search) {
            return;
        }

        const timer = setTimeout(() => visit({ search: search || '' }), 300);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const remove = (row: TranslationKeyRow) => {
        if (
            window.confirm(
                t('Delete :key and all its translations?', {
                    key: `${row.namespace}:${row.key}`,
                }),
            )
        ) {
            router.delete(destroy.url([teamSlug, project.slug, row.id]), {
                preserveScroll: true,
            });
        }
    };

    const newKey = (
        <CreateKeyModal
            teamSlug={teamSlug}
            project={project}
            canSuggest={canSuggest}
        >
            <Button>
                <Plus />
                {t('New key')}
            </Button>
        </CreateKeyModal>
    );

    const filtering =
        filters.state !== null || filters.search !== '' || filters.tag !== null;

    return (
        <>
            <Head title={project.name} />

            <div className="mx-auto w-full max-w-[1280px] px-5 py-8 lg:px-10 lg:py-10">
                <header className="flex flex-wrap items-end justify-between gap-4">
                    <div className="space-y-1.5">
                        <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                            {project.slug}
                        </p>
                        <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em]">
                            {project.name}
                        </h1>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {canSuggest && aiLocales.length > 0 && (
                            <AiTranslateDialog
                                teamSlug={teamSlug}
                                project={project}
                                locales={aiLocales}
                            />
                        )}
                        <Button variant="outline" asChild>
                            <Link href={review([teamSlug, project.slug])}>
                                <CheckCheck />
                                {t('Review')}
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={glossary([teamSlug, project.slug])}>
                                <BookA />
                                {t('Glossary')}
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={activity([teamSlug, project.slug])}>
                                <History />
                                {t('Activity')}
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={importMethod([teamSlug, project.slug])}>
                                <ArrowDownUp />
                                {t('Import and export')}
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={settings([teamSlug, project.slug])}>
                                <Settings />
                                {t('Settings')}
                            </Link>
                        </Button>
                        {newKey}
                    </div>
                </header>

                {targets.length === 0 ? (
                    <div className="mt-8 rounded-xl border bg-card px-5 py-10 text-center text-sm text-muted-foreground">
                        {t(
                            'Add a language to translate into in the project settings.',
                        )}
                    </div>
                ) : (
                    <>
                        <div className="mt-8 flex flex-wrap items-center gap-3">
                            <label className="flex h-9 items-center gap-2 rounded-md border bg-card pr-1 pl-3 text-sm">
                                <span className="font-mono text-xs text-muted-foreground">
                                    {project.base_locale} →
                                </span>
                                <select
                                    value={locale}
                                    onChange={(event) =>
                                        visit({ locale: event.target.value })
                                    }
                                    aria-label={t('Language to translate into')}
                                    className="h-8 bg-transparent pr-1 text-sm outline-none"
                                >
                                    {targets.map((tag) => (
                                        <option key={tag} value={tag}>
                                            {localeName(tag, interfaceLocale)} (
                                            {tag})
                                        </option>
                                    ))}
                                </select>
                            </label>

                            <div className="relative min-w-[220px] flex-1 sm:max-w-xs">
                                <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                <Input
                                    type="search"
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    placeholder={t('Search keys and text')}
                                    aria-label={t('Search keys and text')}
                                    className="h-9 pl-9"
                                />
                            </div>

                            <div
                                role="group"
                                aria-label={t('Filter by state')}
                                className="flex h-9 items-center rounded-md border bg-card p-0.5 text-sm"
                            >
                                {[null, ...STATES].map((state) => (
                                    <button
                                        key={state ?? 'all'}
                                        type="button"
                                        aria-pressed={filters.state === state}
                                        onClick={() => visit({ state })}
                                        className={cn(
                                            'h-full rounded px-2.5 text-muted-foreground hover:text-foreground',
                                            filters.state === state &&
                                                'bg-muted font-medium text-foreground',
                                        )}
                                    >
                                        {t(
                                            state === null
                                                ? 'All'
                                                : state[0].toUpperCase() +
                                                      state.slice(1),
                                        )}
                                    </button>
                                ))}
                            </div>

                            {filters.tag && (
                                <button
                                    type="button"
                                    onClick={() => visit({ tag: null })}
                                    aria-label={t('Remove the :tag filter', {
                                        tag: filters.tag,
                                    })}
                                    className="flex h-9 items-center gap-1.5 rounded-md border bg-brand-soft px-3 font-mono text-xs text-brand"
                                >
                                    #{filters.tag}
                                    <X className="size-3.5" />
                                </button>
                            )}
                        </div>

                        {keys.data.length === 0 ? (
                            <div className="mt-6 flex flex-col items-start gap-4 rounded-xl border bg-card px-5 py-12 sm:items-center sm:text-center">
                                <span className="flex size-10 items-center justify-center rounded-lg bg-brand-soft text-brand">
                                    <KeyRound className="size-5" />
                                </span>
                                <div className="space-y-1.5">
                                    <p className="font-medium">
                                        {filtering
                                            ? t('No keys match.')
                                            : t('No keys yet.')}
                                    </p>
                                    <p className="max-w-[440px] text-sm text-muted-foreground">
                                        {filtering
                                            ? t('Try another search or state.')
                                            : t(
                                                  'Add the first key with its text in :locale, then translate it here.',
                                                  {
                                                      locale: project.base_locale,
                                                  },
                                              )}
                                    </p>
                                </div>
                                {!filtering && newKey}
                            </div>
                        ) : (
                            <div className="mt-6 overflow-x-auto rounded-xl border bg-card">
                                <table className="w-full min-w-[860px] table-fixed text-sm">
                                    <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
                                        <tr>
                                            <th className="w-[24%] px-4 py-2.5 font-medium">
                                                {t('Key')}
                                            </th>
                                            <th className="w-[30%] px-4 py-2.5 font-medium">
                                                <span className="font-mono">
                                                    {project.base_locale}
                                                </span>{' '}
                                                · {t('base')}
                                            </th>
                                            <th className="w-[32%] px-4 py-2.5 font-medium">
                                                <span className="font-mono">
                                                    {locale}
                                                </span>{' '}
                                                ·{' '}
                                                {localeName(
                                                    locale,
                                                    interfaceLocale,
                                                )}
                                            </th>
                                            <th className="w-[10%] px-4 py-2.5 font-medium">
                                                {t('State')}
                                            </th>
                                            <th className="w-[4%]" />
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {keys.data.map((row) => (
                                            <tr
                                                key={row.id}
                                                className="align-top"
                                            >
                                                <td className="px-4 py-3">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setOpenKeyId(row.id)
                                                        }
                                                        title={t(
                                                            'Details and history',
                                                        )}
                                                        className="text-left font-mono text-[12.5px] break-all hover:text-brand hover:underline"
                                                    >
                                                        <span className="text-muted-foreground">
                                                            {row.namespace}:
                                                        </span>
                                                        {row.key}
                                                    </button>
                                                    {row.tags.length > 0 && (
                                                        <p className="mt-1 flex flex-wrap gap-1">
                                                            {row.tags.map(
                                                                (tag) => (
                                                                    <button
                                                                        key={
                                                                            tag
                                                                        }
                                                                        type="button"
                                                                        onClick={() =>
                                                                            visit(
                                                                                {
                                                                                    tag,
                                                                                },
                                                                            )
                                                                        }
                                                                        className="rounded border px-1 font-mono text-[11px] text-muted-foreground hover:border-brand/40 hover:text-brand"
                                                                    >
                                                                        #{tag}
                                                                    </button>
                                                                ),
                                                            )}
                                                        </p>
                                                    )}
                                                    {row.description && (
                                                        <p className="mt-1 text-xs text-muted-foreground">
                                                            {row.description}
                                                        </p>
                                                    )}
                                                    {row.variables.length >
                                                        0 && (
                                                        <p className="mt-1.5 flex flex-wrap gap-1">
                                                            {row.variables.map(
                                                                (name) => (
                                                                    <code
                                                                        key={
                                                                            name
                                                                        }
                                                                        className="rounded bg-brand-soft px-1 font-mono text-[11px] text-brand"
                                                                    >
                                                                        {`{${name}}`}
                                                                    </code>
                                                                ),
                                                            )}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-2 py-1.5">
                                                    <TranslationCell
                                                        key={`${row.id}-${project.base_locale}`}
                                                        teamSlug={teamSlug}
                                                        projectSlug={
                                                            project.slug
                                                        }
                                                        keyId={row.id}
                                                        locale={
                                                            project.base_locale
                                                        }
                                                        translation={row.base}
                                                        readOnly={
                                                            !canEdit(
                                                                project.base_locale,
                                                            )
                                                        }
                                                        placeholder={t(
                                                            'Add the source text',
                                                        )}
                                                    />
                                                </td>
                                                <td className="px-2 py-1.5">
                                                    <TranslationCell
                                                        key={`${row.id}-${locale}`}
                                                        teamSlug={teamSlug}
                                                        projectSlug={
                                                            project.slug
                                                        }
                                                        keyId={row.id}
                                                        locale={locale}
                                                        translation={row.target}
                                                        readOnly={
                                                            !canEdit(locale)
                                                        }
                                                        placeholder={t(
                                                            'Add translation',
                                                        )}
                                                        maxLength={
                                                            row.length_limit
                                                                ?.limit ?? null
                                                        }
                                                        baseText={
                                                            row.base?.value
                                                        }
                                                    />
                                                    {row.checks.length > 0 && (
                                                        <p className="mt-1 px-2 text-xs text-review">
                                                            {row.checks
                                                                .map((check) =>
                                                                    t(
                                                                        CHECK_LABELS[
                                                                            check
                                                                        ],
                                                                        {
                                                                            count: String(
                                                                                row
                                                                                    .length_limit
                                                                                    ?.limit,
                                                                            ),
                                                                            platforms:
                                                                                row.length_limit?.platforms
                                                                                    .map(
                                                                                        (
                                                                                            platform,
                                                                                        ) =>
                                                                                            LENGTH_PLATFORM_NAMES[
                                                                                                platform
                                                                                            ],
                                                                                    )
                                                                                    .join(
                                                                                        ', ',
                                                                                    ) ??
                                                                                '',
                                                                        },
                                                                    ),
                                                                )
                                                                .join(' ')}
                                                        </p>
                                                    )}
                                                    {(row.missing_variables
                                                        .length > 0 ||
                                                        row.unknown_variables
                                                            .length > 0) && (
                                                        <p className="mt-1 px-2 text-xs text-review">
                                                            {row
                                                                .missing_variables
                                                                .length > 0 &&
                                                                t(
                                                                    'Missing :variables.',
                                                                    {
                                                                        variables:
                                                                            row.missing_variables
                                                                                .map(
                                                                                    (
                                                                                        name,
                                                                                    ) =>
                                                                                        `{${name}}`,
                                                                                )
                                                                                .join(
                                                                                    ', ',
                                                                                ),
                                                                    },
                                                                )}{' '}
                                                            {row
                                                                .unknown_variables
                                                                .length > 0 &&
                                                                t(
                                                                    'Not in the base text: :variables.',
                                                                    {
                                                                        variables:
                                                                            row.unknown_variables
                                                                                .map(
                                                                                    (
                                                                                        name,
                                                                                    ) =>
                                                                                        `{${name}}`,
                                                                                )
                                                                                .join(
                                                                                    ', ',
                                                                                ),
                                                                    },
                                                                )}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <TranslationStateBadge
                                                        state={
                                                            row.target?.state ??
                                                            'missing'
                                                        }
                                                    />
                                                </td>
                                                <td className="py-2 pr-2 text-right">
                                                    {canDeleteKeys && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                remove(row)
                                                            }
                                                            aria-label={t(
                                                                'Delete :key',
                                                                {
                                                                    key: `${row.namespace}:${row.key}`,
                                                                },
                                                            )}
                                                            className="rounded p-1.5 text-muted-foreground hover:bg-muted hover:text-destructive"
                                                        >
                                                            <Trash2 className="size-4" />
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {keys.total > 0 && (
                            <div className="mt-4 flex items-center justify-between text-sm text-muted-foreground">
                                <span>
                                    {t(':from–:to of :total keys', {
                                        from: String(keys.from ?? 0),
                                        to: String(keys.to ?? 0),
                                        total: String(keys.total),
                                    })}
                                </span>
                                <div className="flex gap-2">
                                    {keys.prev_page_url && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            asChild
                                        >
                                            <Link
                                                href={keys.prev_page_url}
                                                preserveScroll
                                            >
                                                {t('Previous')}
                                            </Link>
                                        </Button>
                                    )}
                                    {keys.next_page_url && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            asChild
                                        >
                                            <Link
                                                href={keys.next_page_url}
                                                preserveScroll
                                            >
                                                {t('Next')}
                                            </Link>
                                        </Button>
                                    )}
                                </div>
                            </div>
                        )}
                    </>
                )}
            </div>

            <KeyHistorySheet
                teamSlug={teamSlug}
                projectSlug={project.slug}
                baseLocale={project.base_locale}
                targetLocale={locale}
                row={openRow}
                canEdit={canDeleteKeys}
                canEditLocale={canEdit}
                onClose={() => setOpenKeyId(null)}
            />
        </>
    );
}

ProjectEditor.layout = (props: {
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
    ],
});
