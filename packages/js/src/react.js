import { useCallback, useEffect, useSyncExternalStore } from 'react';

/**
 * Texts for `locale` from a client made with createLocally. Loads on mount and when the locale changes, and
 * re-renders when they change. `ready` turns true as soon as texts are available: the stored copy or the
 * fallback first, then the network's.
 */
export function useLocally(client, locale) {
    const subscribe = useCallback(
        (notify) =>
            client.subscribe((changed) => changed === locale && notify()),
        [client, locale],
    );
    const snapshot = () => client.messages(locale);
    // The same snapshot on the server: a client loaded before rendering serves its texts in SSR.
    const messages = useSyncExternalStore(subscribe, snapshot, snapshot);

    useEffect(() => {
        void client.load(locale);
    }, [client, locale]);

    const t = useCallback(
        (key, values) => client.t(locale, key, values),
        [client, locale, messages],
    );

    return { t, messages, ready: messages !== undefined };
}
