import { Link } from '@inertiajs/react';
import { useTranslations } from '@/hooks/use-translations';
import { show } from '@/routes/projects';
import type { Project, ProjectProgress } from '@/types';

export default function ProjectCard({
    project,
    progress,
    teamSlug,
}: {
    project: Project;
    progress?: ProjectProgress;
    teamSlug: string;
}) {
    const t = useTranslations();
    const targets = project.locales.filter(
        (tag) => tag !== project.base_locale,
    );
    const percent = (count: number) =>
        progress && progress.total > 0 ? (count / progress.total) * 100 : 0;

    return (
        <Link
            href={show([teamSlug, project.slug])}
            className="flex flex-col gap-4 rounded-xl border bg-card p-5 transition-colors hover:border-brand/40"
        >
            <div className="flex items-start justify-between gap-3">
                <div className="space-y-1">
                    <p className="font-medium">{project.name}</p>
                    <p className="font-mono text-xs text-muted-foreground">
                        {project.slug}
                    </p>
                </div>
                {progress && (
                    <span className="text-xs text-muted-foreground tabular-nums">
                        {t(':count keys', { count: String(progress.total) })}
                    </span>
                )}
            </div>

            {progress && progress.total > 0 && targets.length > 0 ? (
                <ul className="space-y-2">
                    {targets.map((tag) => {
                        const counts = progress.locales[tag];
                        const done = Math.round(percent(counts.approved));

                        return (
                            <li key={tag} className="space-y-1">
                                <div className="flex items-baseline justify-between font-mono text-[11px] text-muted-foreground">
                                    <span>{tag}</span>
                                    <span
                                        className="tabular-nums"
                                        title={t(
                                            ':approved approved, :draft drafts, :outdated outdated, :missing missing',
                                            {
                                                approved: String(
                                                    counts.approved,
                                                ),
                                                draft: String(counts.draft),
                                                outdated: String(
                                                    counts.outdated,
                                                ),
                                                missing: String(counts.missing),
                                            },
                                        )}
                                    >
                                        {t(':percent% approved', {
                                            percent: String(done),
                                        })}
                                    </span>
                                </div>
                                <div
                                    className="flex h-1.5 overflow-hidden rounded-full bg-missing-soft"
                                    role="img"
                                    aria-label={t(
                                        ':approved approved, :draft drafts, :outdated outdated, :missing missing',
                                        {
                                            approved: String(counts.approved),
                                            draft: String(counts.draft),
                                            outdated: String(counts.outdated),
                                            missing: String(counts.missing),
                                        },
                                    )}
                                >
                                    <span
                                        className="bg-approved"
                                        style={{
                                            width: `${percent(counts.approved)}%`,
                                        }}
                                    />
                                    <span
                                        className="bg-review"
                                        style={{
                                            width: `${percent(counts.draft + counts.outdated)}%`,
                                        }}
                                    />
                                </div>
                            </li>
                        );
                    })}
                </ul>
            ) : (
                <ul className="flex flex-wrap gap-1.5">
                    {project.locales.map((tag) => (
                        <li
                            key={tag}
                            className="rounded border px-1.5 py-0.5 font-mono text-[11px] text-muted-foreground"
                        >
                            {tag}
                            {tag === project.base_locale && (
                                <span className="ml-1 text-brand">
                                    {t('base')}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </Link>
    );
}
