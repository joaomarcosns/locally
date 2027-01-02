export type ScreenshotCollectorOptions = {
    /** Must be exactly true, and the build must be a development build, or the collector does nothing. */
    enabled?: boolean;
    /** Your Locally address, such as http://localhost:8000. */
    url?: string;
    /** The project slug. */
    project?: string;
    /** A development token with only the screenshots:write scope. Never ship it. */
    token?: string;
    /** Attach to the keys of this branch instead of main. */
    branch?: string;
    /** Turns the surface into a PNG, JPEG or WebP Blob, for example with html-to-image's toBlob. */
    capture?: (surface: Element) => Promise<Blob>;
    /** File name without extension. Default: locally-dev. */
    name?: string;
    fetch?: typeof fetch;
};

export type CaptureResult = {
    keys: string[];
    uploaded: number;
    failed: { key: string; status: number }[];
};

export type ScreenshotCollector = {
    active: boolean;
    capture(surface: Element): Promise<CaptureResult>;
};

export const MAX_BYTES: number;
export const MAX_KEYS: number;
export const SURFACE_ATTRIBUTE: 'data-locally-surface';
export const KEY_ATTRIBUTE: 'data-locally-key';
export function isDevelopmentBuild(): boolean;
export function visibleKeys(surface: Element): string[];
export function createScreenshotCollector(
    options?: ScreenshotCollectorOptions,
): ScreenshotCollector;
