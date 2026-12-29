import { expect, test } from '@playwright/test';
import { canvas, open, shot } from './helpers';

/**
 * Templates walkthrough (docs/COMPOSE_TEMPLATES.md §3–§4): /templates gallery → configure dialog, the canvas Create
 * picker → Template gallery → configure form, Settings → Templates and its import dialog, in both themes.
 * Needs UiDemoSeeder (a custom template + a Docker-capable server). Does not deploy anything.
 */
for (const theme of ['dark', 'light'] as const) {
    test(`templates walkthrough (${theme})`, async ({ browser, baseURL }) => {
        const { context, page, errors } = await open(browser, baseURL, { theme });

        // Full-page gallery: popular + all, search, categories.
        await page.goto('/templates', { waitUntil: 'networkidle' });
        await expect(page.getByRole('heading', { name: 'Templates', exact: true })).toBeVisible();
        await expect(page.getByTestId('template-n8n').first()).toBeVisible();
        await shot(page, theme, 'templates-gallery');
        await page.getByRole('radio', { name: 'Analytics' }).click();
        await expect(page.getByTestId('template-plausible')).toBeVisible();
        await expect(page.getByTestId('template-n8n')).toHaveCount(0);
        await page.getByRole('radio', { name: 'All' }).click();
        await page.getByLabel('Search templates').fill('status api');
        await expect(page.getByTestId('template-acme-status-api')).toBeVisible();
        await shot(page, theme, 'templates-gallery-search');
        await page.getByLabel('Search templates').fill('');

        // Configure dialog: generated secrets masked with Show / Regenerate, domains, servers.
        await page.getByTestId('template-plausible').first().click();
        const form = page.getByRole('form', { name: 'Configure Plausible Analytics' });
        await expect(form).toBeVisible();
        const secret = form.getByLabel(/Secret key base/);
        await expect(secret).toHaveAttribute('type', 'password');
        const before = await secret.inputValue();
        expect(before).toMatch(/^[A-Za-z0-9]{64}$/);
        await form.getByRole('button', { name: 'Regenerate' }).first().click();
        await expect(secret).not.toHaveValue(before);
        await form.getByRole('button', { name: 'Show' }).first().click();
        await expect(secret).toHaveAttribute('type', 'text');
        await expect(form.getByRole('checkbox', { name: 'app-1' })).toBeVisible();
        await shot(page, theme, 'templates-configure');
        await page.keyboard.press('Escape');

        // Canvas: Create picker → Template.
        await canvas(page);
        await page.getByRole('button', { name: 'Create', exact: true }).click();
        await page.getByRole('option', { name: /Template/ }).click();
        const picker = page.getByRole('dialog', { name: 'Deploy a template' });
        await expect(picker.getByTestId('template-n8n')).toBeVisible();
        await shot(page, theme, 'templates-picker-gallery');
        await picker.getByTestId('template-n8n').click();
        await expect(picker.getByRole('form', { name: 'Configure n8n' })).toBeVisible();
        await expect(picker.getByLabel(/Encryption key/)).toHaveAttribute('type', 'password');
        await shot(page, theme, 'templates-picker-configure');
        await page.keyboard.press('Escape');

        // Settings → Templates + import dialog.
        await page.goto('/settings/templates', { waitUntil: 'networkidle' });
        await expect(page.getByText('Acme Status API')).toBeVisible();
        await shot(page, theme, 'templates-settings');
        await page.getByRole('button', { name: 'Import template' }).first().click();
        await expect(page.getByRole('dialog', { name: 'Import template' })).toBeVisible();
        await shot(page, theme, 'templates-settings-import');

        expect(errors, 'console errors').toEqual([]);
        await context.close();
    });
}
