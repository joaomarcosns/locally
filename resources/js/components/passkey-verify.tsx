import type { UrlMethodPair } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';

type Props = {
    routes?: {
        options: UrlMethodPair;
        submit: UrlMethodPair;
    };
    /** English keys, translated here. */
    label?: string;
    loadingLabel?: string;
    separator?: string;
    /** Above the form (separator after the button) or below it (separator before). */
    placement?: 'top' | 'bottom';
};

export default function PasskeyVerify({
    routes,
    label = 'Sign in with a passkey',
    loadingLabel = 'Authenticating...',
    separator,
    placement = 'top',
}: Props = {}) {
    const t = useTranslations();
    const { verify, isLoading, error, isSupported } = usePasskeyVerify({
        ...(routes && {
            routes: {
                options: routes.options.url,
                submit: routes.submit.url,
            },
        }),
        onSuccess: (response) => {
            router.visit(response.redirect ?? '/dashboard');
        },
    });

    if (!isSupported) {
        return null;
    }

    const divider = (
        <div className="relative my-6">
            <div className="absolute inset-0 flex items-center">
                <Separator className="w-full" />
            </div>
            <div className="relative flex justify-center font-mono text-[11px] tracking-[0.08em] uppercase">
                <span className="bg-background px-3 text-muted-foreground/80">
                    {t(
                        separator ??
                            (placement === 'top'
                                ? 'Or continue with email'
                                : 'or'),
                    )}
                </span>
            </div>
        </div>
    );

    return (
        <>
            {placement === 'bottom' && divider}
            <div className="grid gap-2">
                <Button
                    type="button"
                    variant="outline"
                    className="h-11 w-full"
                    onClick={verify}
                    disabled={isLoading}
                >
                    {isLoading ? <Spinner /> : <KeyRound className="h-4 w-4" />}
                    {t(isLoading ? loadingLabel : label)}
                </Button>
                {error && (
                    <InputError message={error} className="text-center" />
                )}
            </div>
            {placement === 'top' && divider}
        </>
    );
}
