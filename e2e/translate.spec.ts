import { expect, test } from '@playwright/test';
import type { Locator } from '@playwright/test';

/** Click until the dialog shows: a click that lands before React has hydrated the page does nothing. */
async function openDialog(trigger: Locator, dialog: Locator) {
    await expect(async () => {
        await trigger.click();
        await expect(dialog).toBeVisible({ timeout: 1000 });
    }).toPass();
}

test('a new project goes from key to approved translation', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email', { exact: true }).fill('test@example.com');
    await page.getByLabel('Password', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page).toHaveURL(/dashboard/);

    // Create a project translated into Portuguese; a unique name, since the database is reset once per run.
    const name = `Checkout ${Date.now()}`;
    await page.getByRole('link', { name: 'Projects', exact: true }).click();
    const project = page.getByRole('dialog');
    await openDialog(
        page.getByRole('button', { name: 'New project' }).first(),
        project,
    );
    await project.getByLabel('Name').fill(name);
    await project.getByLabel('Add a language').fill('pt-BR');
    await project.getByRole('button', { name: 'Add', exact: true }).click();
    await project.getByRole('button', { name: 'Create project' }).click();
    await expect(page.getByRole('heading', { name })).toBeVisible();
    const projectUrl = page.url();

    // Add a key with its English text.
    const key = page.getByRole('dialog');
    await openDialog(
        page.getByRole('button', { name: 'New key' }).first(),
        key,
    );
    await key.getByLabel('Namespace').fill('checkout');
    await key.getByLabel('Key', { exact: true }).fill('button.pay');
    await key.locator('#value').fill('Pay {amount}');
    await key.getByRole('button', { name: 'Add key' }).click();
    await expect(page.getByText('button.pay')).toBeVisible();

    // Translate it inline: it becomes a draft.
    const row = page.getByRole('row').filter({ hasText: 'button.pay' });
    await row.getByRole('button', { name: 'Add translation' }).click();
    await page.getByLabel('Translation in pt-BR').fill('Pagar {amount}');
    await page.getByLabel('Translation in pt-BR').press('Enter');
    await expect(row.getByText('Pagar {amount}')).toBeVisible();
    await expect(row.getByRole('cell', { name: 'Draft' })).toBeVisible();

    // Approve it in the review queue; the editor then shows it as approved.
    await page.getByRole('link', { name: 'Review' }).click();
    await expect(page).toHaveURL(/\/review/);
    await expect(page.getByText('Pagar {amount}')).toBeVisible();
    const approved = page.waitForResponse(
        (response) =>
            response.request().method() === 'POST' &&
            response.url().includes('/approve'),
    );
    await page.getByRole('button', { name: 'Approve', exact: true }).click();
    // Inertia answers a successful approval with a redirect back to the queue.
    expect((await approved).status()).toBe(302);
    await page.goto(projectUrl);
    await expect(
        page
            .getByRole('row')
            .filter({ hasText: 'button.pay' })
            .getByRole('cell', { name: 'Approved' }),
    ).toBeVisible();
});
