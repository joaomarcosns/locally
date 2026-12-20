import { Head, usePage } from '@inertiajs/react';
import { FolderPlus, Plus } from 'lucide-react';
import CreateProjectModal from '@/components/create-project-modal';
import ProjectCard from '@/components/project-card';
import { Button } from '@/components/ui/button';
import { useTranslations } from '@/hooks/use-translations';
import { index } from '@/routes/projects';
import type { Project, ProjectProgress } from '@/types';

type Props = {
    projects: Project[];
    progress: Record<string, ProjectProgress>;
    canCreate: boolean;
};

export default function ProjectsIndex({
    projects,
    progress,
    canCreate,
}: Props) {
    const t = useTranslations();
    const team = usePage().props.currentTeam!;

    const newButton = canCreate && (
        <CreateProjectModal teamSlug={team.slug}>
            <Button>
                <Plus />
                {t('New project')}
            </Button>
        </CreateProjectModal>
    );

    return (
        <>
            <Head title={t('Projects')} />

            <div className="mx-auto w-full max-w-[1080px] px-5 py-8 lg:px-10 lg:py-12">
                <header className="flex flex-wrap items-end justify-between gap-4">
                    <div className="space-y-1.5">
                        <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                            {team.name}
                        </p>
                        <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em] lg:text-[34px] lg:leading-[40px]">
                            {t('Projects')}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Each project has its own languages, keys, and reviewers.',
                            )}
                        </p>
                    </div>
                    {projects.length > 0 && newButton}
                </header>

                {projects.length > 0 ? (
                    <div className="mt-10 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {projects.map((project) => (
                            <ProjectCard
                                key={project.id}
                                project={project}
                                progress={progress[project.id]}
                                teamSlug={team.slug}
                            />
                        ))}
                    </div>
                ) : (
                    <div className="mt-10 flex flex-col items-start gap-4 rounded-xl border bg-card px-5 py-12 sm:items-center sm:text-center">
                        <span className="flex size-10 items-center justify-center rounded-lg bg-brand-soft text-brand">
                            <FolderPlus className="size-5" />
                        </span>
                        <div className="space-y-1.5">
                            <p className="font-medium">
                                {t('No projects yet.')}
                            </p>
                            <p className="max-w-[440px] text-sm text-muted-foreground">
                                {canCreate
                                    ? t(
                                          'Create a project for each app or website you translate.',
                                      )
                                    : t(
                                          'Ask a team owner or admin to create the first project.',
                                      )}
                            </p>
                        </div>
                        {newButton}
                    </div>
                )}
            </div>
        </>
    );
}

ProjectsIndex.layout = (props: { currentTeam?: { slug: string } | null }) => ({
    breadcrumbs: [
        {
            title: 'Projects',
            href: props.currentTeam ? index(props.currentTeam.slug) : '/',
        },
    ],
});
