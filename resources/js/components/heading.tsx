import { useTranslations } from '@/hooks/use-translations';

/** Section heading. Title and description are English keys; they are translated here. */
export default function Heading({
    title,
    description,
    variant = 'default',
}: {
    title: string;
    description?: string;
    variant?: 'default' | 'small';
}) {
    const t = useTranslations();

    return (
        <header className={variant === 'small' ? '' : 'mb-8 space-y-1.5'}>
            <h2
                className={
                    variant === 'small'
                        ? 'mb-1 text-[15px] font-semibold tracking-[-0.01em]'
                        : 'font-display text-[28px] leading-[34px] font-semibold tracking-[-0.025em]'
                }
            >
                {t(title)}
            </h2>
            {description && (
                <p className="text-sm text-muted-foreground">
                    {t(description)}
                </p>
            )}
        </header>
    );
}
