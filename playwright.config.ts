import { defineConfig, devices } from '@playwright/test';

/**
 * End-to-end tests against a real app on PHP's built-in server, with its own MongoDB database (locally_e2e),
 * so local data is never touched. Run `npm run build` first; `npm run e2e` runs them.
 */
const port = 8123;
const env = {
    MONGODB_DATABASE: 'locally_e2e',
    APP_URL: `http://127.0.0.1:${port}`,
    CACHE_STORE: 'array',
    QUEUE_CONNECTION: 'sync',
    MAIL_MAILER: 'array',
    SENTRY_LARAVEL_DSN: '',
};

export default defineConfig({
    testDir: 'e2e',
    fullyParallel: false,
    workers: 1,
    forbidOnly: !!process.env.CI,
    retries: process.env.CI ? 1 : 0,
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
    globalSetup: './e2e/global-setup.ts',
    use: {
        baseURL: `http://127.0.0.1:${port}`,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
    webServer: {
        // Not `artisan serve`: it drops environment variables, and these must reach the app.
        command: `php -S 127.0.0.1:${port} ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`,
        cwd: 'public',
        url: `http://127.0.0.1:${port}/up`,
        env: { ...(process.env as Record<string, string>), ...env },
        reuseExistingServer: !process.env.CI,
    },
});

export { env };
