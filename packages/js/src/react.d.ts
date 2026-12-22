import type { Locally, Messages } from './index.js';

export function useLocally(
    client: Locally,
    locale: string,
): {
    t: (key: string, values?: Record<string, unknown>) => string;
    messages: Messages | undefined;
    ready: boolean;
};
