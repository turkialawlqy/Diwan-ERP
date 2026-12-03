import { test, expect } from '@playwright/test';
import { watchErrors, pickFromLookup } from './helpers';

/* One rental contract for a group of equipment: two machines at their own prices, one invoice for the contract. */
test('one contract for two pieces of equipment is billed on one invoice', async ({ page }) => {
    const errors = watchErrors(page);
    const stamp = Date.now().toString().slice(-6);
    const codes = [`CTR-A${stamp}`, `CTR-B${stamp}`];
    for (const code of codes) {
        await page.goto('/equipment');
        await page.getByRole('button', { name: 'معدة جديدة' }).click();
        const dialog = page.locator('div.fixed.inset-0').last();
        await dialog.getByLabel('رمز المعدة').fill(code);
        await dialog.getByLabel('اسم المعدة').fill(`معدة ${code}`);
        await dialog.getByRole('button', { name: 'حفظ' }).click();
        await expect(page).toHaveURL(/\/equipment\/\d+$/);
    }

    await page.goto('/equipment/contracts/create');
    await pickFromLookup(page, page.getByPlaceholder('ابحث بالاسم أو الجوال أو الرقم الضريبي...'), 'شركة');
    const pickEquipment = async (line, code) => {
        await line.locator('[data-select-create] input').first().fill(code);
        await page.locator('[data-select-list] button').filter({ hasText: code }).first().click();
    };
    const lines = page.locator('[data-contract-line]');
    await pickEquipment(lines.nth(0), codes[0]);
    await lines.nth(0).locator('input[data-line-rate]').fill('1000');
    await page.locator('[data-add-line]').click();
    await expect(lines).toHaveCount(2);
    await pickEquipment(lines.nth(1), codes[1]);
    await lines.nth(1).locator('input[data-line-rate]').fill('500');
    await page.getByRole('button', { name: 'إنشاء العقد' }).click();

    await expect(page).toHaveURL(/\/equipment\/contracts\/\d+$/);
    await expect(page.locator('main')).toContainText(codes[0]);
    await expect(page.locator('main')).toContainText(codes[1]);

    await page.getByRole('button', { name: /فوترة العقد/ }).click();
    const dialog = page.locator('div.fixed.inset-0').last();
    await expect(dialog.locator('table tbody tr')).toHaveCount(2);
    // Each line's quantity is editable: lower the first to two days.
    await expect(dialog.locator('[data-bill-qty]')).toHaveCount(2);
    await dialog.locator('[data-bill-qty]').first().fill('2');
    await dialog.getByRole('button', { name: 'إصدار الفاتورة' }).click();
    await expect(page.locator('main a[href*="/sales/invoices/"]')).toHaveCount(1);
    expect(errors).toEqual([]);
});
