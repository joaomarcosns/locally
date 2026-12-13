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
const GRID = { gridTemplateColumns: '210px 200px 220px 170px 190px' };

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

            <div className="w-[990px] shrink-0 overflow-hidden rounded-xl border bg-card">
                <div
                    className="grid h-9 bg-muted/60 font-mono text-[11px] tracking-[0.04em] text-muted-foreground"
                    style={GRID}
                >
                    {[t('Key'), ...LOCALES].map((label, i) => (
                        <div
                            key={label}
                            className={cn(
                                'flex items-center px-4',
                                i === 0
                                    ? 'uppercase'
                                    : 'border-l border-border/70',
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
                        style={GRID}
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
