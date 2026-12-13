import { Form, Head, Link } from '@inertiajs/react';
import { ArrowLeft, Mail } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { login } from '@/routes';
import { email } from '@/routes/password';

export default function ForgotPassword({ status }: { status?: string }) {
    const t = useTranslations();

    return (
        <>
            <Head title={t('Forgot password')} />

            <Form {...email.form()} className="flex flex-col gap-5">
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="email">{t('Email address')}</Label>
                            <Input
                                id="email"
                                type="email"
                                name="email"
                                autoComplete="email"
                                autoFocus
                                placeholder="email@example.com"
                                aria-invalid={!!errors.email}
                                className="h-11 bg-card"
                            />
                            <InputError message={errors.email} />
                        </div>

                        <Button
                            className="h-11 w-full"
                            disabled={processing}
                            data-test="email-password-reset-link-button"
                        >
                            {processing && <Spinner />}
                            {t('Email me a reset link')}
                        </Button>
                    </>
                )}
            </Form>

            {status && (
                <div
                    role="status"
                    className="mt-5 flex gap-2.5 rounded-lg border border-approved/30 bg-approved/10 px-3.5 py-3 text-[13px] leading-[19px]"
                >
                    <Mail className="mt-px size-4 shrink-0 text-approved" />
                    {status}
                </div>
            )}

            <Link
                href={login()}
                className="mt-6 inline-flex items-center gap-1.5 text-[13px] font-medium text-muted-foreground hover:text-foreground"
            >
                <ArrowLeft className="size-3.5" />
                {t('Back to log in')}
            </Link>
        </>
    );
}

ForgotPassword.layout = {
    eyebrow: 'Forgot password',
    title: 'Reset your password.',
    description:
        'Enter the email you sign in with. We will send you a link to choose a new password.',
    switchTo: 'back',
};
