import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';

// Sample content: what a project looks like in Locally. A leading "?" marks a string in review; null is missing.
const LOCALES = ['en', 'pt-BR', 'ja', 'de'] as const;
const ROWS: [string, ...(string | null)[]][] = [
    ['checkout.button.pay', 'Pay', 'Pagar', '支払う', 'Bezahlen'],
    ['checkout.total', 'Total', 'Total', '合計', 'Gesamt'],
    [
        'cart.empty.title',
        'Your cart is empty',
        'Seu carrinho está vazio',
        'カートは空です',
        null,
    ],
    ['auth.login.title', 'Log in', 'Entrar', 'ログイン', 'Anmelden'],
    [
        'profile.save',
        'Save changes',
        'Salvar alterações',
        '?変更を保存',
        'Speichern',
    ],
    [
        'order.shipped',
        'Order shipped',
        'Pedido enviado',
        '発送しました',
        'Versendet',
    ],
    [
        'errors.network',
        'Check your connection',
        '?Verifique a conexão',
        null,
        'Verbindung prüfen',
    ],
];

/**
 * A static translation table. Fixed columns bleed past the edge (auth showcase); fluid columns share the width.
 */
export default function TranslationSheet({
    fluid = false,
    className,
}: {
    fluid?: boolean;
    className?: string;
}) {
    const t = useTranslations();
    const grid = {
        gridTemplateColumns: fluid
            ? 'minmax(190px, 1.2fr) repeat(4, minmax(140px, 1fr))'
            : '210px 200px 220px 170px 190px',
    };

    return (
        <div
            className={cn(
                'shrink-0 overflow-hidden rounded-xl border bg-card',
                fluid ? 'min-w-[900px]' : 'w-[990px]',
                className,
            )}
        >
            <div
                className="grid h-9 bg-muted/60 font-mono text-[11px] tracking-[0.04em] text-muted-foreground"
                style={grid}
            >
                {[t('Key'), ...LOCALES].map((label, i) => (
                    <div
                        key={label}
                        className={cn(
                            'flex items-center px-4',
                            i === 0 ? 'uppercase' : 'border-l border-border/70',
                        )}
                    >
                        {label}
                    </div>
                ))}
            </div>
            {ROWS.map(([key, ...values]) => (
                <div
                    key={key}
                    className="grid h-[46px] border-t border-border/70"
                    style={grid}
                >
                    <div className="flex items-center px-4 font-mono text-[12.5px]">
                        {key}
                    </div>
                    {values.map((value, i) => (
                        <div
                            key={LOCALES[i]}
                            lang={LOCALES[i]}
                            className={cn(
                                'flex items-center gap-2 border-l border-border/70 px-4 text-[13.5px]',
                                value === null && 'bg-missing-soft',
                                key === 'checkout.button.pay' &&
                                    LOCALES[i] === 'pt-BR' &&
                                    'bg-brand-soft/60 ring-[1.5px] ring-brand ring-inset',
                            )}
                        >
                            {value === null ? (
                                <span className="font-mono text-[11.5px] text-missing">
                                    {t('missing')}
                                </span>
                            ) : (
                                <>
                                    <span
                                        className={cn(
                                            'size-1.5 shrink-0 rounded-full',
                                            value.startsWith('?')
                                                ? 'bg-review'
                                                : 'bg-approved',
                                        )}
                                    />
                                    {value.replace(/^\?/, '')}
                                </>
                            )}
                        </div>
                    ))}
                </div>
            ))}
        </div>
    );
}
