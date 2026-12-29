import { expect, test } from '@playwright/test';
import { canvas, gotoSiteSettings, open } from './helpers';

/**
 * Config as code: UiDemoSeeder makes the Default project follow acme/storefront's forest.yaml, which manages
 * Storefront's deploy strategy and health check path. Settings → Deploy shows those fields read-only with the
 * "Managed by forest.yaml @ 4be09d2" badge; fields the file doesn't set (releases to keep) stay editable. Changes nothing.
 */
test('fields forest.yaml manages are read-only, the others editable', async ({ browser, baseURL }) => {
    const { context, page, errors } = await open(browser, baseURL);
    const project = await canvas(page);
    await page.getByText('Storefront', { exact: true }).first().click();
    await page.waitForURL(/\/service\/site\//);
    await gotoSiteSettings(page, 'deploy');

    const form = page.locator('form#deploy-strategy');
    await form.scrollIntoViewIfNeeded();
    await expect(form.getByTestId('managed-badge').first()).toContainText('Managed by forest.yaml @ 4be09d2');
    await expect(form.getByRole('combobox').first()).toBeDisabled();
    await expect(form.getByLabel('Releases to keep')).toBeEnabled();

    // Project settings: the Config as code section with the applied run.
    await page.goto(`${project.replace(/\/[^/]+$/, '')}/settings`, { waitUntil: 'networkidle' });
    await expect(page.locator('#config')).toContainText('Config as code');
    await expect(page.getByTestId('config-runs')).toContainText('4be09d2');

    expect(errors).toEqual([]);
    await context.close();
});
