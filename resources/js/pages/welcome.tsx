import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import SiteFooter, { REPOSITORY } from '@/components/site-footer';
import TranslationSheet from '@/components/translation-sheet';
import { Button } from '@/components/ui/button';
import { useTranslations } from '@/hooks/use-translations';
import { dashboard, home, login, register } from '@/routes';

const STEPS = [
    [
        'Store keys',
        'Push keys from your codebase with the API or your CI. Namespaces keep each screen tidy.',
    ],
    [
        'Translate and review',
        'Translators work per locale. Reviewers approve before anything reaches your users.',
    ],
    [
        'Ship',
        'Apps and build steps pull approved strings for every locale through one API.',
    ],
] as const;

const FEATURES = [
    [
        'Locales and namespaces',
        'Any BCP 47 locale, keys grouped by screen or module, one base locale per project.',
    ],
    [
        'Review before it ships',
        'Strings move from draft to reviewed to approved. Exports include approved strings by default.',
    ],
    [
        'Immutable audit log',
        'Every change records who, when, before, and after. Events are never edited or deleted.',
    ],
    [
        'Scoped API tokens',
        'One project per token, the smallest set of scopes, shown once and easy to revoke.',
    ],
    [
        'No silent overwrites',
        'Writes carry the version they read. A conflict comes back with the current value instead.',
    ],
    [
        'Yours to host',
        'MIT licensed. Run it on your own servers with MongoDB and Redis.',
    ],
] as const;

const CONTAINER = 'mx-auto w-full max-w-[1240px] px-6 lg:px-14';

