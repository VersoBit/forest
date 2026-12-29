import { expect, test } from '@playwright/test';
import { canvas, gotoSiteSettings, open, shot } from './helpers';

/**
 * Octane (roadmap step 5): the Storefront demo site (UiDemoSeeder) runs Octane on FrankenPHP — proxied on app-1,
 * still starting on app-2. Checks the canvas badge, the panel header badge and Settings → Laravel (server select,
 * port, per-server routing state), in both themes. Changes nothing.
 */
for (const theme of ['dark', 'light'] as const) {
    test(`octane walkthrough (${theme})`, async ({ browser, baseURL }) => {
        const { context, page, errors } = await open(browser, baseURL, { theme });

        // Canvas: the Storefront card carries the Octane badge.
        await canvas(page);
        const card = page.getByText('Storefront', { exact: true }).first();
        await expect(card).toBeVisible();
        await expect(page.getByText('Octane', { exact: true }).first()).toBeVisible();
        await shot(page, theme, 'octane-canvas');

        // Panel → Settings → Laravel: server select, port and per-server routing state.
        await card.click();
        await page.waitForURL(/\/service\/site\//);
        await gotoSiteSettings(page);
        const octane = page.locator('#settings-laravel section', { has: page.getByRole('heading', { name: 'Octane', exact: true }) });
        await octane.scrollIntoViewIfNeeded();
        await expect(page.getByRole('combobox', { name: 'Octane server' })).toContainText('FrankenPHP');
        await expect(octane.getByText('127.0.0.1:8412')).toBeVisible();
        await expect(octane.getByText('127.0.0.1:18412')).toBeVisible();
        await expect(octane.getByText('Listening')).toBeVisible();
        await expect(octane.getByText('Starting')).toBeVisible();
        await shot(page, theme, 'octane-settings-laravel');

        await page.getByRole('combobox', { name: 'Octane server' }).click();
        await expect(page.getByRole('option', { name: /Swoole/ })).toBeVisible();
        await shot(page, theme, 'octane-settings-server-select');
        await page.keyboard.press('Escape');

        expect(errors).toEqual([]);
        await context.close();
    });
}
