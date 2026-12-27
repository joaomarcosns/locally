import { Link, usePage } from '@inertiajs/react';
import {
    Activity,
    BookOpen,
    FolderGit2,
    FolderKanban,
    LayoutGrid,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { REPOSITORY } from '@/components/site-footer';
import { TeamSwitcher } from '@/components/team-switcher';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { show as docs } from '@/routes/docs';
import { index as projects } from '@/routes/projects';
import { activity as teamActivity } from '@/routes/team';
import type { NavItem } from '@/types';

export function AppSidebar() {
    const page = usePage();
    const dashboardUrl = page.props.currentTeam
        ? dashboard(page.props.currentTeam.slug)
        : '/';

    const mainNavItems: NavItem[] = [
        {
            title: 'Dashboard',
            href: dashboardUrl,
            icon: LayoutGrid,
        },
        ...(page.props.currentTeam
            ? [
                  {
                      title: 'Projects',
                      href: projects(page.props.currentTeam.slug),
                      icon: FolderKanban,
                      isActive: page.url.includes('/projects'),
                  },
              ]
            : []),
        // The team-wide feed is for owners and admins; the route returns 403 to members.
        ...(page.props.currentTeam?.role === 'owner' ||
        page.props.currentTeam?.role === 'admin'
            ? [
                  {
                      title: 'Team activity',
                      href: teamActivity(page.props.currentTeam.slug),
                      icon: Activity,
                  },
              ]
            : []),
    ];

    const footerNavItems: NavItem[] = [
        {
            title: 'GitHub',
            href: REPOSITORY,
            icon: FolderGit2,
        },
        {
            title: 'Docs',
            href: docs(),
            icon: BookOpen,
        },
    ];

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboardUrl} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <TeamSwitcher />
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
