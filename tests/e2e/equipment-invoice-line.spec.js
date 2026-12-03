import { test, expect } from '@playwright/test';
import { watchErrors } from './helpers';

/* A sales invoice with a rent line: equipment picked from those already added, a period and a price; a period is invoiced once. */
test('invoice a piece of equipment for a period from the sales form', async ({ page }) => {
    const errors = watchErrors(page);
    const code = `INV-${Date.now().toString().slice(-6)}`;
    await page.goto('/equipment');
    await page.getByRole('button', { name: 'معدة جديدة' }).click();
    const dialog = page.locator('div.fixed.inset-0').last();
    await dialog.getByLabel('رمز المعدة').fill(code);
    await dialog.getByLabel('اسم المعدة').fill(`حفار ${code}`);
    await dialog.getByRole('button', { name: 'حفظ' }).click();
    await expect(page).toHaveURL(/\/equipment\/\d+$/);

    const issue = async () => {
        await page.goto('/sales/invoices/create');
        const customer = page.getByPlaceholder('ابحث برقم العميل، الاسم، الجوال أو اكتب اسماً جديداً...');
        await customer.click();
        await customer.fill('');
        await customer.pressSequentially('شركة', { delay: 30 });
        await page.locator('.py-1 > div.cursor-pointer').filter({ hasText: 'شركة' }).first().click();
        await page.locator('[data-add-rent]').click();
        const row = page.locator('tr', { has: page.locator('[data-rent-equipment]') });
        await row.locator('[data-rent-equipment] input').first().fill(code);
        await page.locator('[data-select-list] button').filter({ hasText: code }).first().click();
        await expect(row.locator('[data-rent-period]')).toBeVisible();
        await row.locator('input[inputmode="decimal"]').nth(1).fill('500'); // price
        await page.waitForLoadState('networkidle'); // the lookups the form fires have landed before saving
        await page.getByRole('button', { name: 'حفظ وإصدار الفاتورة' }).first().click();
    };

    await issue();
    await expect(page).toHaveURL(/\/sales\/invoices\/\d+$/);
    await expect(page.locator('body')).toContainText(`تأجير حفار ${code}`);

    // The same period again is refused.
    await issue();
    await expect(page).toHaveURL(/\/sales\/invoices\/create/);
    await expect(page.locator('body')).toContainText('فوترت سابقاً');
    expect(errors.filter((e) => !/422/.test(e))).toEqual([]);
});
