import { expect, test } from '@playwright/test';
import { canvas, open, shot } from './helpers';

/**
 * Interactive canvas walkthrough (docs/UI_DESIGN.md §4–§5): Create picker, service panel Deployments tab, the stacked
 * deployment panel, variables, processes, settings and the database panel, in both themes. Needs demo data (UiDemoSeeder); skips when the canvas has no services.
 */

for (const theme of ['dark', 'light'] as const) {
    test(`canvas walkthrough (${theme})`, async ({ browser, baseURL }) => {
        const { context, page, errors } = await open(browser, baseURL, { theme });
        await canvas(page);
        const cards = page.locator('.react-flow__node');
        test.skip((await cards.count()) === 0, 'no demo services on the canvas');
        await shot(page, theme, 'canvas-board');

        // Create picker
        await page.getByRole('button', { name: 'Create', exact: true }).click();
        await expect(page.getByRole('dialog', { name: 'Create' })).toBeVisible();
        await shot(page, theme, 'canvas-create-picker');
        await page.getByRole('option', { name: /Database/ }).click();
        await page.getByRole('option', { name: /PostgreSQL/ }).click();
        await expect(page.getByRole('button', { name: 'Create PostgreSQL' })).toBeVisible();
        await shot(page, theme, 'canvas-create-database');
        // Back steps out one level at a time: the form → engines → Create.
        await page.getByRole('button', { name: 'Back' }).click();
        await page.getByRole('button', { name: 'Back' }).click();
        await page.getByRole('option', { name: /Git repository/ }).click();
        await page.waitForLoadState('networkidle');
        await shot(page, theme, 'canvas-create-git');
        // Esc steps back (repository list → Create), then closes.
        await page.keyboard.press('Escape');
        await page.keyboard.press('Escape');

        // Site panel: Deployments tab
        await page.getByRole('group', { name: /^Storefront:/ }).click();
        await page.waitForURL(/\/service\/site\//);
        await expect(page.getByTestId('deployment-card-running')).toBeVisible();
        await page.waitForLoadState('networkidle');
        await shot(page, theme, 'canvas-panel-deployments');

        // Deployment panel of the failed deployment, stacked over the service panel
        await page.getByRole('button', { name: /^Deployment #1:/ }).click();
        await expect(page.getByTestId('deployment-panel')).toBeVisible();
        await expect(page).toHaveURL(/[?&]logs=[0-9a-z]{26}/);
        await page.waitForLoadState('networkidle');
        await page.getByRole('tab', { name: 'Details' }).click();
        await shot(page, theme, 'canvas-deploy-view');
        await page.getByRole('tab', { name: /Deploy Logs/ }).click();
        await shot(page, theme, 'canvas-deploy-view-logs');

        // Esc closes the deployment panel only, then the service panel
        await page.keyboard.press('Escape');
        await expect(page.getByTestId('deployment-panel')).toHaveCount(0);
        await expect(page.getByTestId('service-panel')).toBeVisible();
        await page.keyboard.press('Escape');
        await page.waitForURL(/\/production$/);
        await page.getByRole('button', { name: 'Fit to screen' }).click();
        await page.getByRole('group', { name: /^Storefront:/ }).click();
        await page.waitForURL(/\/service\/site\//);

        // Variables: reveal, stage a new variable with a reference, see the changes bar
        await page.getByRole('tab', { name: 'Variables' }).click();
        await expect(page.getByTestId('variables-tab')).toBeVisible();
        await page.waitForLoadState('networkidle');
        await shot(page, theme, 'canvas-panel-variables');
        await page.getByRole('button', { name: 'New variable' }).click();
        await page.getByLabel('Key').fill('REDIS_URL');
        await page.getByRole('button', { name: 'Insert a reference to another service' }).click();
        await expect(page.getByRole('option', { name: 'DATABASE_URL' })).toBeVisible();
        await shot(page, theme, 'canvas-panel-variables-picker');
        await page.getByRole('option', { name: 'DATABASE_URL' }).click();
        await page.getByRole('button', { name: 'Add', exact: true }).click();
        await expect(page.getByRole('region', { name: 'Pending changes' })).toBeVisible();
        await shot(page, theme, 'canvas-panel-variables-staged');
        await page.getByRole('button', { name: 'Discard' }).click();
        await page.getByRole('radio', { name: 'Raw editor' }).click();
        await page.getByRole('button', { name: 'Reveal & edit' }).click();
        await expect(page.getByLabel('Environment file')).toBeVisible();
        await page.getByLabel('Environment file').press('End');
        await page.getByLabel('Environment file').pressSequentially('\nFEATURE_FLAG=on');
        await page.getByRole('button', { name: 'Review changes' }).click();
        await expect(page.getByLabel('Changes to save')).toBeVisible();
        await shot(page, theme, 'canvas-panel-variables-diff');

        // Processes and Settings
        await page.getByRole('tab', { name: 'Processes' }).click();
        await expect(page.getByTestId('processes-tab')).toBeVisible();
        await page.waitForLoadState('networkidle');
        await shot(page, theme, 'canvas-panel-processes');
        await page.getByRole('tab', { name: 'Settings' }).click();
        await expect(page.getByTestId('settings-tab')).toBeVisible();
        await page.waitForLoadState('networkidle');
        await shot(page, theme, 'canvas-panel-settings');
        await page.getByRole('navigation', { name: 'Settings sections' }).getByRole('link', { name: 'Networking' }).click();
        await expect(page).toHaveURL(/\/settings\/networking$/);
        await page.waitForTimeout(400);
        await shot(page, theme, 'canvas-panel-settings-networking');

        await page.keyboard.press('Escape');
        await page.waitForURL(/\/production$/);
        await page.getByRole('button', { name: 'Fit to screen' }).click();

        // Database panel
        await page.getByRole('group', { name: /^storefront_db:/ }).click();
        await expect(page.getByTestId('connection-url')).toBeVisible();
        await shot(page, theme, 'canvas-db-overview');
        for (const [tab, name, ready] of [
            ['Databases & users', 'db-users', 'Users'],
            ['Backups', 'db-backups', 'Schedules'],
            ['Settings', 'db-settings', 'Danger zone'],
        ]) {
            await page.getByRole('tab', { name: tab }).click();
            await expect(page.getByRole('heading', { name: ready })).toBeVisible();
            await shot(page, theme, `canvas-${name}`);
        }

        // A deployment waiting for its server to finish preparing (Blog, in the Content project)
        await page.keyboard.press('Escape');
        await canvas(page, 'Content');
        await page.getByRole('group', { name: /^Blog:/ }).click();
        await page.waitForURL(/\/service\/site\//);
        await expect(page.getByTestId('deployment-card-waiting')).toBeVisible();
        await expect(page.getByTestId('waiting-notice')).toContainText('Waiting for 1 server to finish preparing');
        await page.waitForLoadState('networkidle');
        await shot(page, theme, 'canvas-panel-deployments-waiting');
        await page.getByRole('button', { name: 'View logs' }).first().click();
        await expect(page.getByTestId('deployment-panel')).toBeVisible();
        await page.getByRole('button', { name: 'Deployment actions' }).click();
        await expect(page.getByRole('menuitem', { name: 'Cancel deployment' })).toBeVisible();
        await page.keyboard.press('Escape');
        await page.getByRole('tab', { name: 'Details' }).click();
        await page.waitForLoadState('networkidle');
        await shot(page, theme, 'canvas-deploy-view-waiting');

        expect.soft(errors, 'console errors').toEqual([]);
        await context.close();
    });
}
