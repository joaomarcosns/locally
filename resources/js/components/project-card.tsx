import { Link } from '@inertiajs/react';
import { useTranslations } from '@/hooks/use-translations';
import { settings } from '@/routes/projects';
import type { Project } from '@/types';

export default function ProjectCard({
    project,
    teamSlug,
}: {
    project: Project;
    teamSlug: string;
}) {
    const t = useTranslations();

    return (
        <Link
            href={settings([teamSlug, project.slug])}
            className="flex flex-col gap-4 rounded-xl border bg-card p-5 transition-colors hover:border-brand/40"
        >
            <div className="space-y-1">
                <p className="font-medium">{project.name}</p>
                <p className="font-mono text-xs text-muted-foreground">
                    {project.slug}
                </p>
            </div>
            <ul className="flex flex-wrap gap-1.5">
                {project.locales.map((tag) => (
                    <li
                        key={tag}
                        className="rounded border px-1.5 py-0.5 font-mono text-[11px] text-muted-foreground"
                    >
                        {tag}
                        {tag === project.base_locale && (
                            <span className="ml-1 text-brand">{t('base')}</span>
                        )}
                    </li>
                ))}
            </ul>
        </Link>
    );
}
