import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite-plus';

// Unit tests only: without the app's Vite plugins, which start Laravel's dev-server checks (they fail in CI).
export default defineConfig({
    resolve: {
        alias: { '@': fileURLToPath(new URL('resources/js', import.meta.url)) },
    },
    test: {
        dir: 'resources/js',
    },
});
