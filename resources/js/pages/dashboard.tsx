import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    FolderPlus,
    Plus,
    Palette,
    ShieldCheck,
    UsersRound,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useState } from 'react';
import CreateProjectModal from '@/components/create-project-modal';
import PendingInvitationsModal from '@/components/pending-invitations-modal';
import ProjectCard from '@/components/project-card';
import { Button } from '@/components/ui/button';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import { edit as editAppearance } from '@/routes/appearance';
import { index as projectsIndex } from '@/routes/projects';
import { edit as editSecurity } from '@/routes/security';
import { edit as editTeam } from '@/routes/teams';
import type { DashboardInvitation, Project, ProjectProgress } from '@/types';

type Props = {
    pendingInvitations?: DashboardInvitation[];
    projects?: Project[];
    progress?: Record<string, ProjectProgress>;
    canCreateProject?: boolean;
};

export default function Dashboard({
    pendingInvitations = [],
    projects = [],
    progress = {},
    canCreateProject = false,
}: Props) {
    const t = useTranslations();
    const { auth, currentTeam } = usePage().props;
    const [showInvitations, setShowInvitations] = useState(
        pendingInvitations.length > 0,
    );
    const twoFactorOn = Boolean(auth.user.two_factor_confirmed_at);

    const steps: {
        icon: LucideIcon;
        title: string;
        body: string;
        href: string;
        status?: { label: string; done: boolean };
    }[] = [
        {
            icon: ShieldCheck,
            title: 'Secure your account',
            body: 'Turn on two-factor authentication or add a passkey.',
            href: editSecurity().url,
            status: {
                label: twoFactorOn ? 'Two-factor on' : 'Two-factor off',
                done: twoFactorOn,
            },
        },
        ...(currentTeam
            ? [
                  {
                      icon: UsersRound,
                      title: 'Invite your team',
                      body: 'Translators and reviewers join through an email invitation.',
                      href: editTeam(currentTeam.slug).url,
                  },
              ]
            : []),
        {
            icon: Palette,
            title: 'Pick a theme',
            body: 'Light, dark, or follow your system.',
            href: editAppearance().url,
        },
    ];

    return (
        <>
            <Head title={t('Dashboard')} />
            <PendingInvitationsModal
                invitations={pendingInvitations}
                open={pendingInvitations.length > 0 && showInvitations}
                onOpenChange={setShowInvitations}
            />

            <div className="mx-auto w-full max-w-[1080px] px-5 py-8 lg:px-10 lg:py-12">
                <header className="space-y-1.5">
                    {currentTeam && (
                        <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                            {currentTeam.name}
                        </p>
                    )}
                    <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em] lg:text-[34px] lg:leading-[40px]">
                        {t('Good to see you, :name.', {
                            name: auth.user.name.split(' ')[0],
                        })}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Projects and translations for this team live here.',
                        )}
                    </p>
                </header>

                <section className="mt-10">
                    <div className="flex items-center justify-between">
                        <h2 className="text-[15px] font-semibold tracking-[-0.01em]">
                            {t('Projects')}
                        </h2>
                        {currentTeam && projects.length > 0 && (
                            <Link
                                href={projectsIndex(currentTeam.slug)}
                                className="text-sm text-muted-foreground hover:text-foreground"
                            >
                                {t('View all')}
                            </Link>
                        )}
                    </div>
                    {currentTeam && projects.length > 0 ? (
                        <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            {projects.map((project) => (
                                <ProjectCard
                                    key={project.id}
                                    project={project}
                                    progress={progress[project.id]}
                                    teamSlug={currentTeam.slug}
                                />
                            ))}
                        </div>
                    ) : (
                        <div className="mt-4 flex flex-col items-start gap-4 rounded-xl border bg-card px-5 py-12 sm:items-center sm:text-center">
                            <span className="flex size-10 items-center justify-center rounded-lg bg-brand-soft text-brand">
                                <FolderPlus className="size-5" />
                            </span>
                            <div className="space-y-1.5">
                                <p className="font-medium">
                                    {t('No projects yet.')}
                                </p>
                                <p className="max-w-[440px] text-sm text-muted-foreground">
                                    {canCreateProject
                                        ? t(
                                              'Create a project for each app or website you translate.',
                                          )
                                        : t(
                                              'Ask a team owner or admin to create the first project.',
                                          )}
                                </p>
                            </div>
                            {currentTeam && canCreateProject && (
                                <CreateProjectModal teamSlug={currentTeam.slug}>
                                    <Button>
                                        <Plus />
                                        {t('New project')}
                                    </Button>
                                </CreateProjectModal>
                            )}
                        </div>
                    )}
                </section>

                <section className="mt-12">
                    <h2 className="text-[15px] font-semibold tracking-[-0.01em]">
                        {t('Set up your workspace')}
                    </h2>
                    <ul className="mt-4 grid gap-3 md:grid-cols-3">
                        {steps.map((step) => (
                            <li key={step.title}>
                                <Link
                                    href={step.href}
                                    className="group flex h-full flex-col gap-3 rounded-xl border bg-card p-5 transition-colors hover:border-brand/40"
                                >
                                    <div className="flex items-center justify-between">
                                        <step.icon className="size-5 text-brand" />
                                        {step.status && (
                                            <span
                                                className={cn(
                                                    'flex items-center gap-1.5 font-mono text-[11px]',
                                                    step.status.done
                                                        ? 'text-approved'
                                                        : 'text-muted-foreground',
                                                )}
                                            >
                                                <span
                                                    className={cn(
                                                        'size-1.5 rounded-full',
                                                        step.status.done
                                                            ? 'bg-approved'
                                                            : 'bg-muted-foreground/50',
                                                    )}
                                                />
                                                {t(step.status.label)}
                                            </span>
                                        )}
                                    </div>
                                    <div className="space-y-1">
                                        <p className="font-medium">
                                            {t(step.title)}
                                        </p>
                                        <p className="text-sm leading-5 text-muted-foreground">
                                            {t(step.body)}
                                        </p>
                                    </div>
                                    <ArrowRight className="mt-auto size-4 text-muted-foreground transition-transform group-hover:translate-x-0.5 group-hover:text-foreground" />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </section>
            </div>
        </>
    );
}

Dashboard.layout = (props: { currentTeam?: { slug: string } | null }) => ({
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: props.currentTeam ? dashboard(props.currentTeam.slug) : '/',
        },
    ],
});
