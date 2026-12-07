<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\FiscalYearClosing;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingException;
use App\Services\Accounting\AccountingReports;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\ClosingChecklist;
use App\Services\Accounting\FiscalCalendar;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\YearEndClosing;
use App\Services\Accounting\YearEndSnapshots;
use App\Services\Inventory\StockService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Roadmap phase B, the financial cycle: the closing keeps cost centres, leaves snapshots that later prove the next
 * year opened with what this one closed with, ties inventory to the closed period, and reopening is its own
 * permission with a stated reason.
 */
class YearEndCycleTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $owner;

    protected Branch $a;

    protected Branch $b;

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
        $this->a = Branch::create(['name_ar' => 'الرياض', 'code' => 'RUH', 'is_main' => true, 'is_active' => true]);
        $this->b = Branch::create(['name_ar' => 'جدة', 'code' => 'JED', 'is_main' => false, 'is_active' => true]);
        $this->entry($this->a, 'default_cash', 'sales_revenue', 1000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    /** Debit one role, credit another, in a branch; $extra is merged into the debit line. */
    protected function entry(Branch $branch, string $debit, string $credit, float $amount, array $extra = [], string $date = '2026-03-05', string $status = 'posted'): JournalEntry
    {
        return app(PostingService::class)->post(['date' => $date, 'description' => 'قيد', 'branch_id' => $branch->id, 'status' => $status,
            'lines' => [array_merge(['role' => $debit, 'debit' => $amount], $extra), ['role' => $credit, 'credit' => $amount]]]);
    }

    protected function year(): FiscalYear
    {
        return FiscalYear::whereDate('start_date', '<=', '2026-06-30')->whereDate('end_date', '>=', '2026-06-30')->firstOrFail();
    }

    protected function afterYearEnd(): void
    {
        Carbon::setTestNow('2027-01-10 09:00:00');
    }

    protected function close(string $mode = 'all'): void
    {
        $this->afterYearEnd();
        app(YearEndClosing::class)->close($this->year(), $mode);
    }

    // ───── Item 4: cost centres ─────

    public function test_the_closing_entry_empties_each_cost_centre_and_leaves_the_rest_on_no_centre(): void
    {
        $center = CostCenter::create(['code' => 'CC1', 'name_ar' => 'الصيانة', 'is_active' => true]);
        $this->entry($this->a, 'general_expense', 'default_cash', 500, ['cost_center_id' => $center->id]);
        $this->entry($this->a, 'general_expense', 'default_cash', 200);
        $expense = app(AccountMap::class)->id('general_expense');

        $this->afterYearEnd();
        $preview = app(YearEndClosing::class)->preview($this->year());
        $this->assertSame('الصيانة', collect($preview[0]['lines'])->firstWhere('credit', 500.0)['cost_center']);

        $this->close();

        $entry = JournalEntry::where('entry_type', 'closing')->where('branch_id', $this->a->id)->firstOrFail();
        $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $entry->id)->where('account_id', $expense)->orderBy('credit')->get(['credit', 'cost_center_id']);
        $this->assertEquals([[200.0, null], [500.0, $center->id]], $lines->map(fn ($l) => [(float) $l->credit, $l->cost_center_id])->all());
        $this->assertNull(DB::table('journal_entry_lines')->where('journal_entry_id', $entry->id)->where('account_id', app(AccountMap::class)->id('retained_earnings'))->value('cost_center_id'), 'The result is not spread over centres.');

        // The centre's year still reads 500 (the closing does not hide it), and the next year opens from zero.
        $reports = app(AccountingReports::class);
        $closedYear = $reports->costCenterStatement($center, Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'));
        $this->assertSame([500.0, 0.0], [$closedYear['period_debit'], $closedYear['period_credit']]);
        $this->assertSame(0.0, $reports->costCenterStatement($center, Carbon::parse('2027-01-01'), Carbon::parse('2027-12-31'))['opening']);
    }

    // ───── Item 2: snapshots and reconciliation ─────

    public function test_closing_keeps_the_balances_and_a_later_change_inside_the_year_is_caught(): void
    {
        $this->close();
        $snapshots = app(YearEndSnapshots::class);
        $year = $this->year();

        $this->assertTrue($snapshots->hasBalances($year));
        $this->assertSame([], $snapshots->balanceDifferences($year));
        $this->assertSame(0.0, $snapshots->residualResult($year, $this->a->id), 'Revenue and expense start the next year from zero.');
        $this->assertSame(1000.0, (float) FiscalYearClosing::where('branch_id', $this->a->id)->value('net_result'));
        $cash = app(AccountMap::class)->id('default_cash');
        $this->assertSame(1000.0, (float) DB::table('fiscal_year_balance_snapshots')->where('fiscal_year_id', $year->id)->where('account_id', $cash)->value('balance'));

        // Something reaches the closed year behind the ledger's back (a restore, a repair script).
        DB::table('journal_entry_lines')->where('account_id', $cash)->where('debit', 1000)->update(['debit' => 1100]);

        $differences = $snapshots->balanceDifferences($year);
        $this->assertSame([[$cash, 1000.0, 1100.0, 100.0]], array_map(fn ($d) => [$d['account_id'], $d['snapshot'], $d['ledger'], $d['difference']], $differences));

        // The next year cannot be closed on top of an opening that moved.
        Carbon::setTestNow('2028-01-10 09:00:00');
        $next = FiscalYear::whereDate('start_date', '2027-01-01')->first() ?? app(FiscalCalendar::class)->createYear(Carbon::parse('2027-01-01'), $this->company->id);
        $item = collect(app(ClosingChecklist::class)->forYear($next))->firstWhere('key', 'prior_year');
        $this->assertSame(['fail', 1], [$item['status'], $item['count']]);

        $this->get(route('accounting.controls.show', ['report' => 'year-reconciliation', 'fiscal_year_id' => $year->id]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('table.rows', fn ($rows) => collect($rows)->contains(fn ($r) => (float) $r['difference'] === 100.0)));
    }

    public function test_reopening_drops_the_snapshots_and_closing_again_takes_new_ones(): void
    {
        $this->close();
        app(YearEndClosing::class)->reopen($this->year(), 'تصحيح قيد');

        $this->assertFalse(app(YearEndSnapshots::class)->hasBalances($this->year()));
        $this->assertNull($this->year()->closed_period_ids);

        $this->entry($this->a, 'general_expense', 'default_cash', 300, [], '2026-11-01');
        app(YearEndClosing::class)->close($this->year());

        $this->assertSame([], app(YearEndSnapshots::class)->balanceDifferences($this->year()));
        $this->assertSame(700.0, (float) FiscalYearClosing::where('branch_id', $this->a->id)->value('net_result'));
    }

    // ───── Item 3: inventory ─────

    public function test_stock_is_snapshotted_at_closing_and_cannot_move_inside_the_closed_year(): void
    {
        $warehouse = Warehouse::create(['name_ar' => 'رئيسي', 'code' => 'W1', 'is_main' => true, 'is_active' => true]);
        $product = Product::create(['name_ar' => 'صنف', 'sku' => 'P-1', 'selling_price' => 100, 'purchase_price' => 0, 'track_inventory' => true, 'is_active' => true]);
        app(StockService::class)->receive(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 10, 'unit_cost' => 7, 'type' => 'purchase', 'date' => '2026-04-01']);

        $this->close();
        $year = $this->year();

        $row = DB::table('fiscal_year_stock_snapshots')->where('fiscal_year_id', $year->id)->first();
        $this->assertSame([$warehouse->id, $product->id, 10.0, 70.0], [(int) $row->warehouse_id, (int) $row->product_id, (float) $row->quantity, (float) $row->value]);
        $this->assertSame([], app(YearEndSnapshots::class)->stockDifferences($year));

        // A movement with no journal entry of its own is refused by the closed period all the same.
        try {
            app(StockService::class)->receive(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 1, 'unit_cost' => 0, 'type' => 'adjustment', 'date' => '2026-12-20']);
            $this->fail('Stock moved inside a closed year.');
        } catch (AccountingException) {
        }
        $this->assertSame(10.0, app(StockService::class)->onHand($product->id));

        // The new year is open: the same movement goes through there, and the closed year's snapshot still matches.
        app(StockService::class)->receive(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 1, 'unit_cost' => 0, 'type' => 'adjustment', 'date' => '2027-01-05']);
        $this->assertSame([], app(YearEndSnapshots::class)->stockDifferences($year));

        $this->get(route('accounting.controls.show', ['report' => 'inventory-reconciliation', 'fiscal_year_id' => $year->id]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('table.rows', fn ($rows) => collect($rows)->contains(fn ($r) => (float) $r['value'] === 70.0)));
    }

    public function test_open_stock_documents_and_negative_stock_are_closing_warnings(): void
    {
        $warehouse = Warehouse::create(['name_ar' => 'رئيسي', 'code' => 'W1', 'is_main' => true, 'is_active' => true]);
        $product = Product::create(['name_ar' => 'صنف', 'sku' => 'P-1', 'selling_price' => 100, 'purchase_price' => 0, 'track_inventory' => true, 'is_active' => true]);
        DB::table('stock_movements')->insert(['company_id' => $this->company->id, 'product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'type' => 'sale', 'date' => '2026-05-01',
            'quantity' => -3, 'unit_cost' => 0, 'total_cost' => 0, 'balance_quantity' => -3, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('stock_counts')->insert(['company_id' => $this->company->id, 'count_number' => 'CNT-1', 'warehouse_id' => $warehouse->id, 'count_date' => '2026-12-30', 'count_type' => 'full', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);

        $this->afterYearEnd();
        $items = collect(app(ClosingChecklist::class)->forYear($this->year()))->keyBy('key');

        $this->assertSame(['warn', 1], [$items['negative_stock']['status'], $items['negative_stock']['count']]);
        $this->assertSame(['warn', 1], [$items['stock_counts']['status'], $items['stock_counts']['count']]);
        $this->assertSame('ok', $items['stock_transfers']['status']);
        $this->assertSame([], app(ClosingChecklist::class)->blockers($this->year()));
    }

    // ───── Item 9: reopening ─────

    public function test_reopening_needs_its_own_permission_and_a_reason(): void
    {
        $this->close();
        $route = route('accounting.fiscal-years.reopen', $this->year()->id);

        $this->post($route)->assertSessionHasErrors('reason');
        $this->post($route, ['reason' => 'x'])->assertSessionHasErrors('reason');
        $this->assertTrue($this->year()->isClosed());

        // An accountant who may close years but was not given «reopen».
        $accountant = $this->userWithRole($this->company, 'accountant');
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);
        $accountant->roles->first()->revokePermissionTo('accounting.fiscal_years.reopen');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($accountant->fresh());
        $this->assertTrue($accountant->fresh()->can('accounting.fiscal_years.approve'));
        $this->post($route, ['reason' => 'تصحيح فاتورة منسية'])->assertForbidden();
        $this->assertTrue($this->year()->isClosed());

        $this->actingAs($this->owner);
        $this->post($route, ['reason' => 'تصحيح فاتورة منسية'])->assertSessionHasNoErrors();
        $this->assertFalse($this->year()->isClosed());
        $this->assertSame('تصحيح فاتورة منسية', AuditLog::where('event', 'fiscal_year.reopened')->value('reason'));
    }

    public function test_a_year_closed_in_part_can_be_reopened(): void
    {
        $this->entry($this->b, 'default_cash', 'sales_revenue', 400);
        $this->entry($this->b, 'default_cash', 'sales_revenue', 50, [], '2026-04-01', 'draft');
        $this->close('passed');

        $this->assertFalse($this->year()->isClosed());
        $this->assertSame(1, FiscalYearClosing::count());

        app(YearEndClosing::class)->reopen($this->year(), 'إقفال فرع بالخطأ');

        $this->assertSame(0, FiscalYearClosing::count());
        $this->assertSame('reversed', JournalEntry::where('entry_type', 'closing')->value('status'));
        $this->assertFalse(app(YearEndSnapshots::class)->hasBalances($this->year()));
    }

    public function test_a_period_closed_by_hand_before_the_year_end_stays_closed_after_reopening(): void
    {
        $january = FiscalPeriod::where('fiscal_year_id', $this->year()->id)->orderBy('start_date')->firstOrFail();
        $january->update(['status' => 'closed']);

        $this->close();
        app(YearEndClosing::class)->reopen($this->year(), 'تصحيح قيد');

        $this->assertSame('closed', $january->fresh()->status);
        $this->assertSame(0, FiscalPeriod::where('fiscal_year_id', $this->year()->id)->where('id', '!=', $january->id)->where('status', '!=', 'open')->count());
    }

    // ───── Item 1: preview, report, and no second closing ─────

    public function test_the_close_page_previews_the_entry_and_the_closing_leaves_a_report(): void
    {
        $this->afterYearEnd();
        $this->get(route('accounting.fiscal-years.close-form', $this->year()->id))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('preview.0.name', 'الرياض')->where('preview.0.net', 1000)->has('preview.0.lines', 2));

        $this->post(route('accounting.fiscal-years.close', $this->year()->id), ['mode' => 'all'])
            ->assertRedirect(route('accounting.fiscal-years.closing-report', $this->year()->id));

        $this->get(route('accounting.fiscal-years.closing-report', $this->year()->id))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Accounting/FiscalYears/ClosingReport')
                ->where('closings.0.branch', 'الرياض')->where('closings.0.net_result', 1000)->where('closings.0.residual', 0)
                ->where('snapshot.balances', true)->where('snapshot.balance_differences', 0));

        $this->get(route('accounting.fiscal-years.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('years', fn ($years) => collect($years)->contains(fn ($y) => $y['closings_count'] > 0)));
    }

    public function test_a_branch_is_never_closed_twice_in_the_same_year(): void
    {
        $this->close();
        $entries = JournalEntry::where('entry_type', 'closing')->count();

        try {
            app(YearEndClosing::class)->close($this->year());
            $this->fail('A closed year was closed again.');
        } catch (AccountingException) {
        }

        $this->assertSame($entries, JournalEntry::where('entry_type', 'closing')->count());
    }

    // ───── Item 11: trial balance before closing ─────

    public function test_the_trial_balance_can_show_a_closed_year_before_its_closing_entries(): void
    {
        $this->close();
        $revenue = app(AccountMap::class)->id('sales_revenue');
        $row = fn (bool $before) => collect(app(AccountingReports::class)->trialBalance(Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'), false, null, null, $before)['rows'])->firstWhere('id', $revenue);

        $this->assertSame(0.0, round($row(false)['closing_credit'] - $row(false)['closing_debit'], 2), 'After closing the revenue account is empty.');
        $this->assertSame(1000.0, round($row(true)['closing_credit'] - $row(true)['closing_debit'], 2));

        $this->get(route('accounting.trial-balance.index', ['start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'before_closing' => 1]))->assertOk();
    }
}
