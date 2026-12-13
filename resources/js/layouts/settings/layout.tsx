import { Link } from '@inertiajs/react';
import { Palette, ShieldCheck, UserRound, UsersRound } from 'lucide-react';
import { useEffect, useRef } from 'react';
import type { PropsWithChildren } from 'react';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useTranslations } from '@/hooks/use-translations';
import { cn, toUrl } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import { index as teams } from '@/routes/teams';
import type { NavItem } from '@/types';

const sidebarNavItems: NavItem[] = [
    { title: 'Profile', href: edit(), icon: UserRound },
    { title: 'Security', href: editSecurity(), icon: ShieldCheck },
    { title: 'Teams', href: teams(), icon: UsersRound },
    { title: 'Appearance', href: editAppearance(), icon: Palette },
];

export default function SettingsLayout({ children }: PropsWithChildren) {
    const { isCurrentOrParentUrl } = useCurrentUrl();
    const t = useTranslations();
    const nav = useRef<HTMLElement>(null);

    // On narrow screens the tabs scroll sideways; keep the current one visible.
    useEffect(() => {
        nav.current
            ?.querySelector('[aria-current="page"]')
            ?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, []);

    return (
        <div className="mx-auto w-full max-w-[1080px] px-5 py-8 lg:px-10 lg:py-12">
            <header className="mb-8 space-y-1.5 lg:mb-10">
                <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                    {t('Account')}
                </p>
                <h1 className="font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em] lg:text-[34px] lg:leading-[40px]">
                    {t('Settings')}
                </h1>
                <p className="text-sm text-muted-foreground">
                    {t('Manage your profile, security, teams, and appearance.')}
                </p>
            </header>

            <div className="flex flex-col gap-8 lg:flex-row lg:gap-14">
                <nav
                    ref={nav}
                    aria-label={t('Settings')}
                    className="-mx-5 flex shrink-0 [scrollbar-width:none] gap-1 overflow-x-auto border-b border-border/70 px-5 lg:mx-0 lg:w-48 lg:flex-col lg:overflow-visible lg:border-0 lg:px-0"
                >
                    {sidebarNavItems.map((item) => {
                        const active = isCurrentOrParentUrl(item.href);

                        return (
                            <Link
                                key={toUrl(item.href)}
                                href={item.href}
                                aria-current={active ? 'page' : undefined}
                                className={cn(
                                    'flex shrink-0 items-center gap-2.5 border-b-2 px-3 py-2.5 text-sm font-medium transition-colors lg:rounded-md lg:border-b-0 lg:py-2',
                                    active
                                        ? 'border-brand text-foreground lg:bg-muted'
                                        : 'border-transparent text-muted-foreground hover:text-foreground lg:hover:bg-muted/60',
                                )}
                            >
                                {item.icon && (
                                    <item.icon
                                        className={cn(
                                            'size-4',
                                            active && 'text-brand',
                                        )}
                                    />
                                )}
                                {t(item.title)}
                            </Link>
                        );
                    })}
                </nav>

                <div className="min-w-0 flex-1 lg:max-w-2xl">
                    <section className="space-y-12 [&>:not(.sr-only)~*]:border-t [&>:not(.sr-only)~*]:border-border/70 [&>:not(.sr-only)~*]:pt-12">
                        {children}
                    </section>
                </div>
            </div>
        </div>
    );
}
