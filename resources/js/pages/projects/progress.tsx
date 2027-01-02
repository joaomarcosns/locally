import { Head, router, usePage } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Input } from '@/components/ui/input';
import { useTranslations } from '@/hooks/use-translations';
import { localeName } from '@/lib/locales';
import { index, progress, show } from '@/routes/projects';
import type { Project } from '@/types';

type Totals = { translated: number; approved: number };

/** Mirrors App\Support\ProjectProgress::history. */
type History = {
    time_zone: string;
    from: string;
    until: string;
    complete: boolean;
    gaps: string[];
    locales: string[];
    opening: Record<string, Totals>;
    weeks: { week: string; locales: Record<string, Totals> }[];
    contributors: {
        count: number;
        top: { name: string; type: string; events: number }[];
    };
};

type Props = {
    project: Project;
    history: History;
};

const GAP_LABELS: Record<string, string> = {
    missing_start:
        'The log does not reach back to the creation of the project, so early changes are missing.',
    unknown_key: 'Some changes refer to keys whose creation is not in the log.',
    unknown_state:
        'Some changes do not say which review state a translation had.',
    unknown_schema: 'Some events use a format this version cannot read.',
    totals_mismatch:
        'Replaying the log does not reach today’s totals: some texts were written without an event.',
};

const WIDTH = 480;
const HEIGHT = 120;

/** Translated (solid) and approved (dashed) keys at the opening and the end of each week, as two lines. */
function Chart({ points, label }: { points: Totals[]; label: string }) {
    const max = Math.max(1, ...points.map((point) => point.translated));
    const x = (i: number) => (i * WIDTH) / Math.max(1, points.length - 1);
    const y = (value: number) => HEIGHT - (value * HEIGHT) / max;
    const line = (field: keyof Totals) =>
        points.map((point, i) => `${x(i)},${y(point[field])}`).join(' ');

    return (
        <svg
            viewBox={`-4 -4 ${WIDTH + 8} ${HEIGHT + 8}`}
            className="h-32 w-full"
            role="img"
            aria-label={label}
        >
            <polyline
                points={line('translated')}
                fill="none"
                className="stroke-brand"
                strokeWidth={2}
            />
            <polyline
                points={line('approved')}
                fill="none"
                className="stroke-foreground"
                strokeWidth={2}
                strokeDasharray="4 3"
            />
        </svg>
    );
}

