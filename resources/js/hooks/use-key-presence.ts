import { useEffect, useRef, useState } from 'react';
import { PresenceClient, presenceUrl } from '@/lib/presence';
import type { PresenceConfig, PresenceMember } from '@/lib/presence';
import { xsrfToken } from '@/lib/utils';
import { presence as presenceRoute } from '@/routes/keys';

/**
 * Who else has each of `keyIds` open, by key ID (never yourself, whatever tabs you have). Empty when presence
 * is off, the connection is down, or this tab is hidden.
 */
export function useKeyPresence(
    config: PresenceConfig | null,
    teamSlug: string,
    projectSlug: string,
    me: string,
    keyIds: string[],
): Record<string, PresenceMember[]> {
    const [members, setMembers] = useState<Record<string, PresenceMember[]>>(
        {},
    );
    const [visible, setVisible] = useState(
        () =>
            typeof document === 'undefined' ||
            document.visibilityState !== 'hidden',
    );
    const client = useRef<PresenceClient | null>(null);
    // A hidden tab is not looking at the key: it leaves, and joins again when shown.
    const wanted = visible ? [...keyIds].sort() : [];
    const latest = useRef(wanted);
    latest.current = wanted;
    const signature = wanted.join(',');

    useEffect(() => {
        const update = () => setVisible(document.visibilityState !== 'hidden');
        document.addEventListener('visibilitychange', update);

        return () => document.removeEventListener('visibilitychange', update);
    }, []);

    const url = config ? presenceUrl(config) : null;

    useEffect(() => {
        if (url === null) {
            return;
        }

        const current = new PresenceClient({
            url,
            me,
            onChange: setMembers,
            authorize: async (keyId, socketId) => {
                const response = await fetch(
                    presenceRoute.url([teamSlug, projectSlug, keyId]),
                    {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-XSRF-TOKEN': xsrfToken(),
                        },
                        body: JSON.stringify({ socket_id: socketId }),
                    },
                );

                if (!response.ok) {
                    throw new Error(`Presence refused: ${response.status}`);
                }

                return response.json();
            },
        });
        client.current = current;
        current.setKeys(latest.current);

        return () => {
            current.close();
            client.current = null;
            setMembers({});
        };
    }, [url, me, teamSlug, projectSlug]);

    useEffect(() => {
        client.current?.setKeys(latest.current);
    }, [signature]);

    return members;
}
