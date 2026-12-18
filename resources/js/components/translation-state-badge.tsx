import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import type { TranslationState } from '@/types';

const DOT: Record<TranslationState | 'missing', string> = {
    missing: 'border border-missing bg-transparent',
    draft: 'bg-review',
    approved: 'bg-approved',
    outdated: 'bg-missing',
};

const LABEL: Record<TranslationState | 'missing', string> = {
    missing: 'Missing',
    draft: 'Draft',
    approved: 'Approved',
    outdated: 'Outdated',
};

export default function TranslationStateBadge({
    state,
}: {
    state: TranslationState | 'missing';
}) {
    const t = useTranslations();

    return (
        <span className="inline-flex items-center gap-1.5 text-xs whitespace-nowrap text-muted-foreground">
            <span className={cn('size-2 rounded-full', DOT[state])} />
            {t(LABEL[state])}
        </span>
    );
}
