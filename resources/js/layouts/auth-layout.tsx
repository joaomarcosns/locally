import { Link, usePage } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import AuthShowcase from '@/components/auth-showcase';
import { useTranslations } from '@/hooks/use-translations';
import { home, login, register } from '@/routes';
import type { AuthLayoutProps, TeamInvitationContext } from '@/types';

const SWITCH = {
    register: {
        question: 'New to Locally?',
        label: 'Create an account',
        short: 'Sign up',
    },
    login: {
        question: 'Already have an account?',
        label: 'Log in',
        short: 'Log in',
    },
    back: {
        question: 'Remembered it?',
        label: 'Back to log in',
        short: 'Log in',
    },
} as const;

const REPOSITORY = 'https://github.com/joaomarcosns/locally';

export default function AuthLayout({
    children,
    eyebrow,
    title = '',
    description = '',
    switchTo,
}: AuthLayoutProps) {
    const t = useTranslations();
    const { teamInvitation } = usePage<{
        teamInvitation?: TeamInvitationContext | null;
    }>().props;
    // Keep a pending team invitation when moving between log in and sign up.
    const query = { query: { invitation: teamInvitation?.code } };
    const link = switchTo ? SWITCH[switchTo] : null;

    return (
        <div className="flex min-h-svh flex-col bg-background text-foreground">
            <header className="flex items-center justify-between border-b border-border/70 px-6 py-4 lg:px-14 lg:py-5">
                <Link
                    href={home()}
                    className="flex items-center gap-2 rounded-md"
                >
                    <AppLogoIcon className="size-7 text-brand" />
                    <span className="text-[19px] font-medium tracking-[-0.01em]">
                        locally
                    </span>
                </Link>
                {link && (
                    <p className="flex items-center gap-1.5 text-[13px]">
                        <span className="hidden text-muted-foreground sm:inline">
                            {t(link.question)}
                        </span>
                        <Link
                            href={
                                switchTo === 'register'
                                    ? register(query)
                                    : login(query)
                            }
                            className="inline-flex items-center gap-1.5 font-medium underline-offset-4 hover:underline"
                            data-test="auth-switch-link"
                        >
                            <span className="hidden sm:inline">
                                {t(link.label)}
                            </span>
                            <span className="sm:hidden">{t(link.short)}</span>
                            <ArrowRight className="size-3.5" />
                        </Link>
                    </p>
                )}
            </header>

            <div className="flex flex-1">
                <main className="flex w-full flex-col px-6 pt-10 pb-12 lg:w-[640px] lg:shrink-0 lg:justify-center lg:py-16 lg:pr-24 lg:pl-[120px]">
                    <div className="w-full sm:mx-auto sm:max-w-[400px] lg:mx-0">
                        <div className="mb-8 flex flex-col gap-2.5">
                            {eyebrow && (
                                <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                                    {t(eyebrow)}
                                </p>
                            )}
                            <h1 className="font-display text-[30px] leading-[34px] font-semibold tracking-[-0.025em] lg:text-[38px] lg:leading-[42px]">
                                {t(title)}
                            </h1>
                            {description && (
                                <p className="text-sm leading-[21px] text-muted-foreground lg:text-[15px] lg:leading-[22px]">
                                    {t(description)}
                                </p>
                            )}
                        </div>
                        {children}
                    </div>
                </main>

                <AuthShowcase />
            </div>

            <footer className="flex items-center justify-between border-t border-border/70 px-6 py-4 lg:px-14">
                <p className="font-mono text-[11px] tracking-[0.06em] text-muted-foreground/80 uppercase">
                    <span className="sm:hidden">{t('Open source · MIT')}</span>
                    <span className="hidden sm:inline">
                        {t('Open source · Self-hostable · MIT')}
                    </span>
                </p>
                <nav className="flex gap-4 text-[12.5px] text-muted-foreground lg:gap-6">
                    <a
                        href={`${REPOSITORY}/tree/main/docs`}
                        className="hover:text-foreground"
                    >
                        {t('Docs')}
                    </a>
                    <a
                        href={`${REPOSITORY}/blob/main/docs/api/README.md`}
                        className="hover:text-foreground"
                    >
                        API
                    </a>
                    <a href={REPOSITORY} className="hover:text-foreground">
                        GitHub
                    </a>
                </nav>
            </footer>
        </div>
    );
}
