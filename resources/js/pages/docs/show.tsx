import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, ExternalLink } from 'lucide-react';
import { useEffect, useRef } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import SiteFooter, { REPOSITORY } from '@/components/site-footer';
import { Button } from '@/components/ui/button';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import { dashboard, home, login } from '@/routes';
import { show } from '@/routes/docs';

type DocLink = { slug: string; title: string };

type Props = {
    page: {
        slug: string;
        title: string;
        source: string;
        html: string;
        toc: { id: string; title: string }[];
    };
    nav: (DocLink & { section: string })[];
    previous: DocLink | null;
    next: DocLink | null;
};

export default function DocsShow({ page, nav, previous, next }: Props) {
    const t = useTranslations();
    const { auth, currentTeam } = usePage().props;
    const content = useRef<HTMLDivElement>(null);
    const sections = [...new Set(nav.map((item) => item.section))];

    // Code blocks come from server-rendered Markdown, so the copy buttons are added to them here.
    useEffect(() => {
        const root = content.current;

        if (!root) {
            return;
        }

        const buttons = [...root.querySelectorAll('pre')].map((pre) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'copy-code';
            button.textContent = t('Copy');
            button.addEventListener('click', () => {
                void navigator.clipboard.writeText(
                    pre.querySelector('code')?.textContent ?? '',
                );
                button.textContent = t('Copied');
                window.setTimeout(() => (button.textContent = t('Copy')), 1500);
            });
            pre.append(button);

            return button;
        });

        return () => buttons.forEach((button) => button.remove());
    }, [page.slug, t]);

    return (
        <div className="flex min-h-svh flex-col bg-background text-foreground">
            <Head title={`${page.title} · ${t('Documentation')}`} />

            <header className="sticky top-0 z-20 flex items-center justify-between border-b border-border/70 bg-background/90 px-6 py-3.5 backdrop-blur lg:px-10">
                <div className="flex items-center gap-3">
                    <Link href={home()} className="flex items-center gap-2">
                        <AppLogoIcon className="size-6 text-brand" />
                        <span className="text-[17px] font-medium tracking-[-0.01em]">
                            locally
                        </span>
                    </Link>
                    <span className="text-muted-foreground/50">/</span>
                    <Link href={show()} className="text-[14px] font-medium">
                        {t('Documentation')}
                    </Link>
                </div>
                <div className="flex items-center gap-2">
                    <Button
                        asChild
                        variant="ghost"
                        className="hidden h-9 sm:inline-flex"
                    >
                        <a href={REPOSITORY}>GitHub</a>
                    </Button>
                    {auth.user ? (
                        <Button asChild className="h-9">
                            <Link
                                href={
                                    currentTeam
                                        ? dashboard(currentTeam.slug)
                                        : home()
                                }
                            >
                                {t('Dashboard')}
                            </Link>
                        </Button>
                    ) : (
                        <Button asChild className="h-9">
                            <Link href={login()}>{t('Log in')}</Link>
                        </Button>
                    )}
                </div>
            </header>

            <div className="mx-auto flex w-full max-w-[1320px] flex-1 gap-10 px-6 lg:px-10">
                <aside className="hidden w-56 shrink-0 lg:block">
                    <nav className="sticky top-[61px] max-h-[calc(100svh-61px)] overflow-y-auto py-8">
                        {sections.map((section) => (
                            <div key={section} className="mb-6">
                                <p className="mb-2 px-2 font-mono text-[10.5px] font-medium tracking-[0.08em] text-muted-foreground uppercase">
                                    {section}
                                </p>
                                <ul className="space-y-0.5">
                                    {nav
                                        .filter(
                                            (item) => item.section === section,
                                        )
                                        .map((item) => (
                                            <li key={item.slug}>
                                                <Link
                                                    href={show(item.slug)}
                                                    className={cn(
                                                        'block rounded-md px-2 py-1.5 text-[13.5px] text-muted-foreground hover:bg-muted hover:text-foreground',
                                                        item.slug ===
                                                            page.slug &&
                                                            'bg-brand/10 font-medium text-brand hover:bg-brand/10 hover:text-brand',
                                                    )}
                                                >
                                                    {item.title}
                                                </Link>
                                            </li>
                                        ))}
                                </ul>
                            </div>
                        ))}
                    </nav>
                </aside>

                <main className="min-w-0 flex-1 py-8 lg:py-10">
                    <nav
                        aria-label={t('Documentation')}
                        className="-mx-1 mb-6 flex gap-1 overflow-x-auto pb-1 lg:hidden"
                    >
                        {nav.map((item) => (
                            <Link
                                key={item.slug}
                                href={show(item.slug)}
                                className={cn(
                                    'shrink-0 rounded-full border px-3 py-1 text-[13px] text-muted-foreground',
                                    item.slug === page.slug &&
                                        'border-brand/40 bg-brand/10 text-brand',
                                )}
                            >
                                {item.title}
                            </Link>
                        ))}
                    </nav>

                    <article
                        ref={content}
                        className="docs-content max-w-[780px]"
                        dangerouslySetInnerHTML={{ __html: page.html }}
                    />

                    <div className="mt-14 grid max-w-[780px] gap-3 border-t border-border/70 pt-6 sm:grid-cols-2">
                        {previous ? (
                            <Link
                                href={show(previous.slug)}
                                className="group rounded-lg border p-4 hover:border-brand/40"
                            >
                                <span className="flex items-center gap-1 text-[12px] text-muted-foreground">
                                    <ArrowLeft className="size-3.5" />
                                    {t('Previous')}
                                </span>
                                <span className="mt-1 block font-medium group-hover:text-brand">
                                    {previous.title}
                                </span>
                            </Link>
                        ) : (
                            <span />
                        )}
                        {next && (
                            <Link
                                href={show(next.slug)}
                                className="group rounded-lg border p-4 text-right hover:border-brand/40"
                            >
                                <span className="flex items-center justify-end gap-1 text-[12px] text-muted-foreground">
                                    {t('Next')}
                                    <ArrowRight className="size-3.5" />
                                </span>
                                <span className="mt-1 block font-medium group-hover:text-brand">
                                    {next.title}
                                </span>
                            </Link>
                        )}
                    </div>

                    <a
                        href={page.source}
                        className="mt-6 inline-flex items-center gap-1 text-[12.5px] text-muted-foreground hover:text-foreground"
                    >
                        {t('Edit this page on GitHub')}
                        <ExternalLink className="size-3" />
                    </a>
                </main>

                {page.toc.length > 1 && (
                    <aside className="hidden w-52 shrink-0 xl:block">
                        <nav className="sticky top-[61px] py-10">
                            <p className="mb-3 font-mono text-[10.5px] font-medium tracking-[0.08em] text-muted-foreground uppercase">
                                {t('On this page')}
                            </p>
                            <ul className="space-y-2 border-l border-border/70">
                                {page.toc.map((item) => (
                                    <li key={item.id}>
                                        <a
                                            href={`#${item.id}`}
                                            className="-ml-px block border-l border-transparent pl-3 text-[13px] text-muted-foreground hover:border-foreground/40 hover:text-foreground"
                                        >
                                            {item.title}
                                        </a>
                                    </li>
                                ))}
                            </ul>
                        </nav>
                    </aside>
                )}
            </div>

            <SiteFooter />
        </div>
    );
}
