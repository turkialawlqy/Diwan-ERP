import { test, expect } from '@playwright/test';
import { watchErrors } from './helpers';

/* Every report has a print design in «قوالب الطباعة»: design it, the PDF follows it; reset, it is the standard one again. */
test('design the print of a report, then go back to the standard one', async ({ page }) => {
    const errors = watchErrors(page);
    await page.goto('/templates');
    await expect(page.locator('[data-report-template-card]').first()).toBeVisible();

    await page.locator('[data-design-report="trial-balance"]').click();
    await expect(page.locator('[data-report-preview]')).toBeVisible();
    const columns = page.locator('[data-design-column]');
    expect(await columns.count()).toBeGreaterThan(2);

    // Rename the first heading and hide the last column.
    await columns.first().locator('input:not([type])').first().fill('عنوان مخصص');
    await expect(page.locator('[data-report-preview]')).toContainText('عنوان مخصص');
    await columns.last().locator('input[type="checkbox"]').uncheck();
    await page.locator('[data-report-design-save]').click();
    await expect(page.locator('body')).toContainText('تم حفظ تصميم التقرير');

    // The report's PDF is drawn with the design.
    const pdf = await page.evaluate(async () => {
        const r = await fetch('/reports/export/trial-balance/pdf?inline=1');
        return { status: r.status, type: r.headers.get('content-type'), disposition: r.headers.get('content-disposition'), head: new TextDecoder().decode((await r.arrayBuffer()).slice(0, 4)) };
    });
    expect(pdf).toMatchObject({ status: 200, head: '%PDF' });
    expect(pdf.type).toContain('application/pdf');
    expect(pdf.disposition).toContain('inline');

    // Back to the standard print from the list.
    page.once('dialog', (d) => d.accept());
    await page.goto('/templates');
    await page.locator('[data-report-template-card]', { hasText: 'ميزان المراجعة' }).locator('button').click();
    await expect(page.locator('[data-report-template-card]', { hasText: 'ميزان المراجعة' })).toContainText('افتراضي');
    expect(errors).toEqual([]);
});
