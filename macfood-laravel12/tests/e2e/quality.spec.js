import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { PUBLIC_PAGES } from './pages.js';

const WCAG = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

async function open(page, { path, status = 200 }) {
    const errors = [];
    page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
    page.on('pageerror', (e) => errors.push(String(e)));
    const response = await page.goto(path, { waitUntil: 'load' });
    expect(response.status(), `${path} status`).toBe(status);
    return errors;
}

for (const p of PUBLIC_PAGES) {
    test.describe(p.name, () => {
        test('no WCAG 2.2 AA violations (axe-core)', async ({ page }) => {
            await open(page, p);
            const { violations } = await new AxeBuilder({ page }).withTags(WCAG).analyze();
            const summary = violations.map((v) => `${v.id} (${v.impact}): ${v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(' | ')}`);
            expect(summary, `axe on ${p.path}`).toEqual([]);
        });

        test('no script errors or CSP violations', async ({ page }) => {
            const errors = await open(page, p);
            expect(errors.filter((e) => !/status of 404/.test(e))).toEqual([]);
        });

        test('no horizontal scrolling', async ({ page }) => {
            await open(page, p);
            const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
            expect(overflow, `${p.path} overflows by ${overflow}px`).toBeLessThanOrEqual(0);
        });

        test('SEO basics: lang, title, description, one h1, canonical, valid JSON-LD', async ({ page }) => {
            await open(page, p);
            expect(await page.getAttribute('html', 'lang')).toMatch(/^[a-z]{2}/);
            const title = await page.title();
            expect(title.length).toBeGreaterThanOrEqual(10);
            expect(title.length).toBeLessThanOrEqual(65);
            await expect(page.locator('h1')).toHaveCount(1);
            if (p.status === 404) return;
            const description = await page.getAttribute('meta[name="description"]', 'content');
            expect(description?.length ?? 0, `${p.path} description`).toBeGreaterThanOrEqual(50);
            const robots = (await page.getAttribute('meta[name="robots"]', 'content')) ?? '';
            if (!robots.includes('noindex')) {
                const canonical = await page.getAttribute('link[rel="canonical"]', 'href');
                expect(canonical, `${p.path} canonical`).toMatch(/^https?:\/\//);
            }
            for (const block of await page.locator('script[type="application/ld+json"]').allTextContents()) {
                expect(() => JSON.parse(block)).not.toThrow();
            }
        });
    });
}

test.describe('keyboard', () => {
    test('skip link is the first stop and moves focus to the main content', async ({ page }) => {
        await page.goto('/');
        await page.keyboard.press('Tab');
        const skip = page.locator(':focus');
        await expect(skip).toHaveAttribute('href', '#main');
        await expect(skip).toBeVisible();
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/#main$/);
    });

    test('every focused control shows a visible focus indicator', async ({ page }) => {
        await page.goto('/');
        const missing = [];
        for (let i = 0; i < 25; i++) {
            await page.keyboard.press('Tab');
            const info = await page.evaluate(() => {
                const el = document.activeElement;
                if (!el || el === document.body) return null;
                // The ring may be drawn by the control or by its box (search fields).
                const ring = (n) => { const s = getComputedStyle(n); return (s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0) || s.boxShadow !== 'none'; };
                const visible = ring(el) || (el.parentElement && el.parentElement.matches(':focus-within') && ring(el.parentElement));
                return { visible, label: `${el.tagName.toLowerCase()} ${(el.textContent || el.getAttribute('aria-label') || '').trim().slice(0, 30)}` };
            });
            if (info && !info.visible) missing.push(info.label);
        }
        expect(missing).toEqual([]);
    });

    test('menu opens and closes from the keyboard and focus returns (phone)', async ({ page, isMobile }) => {
        test.skip(!isMobile, 'the menu button is a phone control');
        await page.goto('/');
        const button = page.locator('button[aria-controls][data-toggle]').first();
        await button.focus();
        await page.keyboard.press('Enter');
        await expect(button).toHaveAttribute('aria-expanded', 'true');
        await page.keyboard.press('Escape');
        await expect(button).toHaveAttribute('aria-expanded', 'false');
        await expect(button).toBeFocused();
    });

    test('search works from the keyboard', async ({ page }) => {
        await page.goto('/search');
        const box = page.locator('main input[name="q"]').first();
        await box.focus();
        await box.fill('soup');
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/[?&]q=soup/);
    });
});

test.describe('admin recipe preview (public template, noindex)', () => {
    test.skip(!process.env.MF_ADMIN_PASSWORD, 'set MF_ADMIN_EMAIL and MF_ADMIN_PASSWORD');

    test('recipe page passes axe and stays out of the index', async ({ page }) => {
        await page.goto('/admin/login');
        await page.fill('input[name="email"]', process.env.MF_ADMIN_EMAIL || 'admin@macfood.test');
        await page.fill('input[name="password"]', process.env.MF_ADMIN_PASSWORD);
        await page.locator('main form button').first().click();
        await page.waitForURL(/\/admin(\/|$)/);
        const response = await page.goto('/admin/catalog/1/preview');
        expect(response.status()).toBe(200);
        expect(response.headers()['x-robots-tag'] ?? (await page.getAttribute('meta[name="robots"]', 'content'))).toContain('noindex');
        const { violations } = await new AxeBuilder({ page }).withTags(WCAG).analyze();
        expect(violations.map((v) => `${v.id}: ${v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(' | ')}`)).toEqual([]);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(overflow).toBeLessThanOrEqual(0);
    });
});

test.describe('security baseline (OWASP ASVS L1)', () => {
    test('forms reject posts without a CSRF token', async ({ request }) => {
        const response = await request.post('/contact', { form: { name: 'A', email: 'a@example.test', message: 'Hello there' }, maxRedirects: 0 });
        expect(response.status()).toBe(419);
    });

    test('no version disclosure and strict headers', async ({ request }) => {
        const response = await request.get('/');
        const h = response.headers();
        expect(h['x-powered-by']).toBeUndefined();
        expect(h['x-content-type-options']).toBe('nosniff');
        expect(h['cross-origin-resource-policy']).toBe('same-origin');
        expect(h['content-security-policy']).toContain("script-src 'self'");
        expect(h['content-security-policy']).not.toContain('unsafe-eval');
    });

    test('admin area is closed to visitors', async ({ request }) => {
        const response = await request.get('/admin/catalog', { maxRedirects: 0 });
        expect([302, 403]).toContain(response.status());
    });
});
