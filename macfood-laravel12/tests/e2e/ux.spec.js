// Interaction and low-vision checks for the MacFood design system:
// modal dialogs (WAI-ARIA APG), search suggestions (APG combobox), thumb
// targets (WCAG 2.5.8), text resize and reflow (1.4.4, 1.4.10), forced
// colours, "more contrast", and the dark palette on every page.
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { PUBLIC_PAGES } from './pages.js';

const WCAG = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

async function tabCycle(page, dialog, presses = 40) {
    for (let i = 0; i < presses; i++) {
        await page.keyboard.press('Tab');
        const inside = await page.evaluate((sel) => document.querySelector(sel).contains(document.activeElement), dialog);
        expect(inside, `focus left ${dialog} after ${i + 1} Tab presses`).toBe(true);
    }
}

test.describe('modal dialogs', () => {
    test('phone menu: focus moves in, Tab is trapped, background is inert, Escape returns focus', async ({ page, isMobile }) => {
        test.skip(!isMobile, 'the menu button is a phone control');
        await page.goto('/');
        const button = page.locator('button[data-toggle="mf-menu"]');
        await button.focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('#mf-menu')).toHaveAttribute('data-open', 'true');
        expect(await page.evaluate(() => document.getElementById('mf-menu').contains(document.activeElement))).toBe(true);
        expect(await page.evaluate(() => document.querySelector('main').closest('[inert]') !== null)).toBe(true);
        await tabCycle(page, '#mf-menu');
        await page.keyboard.press('Shift+Tab');
        await page.keyboard.press('Escape');
        await expect(button).toBeFocused();
        expect(await page.evaluate(() => document.querySelector('[inert]'))).toBeNull();
    });

    test('phone menu links to every section and legal page (no dead ends)', async ({ page, isMobile }) => {
        test.skip(!isMobile, 'phone menu');
        await page.goto('/about');
        await page.locator('button[data-toggle="mf-menu"]').click();
        const links = await page.locator('#mf-menu a').evaluateAll((as) => as.map((a) => a.getAttribute('href')));
        for (const path of ['/historical-recipes/browse', '/historical-recipes/cuisines', '/historical-recipes', '/categories', '/search', '/about', '/contact', '/privacy-policy', '/terms']) {
            expect(links.some((h) => new URL(h).pathname === path), path).toBe(true);
        }
        await expect(page.locator('#mf-menu a[aria-current="page"]').first()).toBeVisible();
        const { violations } = await new AxeBuilder({ page }).include('#mf-menu').withTags(WCAG).analyze();
        expect(violations.map((v) => v.id)).toEqual([]);
    });

    test('filters drawer: trapped focus and Escape (phone)', async ({ page, isMobile }) => {
        test.skip(!isMobile, 'the drawer is a phone control');
        await page.goto('/historical-recipes/browse');
        const button = page.locator('.mf-filters-btn');
        await expect(button).toBeVisible();
        await button.focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('#mf-filters')).toHaveAttribute('data-open', 'true');
        await tabCycle(page, '#mf-filters', 20);
        await page.keyboard.press('Escape');
        await expect(button).toBeFocused();
    });
});

test.describe('search suggestions (APG combobox)', () => {
    test('arrows choose a suggestion, Enter opens it, Escape closes', async ({ page }) => {
        await page.goto('/');
        const box = page.locator('#home-q');
        await expect(box).toHaveAttribute('role', 'combobox');
        await box.focus();
        await box.pressSequentially('ital', { delay: 30 });
        const list = page.locator(`#${await box.getAttribute('aria-controls')}`);
        await expect(list).toBeVisible();
        await expect(box).toHaveAttribute('aria-expanded', 'true');
        await expect(list.locator('[role="option"]').first()).toContainText('Italian');
        await page.keyboard.press('Escape');
        await expect(list).toBeHidden();
        await expect(box).toHaveAttribute('aria-expanded', 'false');
        await page.keyboard.press('ArrowDown');
        await expect(box).toHaveAttribute('aria-activedescendant', /-0$/);
        await expect(list.locator('[aria-selected="true"]')).toHaveCount(1);
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/\/historical-recipes\/cuisine\/italy/);
    });

    test('without a chosen suggestion Enter is a normal search', async ({ page }) => {
        await page.goto('/');
        await page.locator('#home-q').pressSequentially('bread', { delay: 20 });
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/\/search\?q=bread/);
    });
});

test.describe('thumb and touch', () => {
    test('controls are at least 24 px (WCAG 2.5.8) and 44 px on touch screens', async ({ page, hasTouch }) => {
        for (const path of ['/', '/historical-recipes/browse', '/search?q=bread', '/historical-recipes/cuisines', '/contact']) {
            await page.goto(path);
            const small = await page.evaluate((min) => [...document.querySelectorAll('button, input:not([type=hidden]), select, textarea, .mf-chip, .mf-btn, .mf-nav a, .mf-mnav a, .mf-ibtn, .mf-pager a, .mf-back')]
                .filter((el) => el.offsetParent !== null && !el.closest('[hidden]'))
                .map((el) => ({ el, r: el.getBoundingClientRect() }))
                .filter(({ el, r }) => r.height < min && !(el.type === 'checkbox' || el.type === 'radio'))
                .map(({ el, r }) => `${el.tagName.toLowerCase()}.${el.className} ${Math.round(r.width)}x${Math.round(r.height)}`), hasTouch ? 44 : 24);
            expect(small, path).toEqual([]);
        }
    });

    test('the filters button sits in the thumb zone on phones', async ({ page, isMobile }) => {
        test.skip(!isMobile, 'phones only');
        await page.goto('/historical-recipes/browse');
        const box = await page.locator('.mf-filters-btn').boundingBox();
        const vh = page.viewportSize().height;
        expect(box.y + box.height).toBeGreaterThan(vh * 0.8);
        expect(box.height).toBeGreaterThanOrEqual(44);
    });
});

