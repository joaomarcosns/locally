import { InfoIcon } from 'lucide-react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useTranslations } from '@/hooks/use-translations';
import type { TeamInvitationContext } from '@/types';

type Props = {
    invitation: TeamInvitationContext;
    action: 'Log in' | 'Register';
};

export default function TeamInvitationAlert({ invitation, action }: Props) {
    const t = useTranslations();

    return (
        <Alert
            data-test="team-invitation-alert"
            className="mb-6 border-brand/30 bg-brand-soft/60 [&>svg]:text-brand"
        >
            <InfoIcon />
            <AlertDescription className="text-foreground">
                {t(
                    action === 'Log in'
                        ? 'Log in to join the :team team.'
                        : 'Create an account to join the :team team.',
                    { team: invitation.teamName },
                )}
            </AlertDescription>
        </Alert>
    );
}
