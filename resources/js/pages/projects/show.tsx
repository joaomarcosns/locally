import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowDownUp,
    BookA,
    ChartLine,
    CheckCheck,
    FileArchive,
    GitBranch,
    History,
    KeyRound,
    Plus,
    Search,
    Settings,
    Trash2,
    X,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import AiTranslateDialog from '@/components/ai-translate-dialog';
import BranchMergeDialog from '@/components/branch-merge-dialog';
import CreateKeyModal from '@/components/create-key-modal';
import KeyHistorySheet from '@/components/key-history-sheet';
import PresenceAvatars from '@/components/presence-avatars';
import TranslationCell from '@/components/translation-cell';
import TranslationStateBadge from '@/components/translation-state-badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { useKeyPresence } from '@/hooks/use-key-presence';
import { useTranslations } from '@/hooks/use-translations';
import {
    editorQuery,
    adjacentRowId,
    nextEditableLocale,
    viewportSegments,
} from '@/lib/editor-viewport';
import type { EditorQuery } from '@/lib/editor-viewport';
import { LENGTH_PLATFORM_NAMES } from '@/lib/length-platforms';
import { localeName } from '@/lib/locales';
import type { PresenceConfig } from '@/lib/presence';
import { cn } from '@/lib/utils';
import { store as storeArchive } from '@/routes/archives';
import { destroy as destroyBranch } from '@/routes/branches';
import { destroy } from '@/routes/keys';
import {
    activity,
    glossary,
    importMethod,
    index,
    progress,
    review,
    settings,
    show,
} from '@/routes/projects';
import type { Project, TranslationKeyRow } from '@/types';

type CursorPage<T> = {
    data: T[];
    total: number;
    next_cursor: string | null;
    prev_cursor: string | null;
};

type Filters = {
    state: string | null;
    search: string;
    tag: string | null;
    namespace: string | null;
};

/** A cell to focus once it is rendered: after Tab switches language, or arrow keys move to an off-screen row. */
type PendingFocus = {
    rowId: string;
    column: 'key' | 'base' | 'target';
    locale: string;
    edit: boolean;
};

const ROW_ESTIMATE = 72;

