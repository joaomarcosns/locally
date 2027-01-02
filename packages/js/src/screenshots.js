/**
 * Development-only screenshot collector: finds the keys shown on a surface the app marked as safe, captures that
 * surface with the function you pass, and attaches the picture to each key through
 * POST {url}/api/v1/projects/{project}/keys/{key}/screenshots (a `screenshots:write` token).
 *
 * Off unless `enabled: true` AND the build is a development build (process.env.NODE_ENV === 'development', which
 * bundlers write into the code). Production builds, and builds that define no NODE_ENV, never capture or send.
 */

/** The server's limit per screenshot (KeyScreenshot::MAX_KB). */
export const MAX_BYTES = 5 * 1024 * 1024;

/** At most this many keys get one capture, so a long list does not flood the API. */
export const MAX_KEYS = 20;

const TYPES = { 'image/png': 'png', 'image/jpeg': 'jpg', 'image/webp': 'webp' };

/** Marks a surface as safe to capture. */
export const SURFACE_ATTRIBUTE = 'data-locally-surface';

/** Marks an element that shows a key: data-locally-key="namespace:key". */
export const KEY_ATTRIBUTE = 'data-locally-key';

export function isDevelopmentBuild() {
    try {
        // Bundlers replace the whole expression; without one, `process` is missing in browsers and this throws.
        return process.env.NODE_ENV === 'development';
    } catch {
        return false;
    }
}

function isVisible(element) {
    if (
        typeof element.checkVisibility === 'function' &&
        !element.checkVisibility()
    ) {
        return false;
    }

    const rect = element.getBoundingClientRect();
    const width = globalThis.innerWidth ?? Infinity;
    const height = globalThis.innerHeight ?? Infinity;

    return (
        rect.width > 0 &&
        rect.height > 0 &&
        rect.bottom > 0 &&
        rect.right > 0 &&
        rect.top < height &&
        rect.left < width
    );
}

/** The distinct `namespace:key` ids visible inside a surface, in page order. */
export function visibleKeys(surface) {
    const keys = new Set();

    for (const element of surface.querySelectorAll(`[${KEY_ATTRIBUTE}]`)) {
        const key = element.getAttribute(KEY_ATTRIBUTE);

        if (key && key.includes(':') && isVisible(element)) {
            keys.add(key);
        }
    }

    return [...keys].slice(0, MAX_KEYS);
}

const inactive = Object.freeze({
    active: false,
    capture: async () => ({ keys: [], uploaded: 0, failed: [] }),
});

/**
 * @param {import('./screenshots.js').ScreenshotCollectorOptions} options
 */
export function createScreenshotCollector(options = {}) {
    if (options.enabled !== true || !isDevelopmentBuild()) {
        // Keeps nothing from the options, the token included.
        return inactive;
    }

    const {
        url,
        project,
        token,
        branch,
        capture,
        name = 'locally-dev',
        fetch: doFetch = globalThis.fetch,
    } = options;

    if (!url || !project || !token || typeof capture !== 'function') {
        throw new Error(
            'createScreenshotCollector needs url, project, token and capture.',
        );
    }

    const endpoint = (key) =>
        `${url.replace(/\/$/, '')}/api/v1/projects/${encodeURIComponent(project)}/keys/${encodeURIComponent(key)}/screenshots`;

    return {
        active: true,
        async capture(surface) {
            if (!surface?.hasAttribute?.(SURFACE_ATTRIBUTE)) {
                throw new Error(
                    `Only elements marked with ${SURFACE_ATTRIBUTE} are captured.`,
                );
            }

            if (surface.querySelector('input[type="password"]')) {
                throw new Error(
                    'A surface with a password field is never captured.',
                );
            }

            const keys = visibleKeys(surface);

            if (keys.length === 0) {
                return { keys, uploaded: 0, failed: [] };
            }

            const image = await capture(surface);
            const extension = TYPES[image?.type];

            if (!extension) {
                throw new Error(
                    'capture must return a PNG, JPEG or WebP Blob.',
                );
            }

            if (image.size > MAX_BYTES) {
                throw new Error(
                    `The capture is ${image.size} bytes; the limit is ${MAX_BYTES}.`,
                );
            }

            let uploaded = 0;
            const failed = [];

            // One at a time, to stay inside the token's rate limit.
            for (const key of keys) {
                const body = new FormData();
                body.append('screenshot', image, `${name}.${extension}`);

                if (branch) {
                    body.append('branch', branch);
                }

                try {
                    const response = await doFetch(endpoint(key), {
                        method: 'POST',
                        headers: {
                            Authorization: `Bearer ${token}`,
                            Accept: 'application/json',
                        },
                        body,
                    });

                    if (response.ok) {
                        uploaded++;
                    } else {
                        failed.push({ key, status: response.status });
                    }
                } catch {
                    failed.push({ key, status: 0 });
                }
            }

            return { keys, uploaded, failed };
        },
    };
}
