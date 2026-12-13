import TranslationSheet from '@/components/translation-sheet';
import { useTranslations } from '@/hooks/use-translations';

export default function AuthShowcase() {
    const t = useTranslations();

    return (
        <aside
            aria-hidden="true"
            className="hidden min-w-0 flex-1 flex-col gap-10 overflow-hidden border-l border-border/70 pt-[88px] pl-[72px] lg:flex"
        >
            <div className="flex flex-col gap-3.5">
                <p className="font-display text-[40px] leading-[46px] font-medium tracking-[-0.025em]">
                    {t('Translations,')}
                    <br />
                    <span className="text-muted-foreground/70">
                        {t('close to your code.')}
                    </span>
                </p>
                <p className="max-w-[470px] text-[15px] leading-[22px] text-muted-foreground">
                    {t(
                        'Keys, locales, reviews and a full audit trail, shipped to your apps through one API.',
                    )}
                </p>
            </div>

            <TranslationSheet />

            <p className="flex items-center gap-3.5 font-mono text-xs text-muted-foreground">
                <span className="size-1.5 rounded-full bg-approved" />
                <span className="opacity-70">14:02</span>
                <span className="text-foreground">ana</span>
                <span className="text-approved">{t('approved')}</span>
                <span className="text-foreground">checkout.button.pay</span>
                <span>pt-BR</span>
                <span className="opacity-70">v7 → v8</span>
            </p>
        </aside>
    );
}
