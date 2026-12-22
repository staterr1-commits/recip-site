// End-to-end quality checks (accessibility, keyboard, layout, SEO) against a
// running MacFood instance. Dev tooling only: nothing here ships to the site.
// Start the app first (php artisan serve or php -S), then: npm run test:e2e
// MF_BASE_URL   the instance to test (default http://127.0.0.1:8099)
// MF_ADMIN_EMAIL / MF_ADMIN_PASSWORD  optional: also test the admin recipe preview
// MF_CHROMIUM   optional path to an existing Chromium (skips Playwright's download)
import { defineConfig, devices } from '@playwright/test';

const chromium = process.env.MF_CHROMIUM ? { launchOptions: { executablePath: process.env.MF_CHROMIUM } } : {};

export default defineConfig({
    testDir: './tests/e2e',
    fullyParallel: true,
    workers: 4,
    reporter: [['list']],
    use: {
        baseURL: process.env.MF_BASE_URL || 'http://127.0.0.1:8099',
        trace: 'off',
        ...chromium,
    },
    projects: [
        { name: 'desktop', use: { ...devices['Desktop Chrome'], ...chromium } },
        { name: 'mobile', use: { ...devices['Pixel 7'], ...chromium } },
        { name: 'tablet', use: { ...devices['Desktop Chrome'], viewport: { width: 820, height: 1180 }, hasTouch: true, ...chromium } },
    ],
});
