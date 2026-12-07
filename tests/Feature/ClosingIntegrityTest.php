<?php

namespace Tests\Feature;

use App\Models\AssetCategory;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\FiscalYearClosing;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Accounting\AccountingException;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\ClosingChecklist;
use App\Services\Accounting\DepreciationService;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\YearEndClosing;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\TestCase;

/** Roadmap phase A: the closing checklist stops the year-end closing, and the audit log keeps who did what, where and why. */
class ClosingIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $owner;

    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-06-15 10:00:00');
        $this->company = Company::factory()->create(['trial_ends_at' => '2030-01-01']);   // still subscribed after the year ends
        app(AccountingSetupService::class)->provision($this->company);
        app(TenantManager::class)->setTenant($this->company);
        $this->owner = $this->userWithRole($this->company);
        $this->actingAs($this->owner);
        $this->branch = Branch::create(['name_ar' => 'الرياض', 'code' => 'RUH', 'is_main' => true, 'is_active' => true]);
        $this->sale(1000);
        Carbon::setTestNow('2027-01-10 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    protected function sale(float $amount, string $date = '2026-03-05'): JournalEntry
    {
        return app(PostingService::class)->post(['date' => $date, 'description' => 'بيع', 'branch_id' => $this->branch->id, 'lines' => [['role' => 'default_cash', 'debit' => $amount], ['role' => 'sales_revenue', 'credit' => $amount]]]);
    }

    protected function year(): FiscalYear
    {
        return FiscalYear::whereDate('start_date', '<=', '2026-06-30')->whereDate('end_date', '>=', '2026-06-30')->firstOrFail();
    }

    protected function checklist(): array
    {
        return collect(app(ClosingChecklist::class)->forYear($this->year()))->keyBy('key')->all();
    }

    /** An asset bought in January whose depreciation was posted up to April only. */
    protected function assetMissingDepreciation(): void
    {
        $map = app(AccountMap::class);
        Carbon::setTestNow('2026-06-15 10:00:00');
        $category = AssetCategory::create(['name_ar' => 'حاسبات', 'useful_life_months' => 36, 'depreciation_method' => 'straight_line', 'asset_account_id' => $map->id('fixed_assets'),
            'accumulated_account_id' => $map->id('accumulated_depreciation'), 'expense_account_id' => $map->id('depreciation_expense')]);
        $asset = FixedAsset::create(['asset_category_id' => $category->id, 'code' => 'FA-1', 'name_ar' => 'لابتوب', 'acquisition_date' => '2026-01-01', 'depreciation_start_date' => '2026-01-01',
            'cost' => 3600, 'salvage_value' => 0, 'useful_life_months' => 36, 'depreciation_method' => 'straight_line', 'status' => 'active']);
        app(DepreciationService::class)->acquire($asset, 'bank_transfer');
        app(DepreciationService::class)->run(Carbon::parse('2026-04-30'));
        Carbon::setTestNow('2027-01-10 09:00:00');
    }

    public function test_a_clean_year_has_no_blockers_and_closes(): void
    {
        $this->assertSame([], app(ClosingChecklist::class)->blockers($this->year()));
        foreach (['unbalanced', 'inventory_ledger', 'bank_statement'] as $key) {
            $this->assertSame('ok', $this->checklist()[$key]['status'], $key);
        }

        app(YearEndClosing::class)->close($this->year());

        $this->assertTrue($this->year()->isClosed());
    }

    public function test_unposted_depreciation_blocks_the_closing_and_the_refusal_is_logged(): void
    {
        $this->assetMissingDepreciation();
        $this->assertSame('fail', $this->checklist()['depreciation']['status']);

        try {
            app(YearEndClosing::class)->close($this->year());
            $this->fail('The closing went through with unposted depreciation.');
        } catch (AccountingException $e) {
            $this->assertStringContainsString('أصول لم يُرحَّل إهلاكها', $e->getMessage());
        }

        $this->assertFalse($this->year()->isClosed());
        $this->assertSame(0, FiscalYearClosing::count());
        $log = AuditLog::where('event', 'fiscal_year.close_blocked')->firstOrFail();
        $this->assertStringContainsString('أصول لم يُرحَّل إهلاكها', $log->new_values['blockers'][0]);
    }

    public function test_passed_mode_does_not_get_around_a_blocker(): void
    {
        $this->assetMissingDepreciation();

        $this->expectException(AccountingException::class);
        app(YearEndClosing::class)->close($this->year(), 'passed');
    }

    public function test_an_unbalanced_posted_entry_blocks_the_closing(): void
    {
        $entry = $this->sale(50, '2026-04-01');
        DB::table('journal_entries')->where('id', $entry->id)->update(['total_debit' => 60]);   // what a damaged import leaves behind

        $item = $this->checklist()['unbalanced'];
        $this->assertSame(['fail', 1], [$item['status'], $item['count']]);
        $this->assertSame(['unbalanced'], array_column(app(ClosingChecklist::class)->blockers($this->year()), 'key'));

        $this->expectException(AccountingException::class);
        app(YearEndClosing::class)->close($this->year());
    }

    public function test_drafts_stay_a_branch_matter_and_are_not_a_year_wide_blocker(): void
    {
        app(PostingService::class)->post(['date' => '2026-05-01', 'description' => 'مسودة', 'branch_id' => $this->branch->id, 'status' => 'draft', 'lines' => [['role' => 'default_cash', 'debit' => 10], ['role' => 'sales_revenue', 'credit' => 10]]]);

        $this->assertSame('fail', $this->checklist()['drafts']['status']);
        $this->assertSame([], app(ClosingChecklist::class)->blockers($this->year()));
    }

    public function test_stock_value_that_differs_from_the_inventory_account_is_a_warning(): void
    {
        $map = app(AccountMap::class);
        app(PostingService::class)->post(['date' => '2026-02-01', 'description' => 'مخزون بقيد يدوي', 'branch_id' => $this->branch->id, 'lines' => [['account_id' => $map->id('inventory'), 'debit' => 500], ['role' => 'default_cash', 'credit' => 500]]]);

        $item = $this->checklist()['inventory_ledger'];
        $this->assertSame('warn', $item['status']);
        $this->assertStringContainsString('500.00', $item['detail']);
        $this->assertSame([], app(ClosingChecklist::class)->blockers($this->year()), 'A warning never blocks.');
    }

    public function test_a_bank_that_moved_without_a_year_end_reconciliation_is_a_warning_until_one_is_completed(): void
    {
        $bank = BankAccount::create(['name' => 'البنك', 'type' => 'bank', 'currency' => 'SAR', 'account_id' => app(AccountMap::class)->id('default_bank'), 'current_balance' => 0, 'is_active' => true]);
        app(PostingService::class)->post(['date' => '2026-07-01', 'description' => 'إيداع', 'branch_id' => $this->branch->id, 'lines' => [['account_id' => $bank->account_id, 'debit' => 200], ['role' => 'sales_revenue', 'credit' => 200]]]);

        $this->assertSame('warn', $this->checklist()['bank_statement']['status']);

        BankReconciliation::create(['bank_account_id' => $bank->id, 'statement_date' => '2026-12-31', 'statement_balance' => 200, 'book_balance' => 200, 'reconciled_total' => 200, 'status' => 'completed']);

        $this->assertSame('ok', $this->checklist()['bank_statement']['status']);
    }

    public function test_the_close_page_shows_the_checklist(): void
    {
        $this->assetMissingDepreciation();

        $this->get(route('accounting.fiscal-years.close-form', $this->year()->id))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Accounting/FiscalYears/Close')
                ->where('checklist', fn ($items) => collect($items)->firstWhere('key', 'depreciation')['status'] === 'fail'));

        $this->post(route('accounting.fiscal-years.close', $this->year()->id), ['mode' => 'all'])->assertSessionHasErrors();
        $this->assertFalse($this->year()->isClosed());
    }

    public function test_closing_and_reopening_are_named_events_with_branch_reason_and_operation(): void
    {
        app(YearEndClosing::class)->close($this->year());

        $closed = AuditLog::where('event', 'fiscal_year.closed')->firstOrFail();
        $this->assertSame('الرياض', $closed->new_values['closed'][0]['name']);
        $this->assertTrue($closed->new_values['year_closed']);
        $this->assertNotNull($closed->operation_id);
        $this->assertSame($this->owner->id, $closed->user_id);

        $closedBy = FiscalYearClosing::firstOrFail()->closed_by;
        $this->post(route('accounting.fiscal-years.reopen', $this->year()->id), ['reason' => 'تصحيح فاتورة منسية'])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertFalse($this->year()->isClosed());
        $reopened = AuditLog::where('event', 'fiscal_year.reopened')->firstOrFail();
        $this->assertSame('تصحيح فاتورة منسية', $reopened->reason);
        $this->assertSame($closedBy, $reopened->old_values['closings'][0]['closed_by'], 'Who closed the branch survives the deleted row.');
        $this->assertNotNull($reopened->old_values['closed_at']);

        // The reversal of the closing entry is its own event, filed under the entry's branch, in the same operation.
        $reversal = AuditLog::where('event', 'journal_entry.reversed')->firstOrFail();
        $this->assertSame($this->branch->id, $reversal->branch_id);
        $this->assertSame($reopened->operation_id, $reversal->operation_id);
        $this->assertTrue(AuditLog::where('event', 'deleted')->where('auditable_type', (new FiscalYearClosing)->getMorphClass())->exists());
    }

    public function test_an_audit_entry_cannot_be_changed_or_deleted(): void
    {
        AuditLog::record('login', null, [], [], $this->company->id, $this->owner->id);
        $log = AuditLog::firstOrFail();

        try {
            $log->update(['event' => 'tampered']);
            $this->fail('The audit entry was updated.');
        } catch (LogicException) {
        }
        try {
            $log->delete();
            $this->fail('The audit entry was deleted.');
        } catch (LogicException) {
        }

        $this->assertSame('login', $log->fresh()->event);
    }

    public function test_secrets_in_a_logged_payload_are_masked(): void
    {
        AuditLog::record('settings_updated', null, ['api_key' => 'old-key'], ['api_key' => 'sk-123', 'smtp' => ['password' => 'hunter2', 'host' => 'mail.test'], 'name' => 'x']);

        $log = AuditLog::where('event', 'settings_updated')->firstOrFail();
        $this->assertSame(['api_key' => '***', 'smtp' => ['password' => '***', 'host' => 'mail.test'], 'name' => 'x'], $log->new_values);
        $this->assertSame(['api_key' => '***'], $log->old_values);
    }

    public function test_the_audit_screen_shows_the_reason_and_filters_by_operation(): void
    {
        AuditLog::record('fiscal_year.reopened', $this->year(), [], ['status' => 'open'], reason: 'سبب ظاهر');
        $operation = AuditLog::where('event', 'fiscal_year.reopened')->value('operation_id');

        $this->get(route('audit.index', ['operation_id' => $operation]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('AuditLog/Index')
                ->where('logs.data', fn ($rows) => collect($rows)->contains(fn ($r) => $r['reason'] === 'سبب ظاهر') && collect($rows)->every(fn ($r) => $r['operation_id'] === $operation)));
    }
}
