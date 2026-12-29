import { type Browser, type Page } from '@playwright/test';
import { existsSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { storageStatePath } from './global-setup';
import { globalAllowedConsole } from './routes';

export const SCREENSHOTS = join(import.meta.dirname, 'screenshots');

export type Theme = 'dark' | 'light';

export interface OpenOptions {
    theme?: Theme;
    motion?: boolean;
    mobile?: boolean;
    height?: number;
    width?: number;
    guest?: boolean;
    viewport?: { width: number; height: number };
    errors?: 'console' | 'pageerror' | 'none';
}

export interface ShotOptions {
    fullPage?: boolean;
    settleMs?: number;
    fonts?: boolean;
}

export async function open(browser: Browser, baseURL: string | undefined, options: OpenOptions = {}) {
    const origin = new URL(baseURL ?? '').origin;
    const viewport =
        options.viewport ??
        (options.mobile
            ? { width: 390, height: 844 }
            : { width: options.width ?? 1440, height: options.height ?? 900 });

    const context = await browser.newContext({
        baseURL,
        ignoreHTTPSErrors: true,
        viewport,
        storageState: options.guest || !existsSync(storageStatePath) ? undefined : storageStatePath,
        colorScheme: options.theme,
        reducedMotion: options.motion ? 'no-preference' : 'reduce',
    });

    if (options.theme) {
        await context.addCookies([{ name: 'appearance', value: options.theme, url: origin }]);
    }

    const page = await context.newPage();
    const errors = trackErrors(page, { mode: options.errors ?? 'console' });

    return { context, page, errors };
}

export function trackErrors(page: Page, options: { mode?: 'console' | 'pageerror' | 'none' } = {}): string[] {
    const mode = options.mode ?? 'console';
    const errors: string[] = [];

    if (mode === 'none') return errors;

    if (mode === 'pageerror') {
        page.on('pageerror', (error) => errors.push(error.message));

        return errors;
    }

    page.on('pageerror', (error) => errors.push(`Uncaught: ${error.message}`));
    page.on('console', (message) => {
        const text = message.text();
        if (message.type() === 'error' && !/Failed to load resource/.test(text) && !globalAllowedConsole.some((pattern) => pattern.test(text))) {
            errors.push(text);
        }
    });

    return errors;
}

export async function shot(page: Page, theme: Theme, name: string, options: ShotOptions = {}): Promise<void> {
    mkdirSync(join(SCREENSHOTS, theme), { recursive: true });
    if (options.fonts ?? true) {
        await page.evaluate(() => document.fonts.ready);
    }
    if ((options.settleMs ?? 250) > 0) {
        await page.waitForTimeout(options.settleMs ?? 250);
    }
    await page.screenshot({ path: join(SCREENSHOTS, theme, `${name}.png`), fullPage: options.fullPage ?? false });
}

export async function canvas(page: Page, project = 'Default'): Promise<string> {
    await page.goto('/projects', { waitUntil: 'networkidle' });
    await page.getByRole('link', { name: project, exact: true }).click();
    await page.waitForURL(/\/projects\/[0-9a-z]{26}\/production$/i);
    await page.waitForLoadState('networkidle');

    return page.url();
}

export async function gotoSiteSettings(page: Page, section?: string): Promise<void> {
    const pathname = new URL(page.url()).pathname;
    const match = /\/service\/site\/[0-9a-z]{26}/i.exec(pathname);
    if (!match) throw new Error(`Not on a service site page: ${pathname}`);

    await page.goto(`${match[0]}/settings${section ? `/${section}` : ''}`, { waitUntil: 'networkidle' });
}

export async function openSiteSettings(page: Page, server: string, site: RegExp | string, section?: string): Promise<void> {
    await page.goto('/servers', { waitUntil: 'networkidle' });
    await page.getByRole('link', { name: server, exact: true }).first().click();
    await page.waitForLoadState('networkidle');
    await page.getByRole('link', { name: site }).first().click();
    await page.waitForURL(/\/service\/site\/[0-9a-z]{26}/i);
    await gotoSiteSettings(page, section);
}
