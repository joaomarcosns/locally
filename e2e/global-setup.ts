import { execFileSync } from 'node:child_process';
import { env } from '../playwright.config';

/** A clean database with the seeded test user (test@example.com, password "password"). */
export default function globalSetup() {
    execFileSync('php', ['artisan', 'migrate:fresh', '--seed', '--force'], {
        env: { ...process.env, ...env },
        stdio: 'inherit',
    });
}
