import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { watchErrors } from './helpers';

/* The ledger with a cost centre and no account: everything booked on the centre, debit and credit. */
const tinker = (code) => execFileSync('php', ['artisan', 'tinker', `--execute=${code}`], {
    env: { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: `${process.cwd()}/database/e2e.sqlite`, APP_ENV: 'local', CACHE_STORE: 'array' }, encoding: 'utf8',
}).trim().split('\n').pop();

test('a cost centre statement lists every account booked on it without picking accounts', async ({ page }) => {
    const errors = watchErrors(page);
    const id = tinker(`$c = App\\Models\\Company::first(); app(App\\Services\\TenantManager::class)->setTenant($c);
        $cc = App\\Models\\CostCenter::create(['code' => 'E2E-CC', 'name_ar' => 'شيول الاختبار', 'is_active' => true]);
        $p = app(App\\Services\\Accounting\\PostingService::class); $b = App\\Models\\Branch::orderByDesc('is_main')->value('id');
        $p->post(['branch_id' => $b, 'date' => now()->toDateString(), 'description' => 'رواتب', 'lines' => [['role' => 'salaries_expense', 'debit' => 1000, 'cost_center_id' => $cc->id], ['role' => 'default_cash', 'credit' => 1000]]]);
        $p->post(['branch_id' => $b, 'date' => now()->toDateString(), 'description' => 'قطع غيار', 'lines' => [['role' => 'maintenance_expense', 'debit' => 300, 'cost_center_id' => $cc->id], ['role' => 'default_cash', 'credit' => 300]]]);
        echo $cc->id;`);

    await page.goto(`/accounting/ledger?cost_center_id=${id}`);
    const statement = page.locator('[data-cost-statement]');
    await expect(statement).toBeVisible();
    await expect(page.locator('main')).toContainText('1,300.00');
    await expect(page.locator('main')).toContainText('الرواتب والأجور');
    await expect(page.locator('main')).toContainText('الصيانة');
    expect(errors).toEqual([]);
});