type Props = {
    project: Project;
    targetLocale: string;
    filters: Filters;
    namespaces: string[];
    /** The branch shown; "main" is main. */
    branch: string;
    /** Branches that hold keys, for the switcher. */
    branches: { name: string; keys: number }[];
    keys: CursorPage<TranslationKeyRow>;
    canDeleteKeys: boolean;
    canSuggest: boolean;
    editableLocales: string[] | null;
    formats: string[];
    /** Reverb connection for live key presence; null when presence is off. */
    presence: PresenceConfig | null;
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
    namespaces,
    branch,
    branches,
    keys,
    canDeleteKeys,
    canSuggest,
    editableLocales,
    formats,
    presence,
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
    const onBranch = branch !== 'main';
    const [openKeyId, setOpenKeyId] = useState<string | null>(null);
    // The open row comes from the latest props, so a save or restore shows in the panel at once.
    const openRow = keys.data.find((row) => row.id === openKeyId) ?? null;

    const visit = (next: Partial<EditorQuery>, onSuccess?: () => void) =>
        router.get(
            show.url([teamSlug, project.slug], {
                query: editorQuery(
                    { locale, ...filters, branch: onBranch ? branch : null },
                    next,
                ),
            }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onSuccess,
            },
        );

    // The virtualised viewport: measured row heights by row id, the scroll position, and rows kept rendered.
    const scroller = useRef<HTMLDivElement>(null);
    const heights = useRef(new Map<string, number>());
    const [measured, setMeasured] = useState(0);
    const [viewport, setViewport] = useState({ top: 0, height: 800 });
    const [editingRows, setEditingRows] = useState<Record<string, number>>({});
    const [focusedRowId, setFocusedRowId] = useState<string | null>(null);
    const [pendingFocus, setPendingFocus] = useState<PendingFocus | null>(null);

    const observer = useMemo(
        () =>
            typeof ResizeObserver === 'undefined'
                ? null
                : new ResizeObserver((entries) => {
                      let changed = false;

                      for (const entry of entries) {
                          const id = (entry.target as HTMLElement).dataset
                              .rowId;
                          const size = Math.round(
                              entry.borderBoxSize?.[0]?.blockSize ??
                                  entry.contentRect.height,
                          );

                          if (
                              id &&
                              size > 0 &&
                              heights.current.get(id) !== size
                          ) {
                              heights.current.set(id, size);
                              changed = true;
                          }
                      }

                      if (changed) {
                          setMeasured((value) => value + 1);
                      }
                  }),
        [],
    );

    useEffect(() => () => observer?.disconnect(), [observer]);

    const measureRow = useCallback(
        (element: HTMLTableRowElement | null) => {
            if (!element || !observer) {
                return;
            }

            observer.observe(element);

            return () => observer.unobserve(element);
        },
        [observer],
    );

    useEffect(() => {
        const element = scroller.current;

        if (!element || typeof ResizeObserver === 'undefined') {
            return;
        }

        const resize = new ResizeObserver(() =>
            setViewport((current) => ({
                ...current,
                height: element.clientHeight,
            })),
        );
        resize.observe(element);

        return () => resize.disconnect();
    }, [keys.data.length > 0]);

    const rowHeights = useMemo(
        () =>
            keys.data.map((row) => heights.current.get(row.id) ?? ROW_ESTIMATE),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [keys.data, measured],
    );

    // An open editor, the focused cell and a cell about to be focused stay rendered when scrolled away.
    const pinnedIds = [
        ...Object.keys(editingRows),
        focusedRowId,
        pendingFocus?.rowId,
    ];
    const pinned = keys.data
        .map((row, index) => (pinnedIds.includes(row.id) ? index : -1))
        .filter((index) => index >= 0);
    const segments = viewportSegments(
        rowHeights,
        viewport.top,
        viewport.height,
        6,
        pinned,
    );

    // Who else has the keys open that this person is editing. Presence is advisory: saves never wait for it.
    const othersOn = useKeyPresence(
        presence,
        teamSlug,
        project.slug,
        page.props.auth.user.id,
        Object.keys(editingRows),
    );
    const othersNames = (rowId: string) =>
        (othersOn[rowId] ?? []).map((member) => member.name);

    const setEditing = (rowId: string, editing: boolean) =>
        setEditingRows((current) => {
            const count = (current[rowId] ?? 0) + (editing ? 1 : -1);
            const next = { ...current };

            if (count > 0) {
                next[rowId] = count;
            } else {
                delete next[rowId];
            }

            return next;
        });

    // Focus a cell once it is rendered; drop the request when the row is not on this page (filtered out).
    useEffect(() => {
        if (!pendingFocus || pendingFocus.locale !== locale) {
            return;
        }

        if (!keys.data.some((row) => row.id === pendingFocus.rowId)) {
            setPendingFocus(null);

            return;
        }

        const cell = scroller.current?.querySelector<HTMLElement>(
            `tr[data-row-id="${CSS.escape(pendingFocus.rowId)}"] [data-column="${pendingFocus.column}"]`,
        );
        const target =
            cell?.querySelector<HTMLElement>('textarea, button') ??
            cell?.closest('tr')?.querySelector<HTMLElement>('button') ??
            null;

        if (!target) {
            return;
        }

        target.focus();

        if (pendingFocus.edit && target instanceof HTMLButtonElement) {
            target.click();
        }

        setPendingFocus(null);
    });

    const currentCursor = () => {
        const params = new URL(page.url, window.location.origin).searchParams;

        return { after: params.get('after'), before: params.get('before') };
    };

    // Tab in an open target cell: the same key in the next language this person may edit, on the same page.
    const nextLocale = nextEditableLocale(targets, locale, canEdit);
    const tabToNextLocale = nextLocale
        ? (rowId: string) => {
              setPendingFocus({
                  rowId,
                  column: 'target',
                  locale: nextLocale,
                  edit: true,
              });
              visit({ locale: nextLocale, ...currentCursor() });
          }
        : undefined;

    // Arrow keys on a cell move to the same column in the row above or below, rendering it first if off screen.
    const moveFocus = (event: KeyboardEvent<HTMLTableSectionElement>) => {
        const target = event.target as HTMLElement;

        if (
            (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') ||
            target.tagName !== 'BUTTON'
        ) {
            return;
        }

        const rowId = target.closest('tr')?.dataset.rowId;
        const column = target.closest<HTMLElement>('[data-column]')?.dataset
            .column as PendingFocus['column'] | undefined;
        const next = adjacentRowId(
            keys.data.map((row) => row.id),
            rowId,
            event.key,
        );

        if (!column || !next) {
            return;
        }

        event.preventDefault();
        setPendingFocus({ rowId: next, column, locale, edit: false });
    };

    const goTo = (cursor: { after?: string; before?: string }) =>
        visit(cursor, () => {
            scroller.current?.scrollTo({ top: 0 });
            setViewport((current) => ({ ...current, top: 0 }));
        });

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

    // Discards the branch's keys only; main is never touched.
    const removeBranch = () => {
        if (
            window.confirm(
                t(
                    'Delete the branch :branch and all its keys? Main keeps its keys and texts.',
                    { branch },
                ),
            )
        ) {
            router.delete(
                destroyBranch.url([teamSlug, project.slug], {
                    query: { branch },
                }),
            );
        }
    };

    const newKey = (
        <CreateKeyModal
            teamSlug={teamSlug}
            project={project}
            canSuggest={canSuggest}
            branch={onBranch ? branch : null}
        >
            <Button>
                <Plus />
                {t('New key')}
            </Button>
        </CreateKeyModal>
    );

    const filtering =
        filters.state !== null ||
        filters.search !== '' ||
        filters.tag !== null ||
        filters.namespace !== null;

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
                            <Link href={progress([teamSlug, project.slug])}>
                                <ChartLine />
                                {t('Progress')}
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={importMethod([teamSlug, project.slug])}>
                                <ArrowDownUp />
                                {t('Import and export')}
                            </Link>
                        </Button>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button variant="outline">
                                    <FileArchive />
                                    {t('Download all')}
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuLabel>
                                    {t('Every language as a ZIP, by e-mail')}
                                </DropdownMenuLabel>
                                <DropdownMenuSeparator />
                                {formats.map((format) => (
                                    <DropdownMenuItem
                                        key={format}
                                        onSelect={() =>
                                            router.post(
                                                storeArchive.url([
                                                    teamSlug,
                                                    project.slug,
                                                ]),
                                                { format },
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {format}
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>
                        <Button variant="outline" asChild>
                            <Link href={settings([teamSlug, project.slug])}>
                                <Settings />
                                {t('Settings')}
                            </Link>
                        </Button>
                        {newKey}
                    </div>
                </header>

                {(onBranch || branches.length > 0) && (
                    <div className="mt-6 flex flex-wrap items-center gap-3">
                        <label className="flex h-9 items-center gap-2 rounded-md border bg-card pr-1 pl-3 text-sm">
                            <GitBranch className="size-4 text-muted-foreground" />
                            <select
                                value={branch}
                                onChange={(event) =>
                                    visit({
                                        branch:
                                            event.target.value === 'main'
                                                ? null
                                                : event.target.value,
                                        namespace: null,
                                    })
                                }
                                aria-label={t('Branch')}
                                className="h-8 bg-transparent pr-1 font-mono text-sm outline-none"
                            >
                                <option value="main">main</option>
                                {branches.map((option) => (
                                    <option
                                        key={option.name}
                                        value={option.name}
                                    >
                                        {option.name} ({option.keys})
                                    </option>
                                ))}
                            </select>
                        </label>
                        {onBranch && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Only the keys added on this branch. They reach exports and delivery once merged into main.',
                                )}
                            </p>
                        )}
                        {onBranch && canDeleteKeys && (
                            <div className="ml-auto flex gap-2">
                                <BranchMergeDialog
                                    teamSlug={teamSlug}
                                    projectSlug={project.slug}
                                    branch={branch}
                                />
                                <Button
                                    variant="outline"
                                    onClick={removeBranch}
                                >
                                    <Trash2 />
                                    {t('Delete branch')}
                                </Button>
                            </div>
                        )}
                    </div>
                )}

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
                                    placeholder={t(
                                        'Search keys, descriptions and text',
                                    )}
                                    aria-label={t(
                                        'Search keys, descriptions and text',
                                    )}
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

                            {(namespaces.length > 1 ||
                                filters.namespace !== null) && (
                                <select
                                    value={filters.namespace ?? ''}
                                    onChange={(event) =>
                                        visit({
                                            namespace:
                                                event.target.value || null,
                                        })
                                    }
                                    aria-label={t('Filter by namespace')}
                                    className="h-9 rounded-md border bg-card px-2 font-mono text-xs outline-none"
                                >
                                    <option value="">
                                        {t('All namespaces')}
                                    </option>
                                    {namespaces.map((namespace) => (
                                        <option
                                            key={namespace}
                                            value={namespace}
                                        >
                                            {namespace}
                                        </option>
                                    ))}
                                </select>
                            )}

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
                            <div
                                ref={scroller}
                                onScroll={(event) => {
                                    const top = event.currentTarget.scrollTop;
                                    setViewport((current) => ({
                                        ...current,
                                        top,
                                    }));
                                }}
                                className="mt-6 max-h-[calc(100vh-16rem)] min-h-[320px] overflow-auto rounded-xl border bg-card"
                            >
                                <table
                                    aria-rowcount={keys.data.length + 1}
                                    className="w-full min-w-[860px] table-fixed text-sm"
                                >
                                    <thead className="sticky top-0 z-10 border-b bg-muted text-left text-xs text-muted-foreground">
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
                                    <tbody
                                        className="divide-y"
                                        onKeyDown={moveFocus}
                                        onFocus={(event) =>
                                            setFocusedRowId(
                                                (
                                                    event.target as HTMLElement
                                                ).closest('tr')?.dataset
                                                    .rowId ?? null,
                                            )
                                        }
                                        onBlur={(event) => {
                                            if (
                                                !event.currentTarget.contains(
                                                    event.relatedTarget,
                                                )
                                            ) {
                                                setFocusedRowId(null);
                                            }
                                        }}
                                    >
                                        {segments.map((segment, position) => {
                                            if ('gap' in segment) {
                                                return (
                                                    <tr
                                                        key={`gap-${position}`}
                                                        aria-hidden
                                                        style={{
                                                            height: segment.gap,
                                                        }}
                                                    />
                                                );
                                            }

                                            const row =
                                                keys.data[segment.index];

                                            return (
                                                <tr
                                                    key={row.id}
                                                    ref={measureRow}
                                                    data-row-id={row.id}
                                                    aria-rowindex={
                                                        segment.index + 2
                                                    }
                                                    className="align-top"
                                                >
                                                    <td
                                                        data-column="key"
                                                        className="px-4 py-3"
                                                    >
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setOpenKeyId(
                                                                    row.id,
                                                                )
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
                                                        {row.tags.length >
                                                            0 && (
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
                                                                            #
                                                                            {
                                                                                tag
                                                                            }
                                                                        </button>
                                                                    ),
                                                                )}
                                                            </p>
                                                        )}
                                                        {othersOn[row.id] && (
                                                            <PresenceAvatars
                                                                members={
                                                                    othersOn[
                                                                        row.id
                                                                    ]
                                                                }
                                                            />
                                                        )}
                                                        {row.description && (
                                                            <p className="mt-1 text-xs text-muted-foreground">
                                                                {
                                                                    row.description
                                                                }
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
                                                    <td
                                                        data-column="base"
                                                        className="px-2 py-1.5"
                                                    >
                                                        <TranslationCell
                                                            key={`${row.id}-${project.base_locale}`}
                                                            othersEditing={othersNames(
                                                                row.id,
                                                            )}
                                                            onEditingChange={(
                                                                editing,
                                                            ) =>
                                                                setEditing(
                                                                    row.id,
                                                                    editing,
                                                                )
                                                            }
                                                            teamSlug={teamSlug}
                                                            projectSlug={
                                                                project.slug
                                                            }
                                                            keyId={row.id}
                                                            locale={
                                                                project.base_locale
                                                            }
                                                            translation={
                                                                row.base
                                                            }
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
                                                    <td
                                                        data-column="target"
                                                        className="px-2 py-1.5"
                                                    >
                                                        <TranslationCell
                                                            key={`${row.id}-${locale}`}
                                                            othersEditing={othersNames(
                                                                row.id,
                                                            )}
                                                            onEditingChange={(
                                                                editing,
                                                            ) =>
                                                                setEditing(
                                                                    row.id,
                                                                    editing,
                                                                )
                                                            }
                                                            onTabNext={
                                                                tabToNextLocale &&
                                                                (() =>
                                                                    tabToNextLocale(
                                                                        row.id,
                                                                    ))
                                                            }
                                                            teamSlug={teamSlug}
                                                            projectSlug={
                                                                project.slug
                                                            }
                                                            keyId={row.id}
                                                            locale={locale}
                                                            translation={
                                                                row.target
                                                            }
                                                            readOnly={
                                                                !canEdit(locale)
                                                            }
                                                            placeholder={t(
                                                                'Add translation',
                                                            )}
                                                            maxLength={
                                                                row.length_limit
                                                                    ?.limit ??
                                                                null
                                                            }
                                                            baseText={
                                                                row.base?.value
                                                            }
                                                        />
                                                        {row.fallback && (
                                                            <p className="mt-1 px-2 text-xs text-muted-foreground">
                                                                {t(
                                                                    'Apps get the :locale text: :text',
                                                                    {
                                                                        locale: row
                                                                            .fallback
                                                                            .locale,
                                                                        text: row
                                                                            .fallback
                                                                            .value,
                                                                    },
                                                                )}
                                                            </p>
                                                        )}
                                                        {row.checks.length >
                                                            0 && (
                                                            <p className="mt-1 px-2 text-xs text-review">
                                                                {row.checks
                                                                    .map(
                                                                        (
                                                                            check,
                                                                        ) =>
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
                                                            row
                                                                .unknown_variables
                                                                .length >
                                                                0) && (
                                                            <p className="mt-1 px-2 text-xs text-review">
                                                                {row
                                                                    .missing_variables
                                                                    .length >
                                                                    0 &&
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
                                                                    .length >
                                                                    0 &&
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
                                                                row.target
                                                                    ?.state ??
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
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {keys.total > 0 && (
                            <div className="mt-4 flex items-center justify-between text-sm text-muted-foreground">
                                <span>
                                    {t(':count of :total keys on this page', {
                                        count: String(keys.data.length),
                                        total: String(keys.total),
                                    })}
                                    {filters.search !== '' &&
                                        ` · ${t('Best matches first')}`}
                                </span>
                                <div className="flex gap-2">
                                    {keys.prev_cursor && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                goTo({
                                                    before: keys.prev_cursor!,
                                                })
                                            }
                                        >
                                            {t('Previous')}
                                        </Button>
                                    )}
                                    {keys.next_cursor && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                goTo({
                                                    after: keys.next_cursor!,
                                                })
                                            }
                                        >
                                            {t('Next')}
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