export default function Welcome() {
    const t = useTranslations();
    const { auth, currentTeam } = usePage().props;
    const start = auth.user
        ? currentTeam
            ? dashboard(currentTeam.slug)
            : home()
        : register();

    return (
        <div className="flex min-h-svh flex-col bg-background text-foreground">
            <Head title={t('Translation management, close to your code')} />

            <header className="flex items-center justify-between border-b border-border/70 px-6 py-4 lg:px-14 lg:py-5">
                <div className="flex items-center gap-10">
                    <Link href={home()} className="flex items-center gap-2">
                        <AppLogoIcon className="size-7 text-brand" />
                        <span className="text-[19px] font-medium tracking-[-0.01em]">
                            locally
                        </span>
                    </Link>
                    <nav className="hidden gap-7 text-[13.5px] text-muted-foreground md:flex">
                        <a
                            href="#how-it-works"
                            className="hover:text-foreground"
                        >
                            {t('How it works')}
                        </a>
                        <a href="#features" className="hover:text-foreground">
                            {t('Features')}
                        </a>
                        <a
                            href={`${REPOSITORY}/tree/main/docs`}
                            className="hover:text-foreground"
                        >
                            {t('Docs')}
                        </a>
                        <a href={REPOSITORY} className="hover:text-foreground">
                            GitHub
                        </a>
                    </nav>
                </div>
                <div className="flex items-center gap-2">
                    {auth.user ? (
                        <Button asChild className="h-9">
                            <Link href={start}>{t('Dashboard')}</Link>
                        </Button>
                    ) : (
                        <>
                            <Button asChild variant="ghost" className="h-9">
                                <Link href={login()}>{t('Log in')}</Link>
                            </Button>
                            <Button asChild className="h-9">
                                <Link href={register()}>
                                    {t('Get started')}
                                </Link>
                            </Button>
                        </>
                    )}
                </div>
            </header>

            <main className="flex-1">
                {/* Hero */}
                <section
                    className={`${CONTAINER} pt-16 pb-14 lg:pt-28 lg:pb-20`}
                >
                    <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                        {t('Open source translation management')}
                    </p>
                    <h1 className="mt-5 max-w-[820px] font-display text-[44px] leading-[48px] font-semibold tracking-[-0.03em] sm:text-[56px] sm:leading-[60px] lg:text-[72px] lg:leading-[74px]">
                        {t('Translations,')}
                        <br />
                        <span className="text-muted-foreground/70">
                            {t('close to your code.')}
                        </span>
                    </h1>
                    <p className="mt-6 max-w-[560px] text-base leading-[26px] text-muted-foreground lg:text-lg lg:leading-[28px]">
                        {t(
                            "Locally keeps your app's strings in one place. Translate them per locale, review them, and ship them to your apps through one API.",
                        )}
                    </p>
                    <div className="mt-9 flex flex-wrap items-center gap-3">
                        <Button asChild className="h-11 px-5">
                            <Link href={start}>
                                {auth.user
                                    ? t('Open dashboard')
                                    : t('Get started')}
                                <ArrowRight />
                            </Link>
                        </Button>
                        <Button asChild variant="outline" className="h-11 px-5">
                            <a href={`${REPOSITORY}/tree/main/docs`}>
                                {t('Read the docs')}
                            </a>
                        </Button>
                    </div>
                    <p className="mt-6 text-[13px] leading-5 text-muted-foreground">
                        <span className="mr-2 inline-block size-1.5 rounded-full bg-review align-middle" />
                        {t(
                            'Early development: the editor and the API are being built in the open.',
                        )}{' '}
                        <a
                            href={REPOSITORY}
                            className="font-medium text-foreground underline-offset-4 hover:underline"
                        >
                            {t('Follow on GitHub')}
                        </a>
                    </p>
                </section>

                {/* Product */}
                <section
                    className={`${CONTAINER} pb-20 lg:pb-28`}
                    aria-hidden="true"
                >
                    <div className="overflow-x-auto rounded-xl">
                        <div className="min-w-[900px] overflow-hidden rounded-xl border bg-card">
                            <div className="flex items-center justify-between border-b border-border/70 px-4 py-3">
                                <div className="flex items-center gap-3 font-mono text-[12px]">
                                    <span className="text-foreground">
                                        checkout-app
                                    </span>
                                    <span className="text-muted-foreground/60">
                                        /
                                    </span>
                                    <span className="text-muted-foreground">
                                        checkout
                                    </span>
                                </div>
                                <div className="flex items-center gap-2 font-mono text-[11px]">
                                    <span className="rounded-md bg-muted px-2 py-1 text-foreground">
                                        {t('All')} · 7
                                    </span>
                                    <span className="rounded-md px-2 py-1 text-review">
                                        {t('Needs review')} · 2
                                    </span>
                                    <span className="rounded-md px-2 py-1 text-missing">
                                        {t('missing')} · 2
                                    </span>
                                </div>
                            </div>
                            <TranslationSheet
                                fluid
                                className="rounded-none border-0"
                            />
                        </div>
                    </div>
                </section>

                {/* How it works */}
                <section
                    id="how-it-works"
                    className="scroll-mt-8 border-t border-border/70"
                >
                    <div className={`${CONTAINER} py-20 lg:py-28`}>
                        <SectionHeading
                            eyebrow={t('How it works')}
                            title={t(
                                'From your code to every locale and back.',
                            )}
                        />
                        <ol className="mt-12 grid gap-10 md:grid-cols-3 md:gap-8">
                            {STEPS.map(([title, body], i) => (
                                <li
                                    key={title}
                                    className="border-t border-border pt-6"
                                >
                                    <span className="font-mono text-xs text-brand">
                                        0{i + 1}
                                    </span>
                                    <h3 className="mt-3 text-lg font-semibold tracking-[-0.01em]">
                                        {t(title)}
                                    </h3>
                                    <p className="mt-2 text-[15px] leading-6 text-muted-foreground">
                                        {t(body)}
                                    </p>
                                </li>
                            ))}
                        </ol>
                    </div>
                </section>

                {/* Features */}
                <section
                    id="features"
                    className="scroll-mt-8 border-t border-border/70"
                >
                    <div className={`${CONTAINER} py-20 lg:py-28`}>
                        <SectionHeading
                            eyebrow={t('Features')}
                            title={t('Calm tools for careful teams.')}
                        />
                        <div className="mt-12 grid overflow-hidden rounded-xl border sm:grid-cols-2 lg:grid-cols-3">
                            {FEATURES.map(([title, body]) => (
                                <div
                                    key={title}
                                    className="-mt-px -ml-px border-t border-l border-border/70 bg-card p-7"
                                >
                                    <h3 className="text-base font-semibold tracking-[-0.01em]">
                                        {t(title)}
                                    </h3>
                                    <p className="mt-2 text-[14.5px] leading-6 text-muted-foreground">
                                        {t(body)}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </div>
                </section>

                {/* API */}
                <section className="border-t border-border/70">
                    <div
                        className={`${CONTAINER} grid gap-12 py-20 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)] lg:items-center lg:py-28`}
                    >
                        <div>
                            <SectionHeading
                                eyebrow="API"
                                title={t('Built for your pipeline.')}
                            />
                            <p className="mt-5 max-w-[440px] text-[15px] leading-6 text-muted-foreground">
                                {t(
                                    'Push new keys from CI and pull approved translations for every locale over plain HTTP. No SDK required.',
                                )}
                            </p>
                            <ul className="mt-6 flex flex-wrap gap-2 font-mono text-[11.5px] text-muted-foreground">
                                {[
                                    'json',
                                    'json-flat',
                                    'android-xml',
                                    'apple-strings',
                                    'xliff',
                                ].map((format) => (
                                    <li
                                        key={format}
                                        className="rounded-md border px-2 py-1"
                                    >
                                        {format}
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <pre className="overflow-x-auto rounded-xl border bg-card p-5 font-mono text-[12.5px] leading-[21px]">
                            <code>
                                <span className="text-muted-foreground">
                                    # {t('Push keys added in this commit')}
                                </span>
                                {'\n'}curl -X POST{' '}
                                <span className="text-brand">
                                    "$LOCALLY/api/v1/projects/checkout-app/imports"
                                </span>{' '}
                                \{'\n  '}-H{' '}
                                <span className="text-brand">
                                    "Authorization: Bearer $LOCALLY_TOKEN"
                                </span>{' '}
                                \{'\n  '}-F file=@lang/en.json -F locale=en -F
                                mode=add_missing{'\n\n'}
                                <span className="text-muted-foreground">
                                    # {t('Pull approved translations')}
                                </span>
                                {'\n'}curl{' '}
                                <span className="text-brand">
                                    "$LOCALLY/api/v1/projects/checkout-app/locales/pt-BR/translations"
                                </span>{' '}
                                \{'\n  '}-H{' '}
                                <span className="text-brand">
                                    "Authorization: Bearer $LOCALLY_TOKEN"
                                </span>{' '}
                                -o lang/pt-BR.json
                            </code>
                        </pre>
                    </div>
                </section>

                {/* Call to action */}
                <section className="border-t border-border/70">
                    <div
                        className={`${CONTAINER} flex flex-col items-start justify-between gap-8 py-20 md:flex-row md:items-end lg:py-24`}
                    >
                        <div>
                            <h2 className="font-display text-[34px] leading-[38px] font-semibold tracking-[-0.025em] lg:text-[44px] lg:leading-[48px]">
                                {t('Give your strings a home.')}
                            </h2>
                            <p className="mt-3 text-[15px] text-muted-foreground">
                                {t(
                                    'Create an account, start a project, and invite your team.',
                                )}
                            </p>
                        </div>
                        <div className="flex gap-3">
                            <Button asChild className="h-11 px-5">
                                <Link href={start}>
                                    {auth.user
                                        ? t('Open dashboard')
                                        : t('Get started')}
                                    <ArrowRight />
                                </Link>
                            </Button>
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 px-5"
                            >
                                <a href={REPOSITORY}>{t('Star on GitHub')}</a>
                            </Button>
                        </div>
                    </div>
                </section>
            </main>

            <SiteFooter />
        </div>
    );
}

function SectionHeading({
    eyebrow,
    title,
}: {
    eyebrow: string;
    title: string;
}) {
    return (
        <div className="flex flex-col gap-3">
            <p className="font-mono text-[11px] font-medium tracking-[0.08em] text-brand uppercase">
                {eyebrow}
            </p>
            <h2 className="max-w-[640px] font-display text-[30px] leading-[36px] font-semibold tracking-[-0.025em] lg:text-[40px] lg:leading-[46px]">
                {title}
            </h2>
        </div>
    );
}
