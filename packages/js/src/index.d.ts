export type Messages = { [key: string]: string | Messages };

export type LocallyOptions = {
    /** Your Locally address, such as https://locally.example.com. */
    url: string;
    /** The project's public delivery key (dlv_…), from project settings → Delivery link. Never an API token. */
    deliveryKey: string;
    /** A frozen version name, such as v2.3. Omit for the live texts. */
    release?: string;
    /** Texts shipped with the app, by locale, used until the network answers and when it fails. */
    fallback?: Record<string, Messages>;
    /**
     * The project's fallback languages, such as { 'pt-PT': 'pt-BR' }. The delivery link already fills missing texts
     * from them; this covers offline starts, when a language has no loaded or shipped copy of a key.
     */
    fallbackLocales?: Record<string, string>;
    /** Formats one message. Default: fills {name} placeholders. Pass an ICU library for plurals. */
    format?: (
        message: string,
        values: Record<string, unknown>,
        locale: string,
    ) => string;
    /** Where the last copy and its ETag are kept. Default: localStorage when available; null for none. */
    storage?: Pick<Storage, 'getItem' | 'setItem'> | null;
    fetch?: typeof fetch;
};

export type Locally = {
    load(locale: string): Promise<Messages>;
    t(locale: string, key: string, values?: Record<string, unknown>): string;
    messages(locale: string): Messages | undefined;
    subscribe(listener: (locale: string) => void): () => void;
};

export function createLocally(options: LocallyOptions): Locally;
export function interpolate(
    message: string,
    values?: Record<string, unknown>,
): string;
export function lookup(messages: Messages, key: string): string | undefined;
