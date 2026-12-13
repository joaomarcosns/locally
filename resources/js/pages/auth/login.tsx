import { Form, Head } from '@inertiajs/react';
import { CircleAlert } from 'lucide-react';
import InputError from '@/components/input-error';
import PasskeyVerify from '@/components/passkey-verify';
import PasswordInput from '@/components/password-input';
import TeamInvitationAlert from '@/components/team-invitation-alert';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { store } from '@/routes/login';
import { request } from '@/routes/password';
import type { TeamInvitationContext } from '@/types';

type Props = {
    status?: string;
    canResetPassword: boolean;
    teamInvitation?: TeamInvitationContext | null;
};

export default function Login({
    status,
    canResetPassword,
    teamInvitation,
}: Props) {
    const t = useTranslations();

    return (
        <>
            <Head title={t('Log in')} />

            {teamInvitation && (
                <TeamInvitationAlert
                    invitation={teamInvitation}
                    action="Log in"
                />
            )}

            {status && (
                <div className="mb-6 rounded-lg border border-approved/30 bg-approved/10 px-3.5 py-3 text-sm">
                    {status}
                </div>
            )}

            <Form
                {...store.form()}
                resetOnSuccess={['password']}
                className="flex flex-col gap-5"
            >
                {({ processing, errors }) => (
                    <>
                        {errors.email && (
                            <div
                                role="alert"
                                className="flex gap-2.5 rounded-lg border border-destructive/35 bg-missing-soft px-3.5 py-3 text-[13px] leading-[19px]"
                            >
                                <CircleAlert className="mt-px size-4 shrink-0 text-destructive" />
                                {errors.email}
                            </div>
                        )}

                        <div className="grid gap-2">
                            <Label htmlFor="email">{t('Email')}</Label>
                            <Input
                                id="email"
                                type="email"
                                name="email"
                                required
                                autoFocus
                                tabIndex={1}
                                autoComplete="email"
                                placeholder="email@example.com"
                                aria-invalid={!!errors.email}
                                className="h-11 bg-card"
                            />
                        </div>

                        <div className="grid gap-2">
                            <div className="flex items-center">
                                <Label htmlFor="password">
                                    {t('Password')}
                                </Label>
                                {canResetPassword && (
                                    <TextLink
                                        href={request()}
                                        className="ml-auto text-[13px] font-medium text-brand no-underline hover:underline"
                                        tabIndex={5}
                                    >
                                        {t('Forgot password?')}
                                    </TextLink>
                                )}
                            </div>
                            <PasswordInput
                                id="password"
                                name="password"
                                required
                                tabIndex={2}
                                autoComplete="current-password"
                                aria-invalid={!!errors.password}
                                className="h-11 bg-card"
                            />
                            <InputError message={errors.password} />
                        </div>

                        <div className="flex items-center gap-2.5">
                            <Checkbox
                                id="remember"
                                name="remember"
                                tabIndex={3}
                            />
                            <Label
                                htmlFor="remember"
                                className="font-normal text-muted-foreground"
                            >
                                {t('Remember me')}
                            </Label>
                        </div>

                        <Button
                            type="submit"
                            className="h-11 w-full"
                            tabIndex={4}
                            disabled={processing}
                            data-test="login-button"
                        >
                            {processing && <Spinner />}
                            {t('Log in')}
                        </Button>
                    </>
                )}
            </Form>

            <PasskeyVerify placement="bottom" />
        </>
    );
}

Login.layout = {
    eyebrow: 'Sign in',
    title: 'Welcome back.',
    description: 'Log in to pick up where your translations left off.',
    switchTo: 'register',
};
