// Components
import { Form, Head } from '@inertiajs/react';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

export default function VerifyEmail({ status }: { status?: string }) {
    const t = useTranslations();

    return (
        <>
            <Head title={t('Email verification')} />

            {status === 'verification-link-sent' && (
                <div
                    role="status"
                    className="mb-6 rounded-lg border border-approved/30 bg-approved/10 px-3.5 py-3 text-[13px] leading-[19px]"
                >
                    {t(
                        'A new verification link has been sent to the email address you provided during registration.',
                    )}
                </div>
            )}

            <Form {...send.form()} className="flex flex-col gap-5">
                {({ processing }) => (
                    <>
                        <Button disabled={processing} className="h-11 w-full">
                            {processing && <Spinner />}
                            {t('Resend verification email')}
                        </Button>

                        <TextLink
                            href={logout()}
                            className="text-[13px] font-medium text-muted-foreground no-underline hover:text-foreground"
                        >
                            {t('Log out')}
                        </TextLink>
                    </>
                )}
            </Form>
        </>
    );
}

VerifyEmail.layout = {
    eyebrow: 'Verify email',
    title: 'Check your inbox.',
    description:
        'We emailed you a link to confirm your address. Open it to finish setting up your account.',
};
