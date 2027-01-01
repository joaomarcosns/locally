/**
 * Runtime client for a Locally delivery link: GET {url}/api/v1/delivery/{key}/{locale}[?release=name].
 * No token: the delivery key is public by design and only reads approved texts.
 */

/** Fills `{name}` placeholders; plurals and selects need an ICU library, passed as `format`. */
export function interpolate(message, values = {}) {
    return message.replace(/\{\s*([A-Za-z_]\w*)\s*\}/g, (match, name) =>
        name in values ? String(values[name]) : match,
    );
}

/** `checkout:button.pay` or `checkout.button.pay` in the nested JSON the link returns. */
export function lookup(messages, key) {
    let node = messages;

    for (const part of key.replace(':', '.').split('.')) {
        if (node === null || typeof node !== 'object' || !(part in node)) {
            return undefined;
        }

        node = node[part];
    }

    return typeof node === 'string' ? node : undefined;
}

function defaultStorage() {
    try {
        return globalThis.localStorage ?? null;
    } catch {
        // Some browsers throw when storage is blocked.
        return null;
    }
}

/**
 * @param {import('./index.js').LocallyOptions} options
 */
export function createLocally(options) {
    const {
        url,
        deliveryKey,
        release,
        fallback = {},
        fallbackLocales = {},
        format = (message, values) => interpolate(message, values),
        storage = defaultStorage(),
        fetch: doFetch = globalThis.fetch,
    } = options;

    if (!url || !deliveryKey) {
        throw new Error('createLocally needs url and deliveryKey.');
    }

    const messages = new Map();
    const listeners = new Set();
    const endpoint = (locale) =>
        `${url.replace(/\/$/, '')}/api/v1/delivery/${encodeURIComponent(deliveryKey)}/${encodeURIComponent(locale)}${release ? `?release=${encodeURIComponent(release)}` : ''}`;
    const storageKey = (locale) => `locally:${endpoint(locale)}`;

    function read(locale) {
        try {
            return JSON.parse(storage?.getItem(storageKey(locale)) ?? 'null');
        } catch {
            return null;
        }
    }

    /** `locale`, then its fallback languages, nearest first; stops at a loop. */
    function chain(locale) {
        const locales = [locale];

        for (
            let next = fallbackLocales[locale];
            next && !locales.includes(next);
            next = fallbackLocales[next]
        ) {
            locales.push(next);
        }

        return locales;
    }

    function set(locale, value) {
        messages.set(locale, value);
        listeners.forEach((listener) => listener(locale));
    }

    return {
        /**
         * Fetch one language. Uses the stored copy and its ETag (a 304 costs no body), and falls back to the
         * stored copy, then to `fallback[locale]`, when the network fails. Never throws for network errors.
         */
        async load(locale) {
            const cached = read(locale);

            if (!messages.has(locale)) {
                set(locale, cached?.messages ?? fallback[locale] ?? {});
            }

            try {
                const response = await doFetch(endpoint(locale), {
                    headers: cached?.etag
                        ? { 'If-None-Match': cached.etag }
                        : {},
                });

                if (response.status === 304 && cached) {
                    set(locale, cached.messages);
                } else if (response.ok) {
                    const body = await response.json();
                    set(locale, body);
                    storage?.setItem(
                        storageKey(locale),
                        JSON.stringify({
                            etag: response.headers.get('ETag'),
                            messages: body,
                        }),
                    );
                }
            } catch {
                // Offline: keep what we have.
            }

            return messages.get(locale);
        },

        /**
         * The text for `key` in `locale`, formatted with `values`. When `locale` has none loaded or shipped, its
         * `fallbackLocales` are tried in order; the key itself when none has it.
         */
        t(locale, key, values) {
            let message;

            for (const candidate of chain(locale)) {
                message =
                    lookup(messages.get(candidate) ?? {}, key) ??
                    lookup(fallback[candidate] ?? {}, key);

                if (message !== undefined) {
                    break;
                }
            }

            return message === undefined
                ? key
                : format(message, values ?? {}, locale);
        },

        messages: (locale) => messages.get(locale),

        /** Called with the locale whenever its texts change. Returns the unsubscribe function. */
        subscribe(listener) {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
    };
}