test.describe('low vision', () => {
    test('text follows the browser text size and 200% text does not break the layout', async ({ page }) => {
        for (const path of ['/', '/historical-recipes/browse', '/historical-recipes/cuisines', '/search?q=bread', '/about']) {
            await page.goto(path);
            const base = await page.evaluate(() => parseFloat(getComputedStyle(document.body).fontSize));
            // what a browser text-size setting does (the CSP blocks injected <style>)
            await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
            const big = await page.evaluate(() => parseFloat(getComputedStyle(document.body).fontSize));
            expect(big, path).toBeCloseTo(base * 2, 0);
            expect(await overflow(page), `${path} at 200% text`).toBeLessThanOrEqual(0);
        }
    });

    test('reflow at 320 CSS pixels (400% zoom) without sideways scrolling', async ({ browser }) => {
        const ctx = await browser.newContext({ viewport: { width: 320, height: 640 } });
        const page = await ctx.newPage();
        for (const p of PUBLIC_PAGES) {
            await page.goto(p.path);
            expect(await overflow(page), p.path).toBeLessThanOrEqual(0);
        }
        await ctx.close();
    });

    test('body text is at least 18 px and white-on-dark', async ({ page }) => {
        await page.goto('/about');
        const { size, color } = await page.evaluate(() => ({ size: parseFloat(getComputedStyle(document.body).fontSize), color: getComputedStyle(document.body).color }));
        expect(size).toBeGreaterThanOrEqual(18);
        const [r, g, b] = color.match(/\d+/g).map(Number);
        expect(Math.min(r, g, b)).toBeGreaterThan(220);
    });

    test('Windows High Contrast (forced colours): focus and current page stay visible', async ({ page }) => {
        await page.emulateMedia({ forcedColors: 'active' });
        await page.goto('/historical-recipes/browse');
        expect(await overflow(page)).toBeLessThanOrEqual(0);
        await page.keyboard.press('Tab');
        await page.keyboard.press('Tab');
        const style = await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle);
        expect(style).not.toBe('none');
    });

    test('"more contrast" preference brightens secondary text and still passes axe', async ({ page }) => {
        await page.emulateMedia({ contrast: 'more' });
        await page.goto('/');
        const mute = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--mf-mute').trim());
        expect(mute).toBe('#d6cfbf');
        const { violations } = await new AxeBuilder({ page }).withTags(WCAG).analyze();
        expect(violations.map((v) => v.id)).toEqual([]);
    });
});

test.describe('one dark palette', () => {
    test('no light page or section, even when the system asks for a light theme', async ({ page }) => {
        await page.emulateMedia({ colorScheme: 'light' });
        for (const p of PUBLIC_PAGES) {
            await page.goto(p.path);
            const light = await page.evaluate(() => {
                const lum = (c) => { const m = c.match(/[\d.]+/g); if (!m) return 0; const [r, g, b, a = 1] = m.map(Number); if (a < 0.5) return 0; return (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255; };
                // near-white surfaces only (the matte gold button, lum 0.66, is an accent)
                return [...document.querySelectorAll('body, body *')].filter((el) => { const r = el.getBoundingClientRect(); return r.width * r.height > 20000 && lum(getComputedStyle(el).backgroundColor) > 0.8; })
                    .map((el) => el.tagName + '.' + el.className).slice(0, 5);
            });
            expect(light, p.path).toEqual([]);
        }
    });
});

test.describe('admin area in the same system', () => {
    test.skip(!process.env.MF_ADMIN_PASSWORD, 'set MF_ADMIN_EMAIL and MF_ADMIN_PASSWORD');

    test('every admin section passes axe, fits the screen and stays dark', async ({ page }) => {
        await page.goto('/admin/login');
        const login = await new AxeBuilder({ page }).withTags(WCAG).analyze();
        expect(login.violations.map((v) => v.id), 'login').toEqual([]);
        await page.fill('input[name="email"]', process.env.MF_ADMIN_EMAIL || 'admin@macfood.test');
        await page.fill('input[name="password"]', process.env.MF_ADMIN_PASSWORD);
        await page.locator('main form button').first().click();
        await page.waitForURL(/\/admin(\/|$)/);
        for (const path of ['/admin', '/admin/catalog', '/admin/catalog/1', '/admin/media', '/admin/themes', '/admin/messages']) {
            const response = await page.goto(path);
            expect(response.status(), path).toBe(200);
            const { violations } = await new AxeBuilder({ page }).withTags(WCAG).analyze();
            expect(violations.map((v) => `${v.id}: ${v.nodes.slice(0, 2).map((n) => n.target.join(' ')).join(' | ')}`), path).toEqual([]);
            expect(await overflow(page), path).toBeLessThanOrEqual(0);
            expect(await page.evaluate(() => getComputedStyle(document.body).backgroundColor)).toBe('rgb(17, 19, 14)');
            await expect(page.locator('header nav a[aria-current="page"]')).toHaveCount(1);
        }
    });
});
