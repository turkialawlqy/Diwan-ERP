<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CostCenter;
use App\Services\Accounting\AccountingReports;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\PostingService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** The statement of a cost centre: every account booked on it, debit and credit, without picking each account. */
class CostCenterStatementTest extends TestCase
{
    use RefreshDatabase;

    protected CostCenter $machine;

    protected CostCenter $part;

    protected CostCenter $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-06-30 10:00:00');
        $company = Company::factory()->create();
        app(AccountingSetupService::class)->provision($company);
        app(TenantManager::class)->setTenant($company);
        $this->actingAs($this->userWithRole($company));
        $this->machine = CostCenter::create(['code' => 'M-1', 'name_ar' => 'الشيول', 'is_active' => true]);
        $this->part = CostCenter::create(['code' => 'M-1-A', 'name_ar' => 'محرك الشيول', 'parent_id' => $this->machine->id, 'is_active' => true]);
        $this->other = CostCenter::create(['code' => 'X-1', 'name_ar' => 'آخر', 'is_active' => true]);

        $post = fn (string $date, string $role, float $amount, CostCenter $center, string $cash = 'default_cash') => app(PostingService::class)->post([
            'date' => $date, 'description' => $role, 'lines' => [['role' => $role, 'debit' => $amount, 'cost_center_id' => $center->id], ['role' => $cash, 'credit' => $amount]],
        ]);
        $post('2026-06-05', 'maintenance_expense', 300, $this->machine);   // spare parts
        $post('2026-06-10', 'salaries_expense', 1000, $this->machine);     // wages booked on the machine's centre
        $post('2026-06-12', 'maintenance_expense', 50, $this->part);       // a sub-centre
        $post('2026-06-15', 'maintenance_expense', 700, $this->other);     // another centre: never counted
        $post('2026-05-20', 'maintenance_expense', 25, $this->machine);    // before the period: opening
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    public function test_the_centre_alone_gives_every_account_booked_on_it(): void
    {
        $s = app(AccountingReports::class)->costCenterStatement($this->machine, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'), 50, false);

        $this->assertSame(25.0, $s['opening']);
        $this->assertSame(1300.0, $s['period_debit']);
        $this->assertSame(0.0, $s['period_credit']);
        $this->assertSame(1325.0, $s['closing']);
        $names = array_column($s['accounts'], 'net', 'name_ar');
        $this->assertCount(2, $names);                 // the maintenance and the salaries accounts, not picked one by one
        $this->assertSame([300.0, 1000.0], array_values(array_map('floatval', collect($s['accounts'])->sortBy('net')->pluck('net')->all())));
        $this->assertSame(2, $s['lines']->total());
        $this->assertSame([325.0, 1325.0], $s['lines']->getCollection()->pluck('balance')->all()); // running: opening 25 + 300, then + 1000
    }

    public function test_sub_centres_are_included_by_default(): void
    {
        $s = app(AccountingReports::class)->costCenterStatement($this->machine, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));

        $this->assertSame(1350.0, $s['period_debit']);
        $this->assertSame(2, $s['center']['centers']);
        $this->assertSame(3, $s['lines']->total());
    }

    public function test_the_ledger_page_opens_on_the_centre_alone_and_keeps_the_account_mode(): void
    {
        $this->get(route('accounting.ledger.index', ['cost_center_id' => $this->machine->id, 'start_date' => '2026-06-01', 'end_date' => '2026-06-30']))
            ->assertOk()->assertInertia(fn ($p) => $p->component('Accounting/Ledger/Index')->where('selectedAccount', null)
            ->where('costStatement.period_debit', 1350)->has('costStatement.accounts', 2)->where('ledger', null));

        // With an account chosen it is the usual single-account ledger, narrowed to the centre.
        $account = app(AccountMap::class)->id('maintenance_expense');
        $this->get(route('accounting.ledger.index', ['account_id' => $account, 'cost_center_id' => $this->machine->id, 'start_date' => '2026-06-01', 'end_date' => '2026-06-30']))
            ->assertOk()->assertInertia(fn ($p) => $p->where('costStatement', null)->where('ledger.period_debit', 300));
    }

    public function test_it_exports_to_excel_with_the_account_summary_and_totals(): void
    {
        $response = $this->get(route('reports.export', ['report' => 'cost-center-statement', 'format' => 'xlsx', 'cost_center_id' => $this->machine->id, 'start_date' => '2026-06-01', 'end_date' => '2026-06-30']))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'ccs').'.xlsx';
        file_put_contents($path, $response->getContent());
        $text = json_encode(IOFactory::load($path)->getActiveSheet()->toArray(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('1,350.00', $text);
        $this->assertStringContainsString('الإجمالي', $text);
    }
}