export default function ProjectProgressPage({ project, history }: Props) {
    const t = useTranslations();
    const page = usePage();
    const teamSlug = page.props.currentTeam!.slug;
    const interfaceLocale = page.props.locale;

    const period = (changes: { from?: string; until?: string }) =>
        router.get(
            progress([teamSlug, project.slug]).url,
            { from: history.from, until: history.until, ...changes },
            { preserveScroll: true, preserveState: true },
        );

    const day = (date: string) =>
        new Date(`${date}T00:00:00Z`).toLocaleDateString(interfaceLocale, {
            dateStyle: 'medium',
            timeZone: 'UTC',
        });

    return (
        <>
            <Head title={t('Progress')} />

            <div className="mx-auto w-full max-w-[1080px] px-5 py-8 lg:px-10 lg:py-12">
                <header className="space-y-1.5">
                    <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                        {project.slug}
                    </p>
                    <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em] lg:text-[34px] lg:leading-[40px]">
                        {t('Progress')}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Translated and approved keys per language at the end of each week, rebuilt from the activity log. Weeks start on Monday, :zone.',
                            { zone: history.time_zone },
                        )}
                    </p>
                </header>

                <div className="mt-8 flex flex-wrap items-end gap-3">
                    <label className="grid gap-1.5 text-xs text-muted-foreground">
                        {t('From')}
                        <Input
                            type="date"
                            className="w-40"
                            value={history.from}
                            onChange={(event) =>
                                event.target.value &&
                                period({ from: event.target.value })
                            }
                        />
                    </label>
                    <label className="grid gap-1.5 text-xs text-muted-foreground">
                        {t('To')}
                        <Input
                            type="date"
                            className="w-40"
                            value={history.until}
                            onChange={(event) =>
                                event.target.value &&
                                period({ until: event.target.value })
                            }
                        />
                    </label>
                </div>

                {!history.complete && (
                    <Alert className="mt-6">
                        <TriangleAlert />
                        <AlertTitle>{t('Incomplete history')}</AlertTitle>
                        <AlertDescription>
                            <ul className="list-disc pl-4">
                                {history.gaps.map((gap) => (
                                    <li key={gap}>
                                        {t(GAP_LABELS[gap] ?? gap)}
                                    </li>
                                ))}
                            </ul>
                        </AlertDescription>
                    </Alert>
                )}

                <div className="mt-8 grid gap-6 lg:grid-cols-2">
                    {history.locales.map((locale) => {
                        const points = [
                            history.opening[locale],
                            ...history.weeks.map(
                                (week) => week.locales[locale],
                            ),
                        ];

                        return (
                            <section
                                key={locale}
                                className="rounded-xl border bg-card p-5"
                            >
                                <h2 className="font-medium">
                                    {localeName(locale, interfaceLocale)}{' '}
                                    <span className="font-mono text-xs text-muted-foreground">
                                        {locale}
                                    </span>
                                </h2>
                                <p className="mt-1 flex gap-4 text-xs text-muted-foreground">
                                    <span className="text-brand">
                                        — {t('Translated')}
                                    </span>
                                    <span>- - {t('Approved')}</span>
                                </p>
                                <Chart
                                    points={points}
                                    label={t(
                                        ':language: translated and approved keys per week',
                                        {
                                            language: localeName(
                                                locale,
                                                interfaceLocale,
                                            ),
                                        },
                                    )}
                                />
                                <table className="mt-3 w-full text-sm tabular-nums">
                                    <thead className="text-xs text-muted-foreground">
                                        <tr>
                                            <th className="text-left font-normal">
                                                {t('Week')}
                                            </th>
                                            <th className="text-right font-normal">
                                                {t('Translated')}
                                            </th>
                                            <th className="text-right font-normal">
                                                {t('Approved')}
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr className="text-muted-foreground">
                                            <td>
                                                {t('Before :date', {
                                                    date: day(history.from),
                                                })}
                                            </td>
                                            <td className="text-right">
                                                {
                                                    history.opening[locale]
                                                        .translated
                                                }
                                            </td>
                                            <td className="text-right">
                                                {
                                                    history.opening[locale]
                                                        .approved
                                                }
                                            </td>
                                        </tr>
                                        {history.weeks.map((week) => (
                                            <tr key={week.week}>
                                                <td>{day(week.week)}</td>
                                                <td className="text-right">
                                                    {
                                                        week.locales[locale]
                                                            .translated
                                                    }
                                                </td>
                                                <td className="text-right">
                                                    {
                                                        week.locales[locale]
                                                            .approved
                                                    }
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </section>
                        );
                    })}
                </div>

                <section className="mt-8 rounded-xl border bg-card p-5">
                    <h2 className="font-medium">
                        {t('Contributors in this period: :count', {
                            count: history.contributors.count,
                        })}
                    </h2>
                    {history.contributors.top.length === 0 ? (
                        <p className="mt-2 text-sm text-muted-foreground">
                            {t(
                                'Nobody changed keys or translations in this period.',
                            )}
                        </p>
                    ) : (
                        <ol className="mt-3 space-y-1 text-sm">
                            {history.contributors.top.map((contributor) => (
                                <li
                                    key={`${contributor.type}:${contributor.name}`}
                                    className="flex justify-between"
                                >
                                    <span>{contributor.name}</span>
                                    <span className="text-muted-foreground tabular-nums">
                                        {t(':count changes', {
                                            count: contributor.events,
                                        })}
                                    </span>
                                </li>
                            ))}
                        </ol>
                    )}
                </section>
            </div>
        </>
    );
}

ProjectProgressPage.layout = (props: {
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
            title: 'Progress',
            href: props.currentTeam
                ? progress([props.currentTeam.slug, props.project.slug])
                : '/',
        },
    ],
});
