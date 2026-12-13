import { useTranslations } from '@/hooks/use-translations';

export const REPOSITORY = 'https://github.com/joaomarcosns/locally';

export default function SiteFooter() {
    const t = useTranslations();

    return (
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
    );
}
