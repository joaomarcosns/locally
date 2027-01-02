import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { useInitials } from '@/hooks/use-initials';
import { useTranslations } from '@/hooks/use-translations';
import type { PresenceMember } from '@/lib/presence';

/** The other people who have this key open, as a row of initials. */
export default function PresenceAvatars({
    members,
}: {
    members: PresenceMember[];
}) {
    const t = useTranslations();
    const getInitials = useInitials();

    return (
        <p className="mt-1.5 flex -space-x-1.5">
            {members.map((member) => {
                const label = t(':name is editing this key', {
                    name: member.name,
                });

                return (
                    <Avatar
                        key={member.id}
                        role="img"
                        aria-label={label}
                        title={label}
                        className="size-6 rounded-full ring-2 ring-card"
                    >
                        <AvatarFallback
                            aria-hidden
                            className="bg-review/15 text-[10px] font-medium text-review"
                        >
                            {getInitials(member.name)}
                        </AvatarFallback>
                    </Avatar>
                );
            })}
        </p>
    );
}
