<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Equipment;
use App\Models\EquipmentReading;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Reports\ExtraReports;
use App\Services\Reports\ReportCatalog;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Equipment, HR and inventory reports as catalog tables: Excel / PDF, module and permission gates. */
class ExtraReportsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-06-30 10:00:00');
        $this->company = Company::factory()->create();
        app(AccountingSetupService::class)->provision($this->company);
        app(TenantManager::class)->setTenant($this->company);
        $this->actingAs($this->userWithRole($this->company));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    public function test_every_extra_report_exports_to_excel_and_pdf(): void
    {
        $loader = Equipment::create(['code' => 'LD-1', 'name' => 'شيول', 'meter_type' => 'hours', 'status' => 'available']);
        EquipmentReading::create(['equipment_id' => $loader->id, 'date' => '2026-06-10', 'worked_hours' => 8]);

        foreach (array_keys(ExtraReports::PERMISSIONS) as $key) {
            $query = ['start_date' => '2026-06-01', 'end_date' => '2026-06-30', 'month' => '2026-06'];
            $xlsx = $this->get(route('reports.export', ['report' => $key, 'format' => 'xlsx'] + $query));
            $this->assertSame(200, $xlsx->getStatusCode(), "xlsx of {$key}");
            $pdf = $this->get(route('reports.export', ['report' => $key, 'format' => 'pdf'] + $query));
            $this->assertSame(200, $pdf->getStatusCode(), "pdf of {$key}");
            $this->assertStringStartsWith('%PDF', $pdf->getContent(), "pdf of {$key}");
        }
    }

    public function test_the_equipment_hours_report_carries_the_hours_and_a_total(): void
    {
        $loader = Equipment::create(['code' => 'LD-1', 'name' => 'شيول', 'meter_type' => 'hours', 'status' => 'available']);
        foreach (['2026-06-10' => 8, '2026-06-11' => 4] as $day => $h) {
            EquipmentReading::create(['equipment_id' => $loader->id, 'date' => $day, 'worked_hours' => $h]);
        }

        $table = app(ReportCatalog::class)->build('equipment-hours', request()->duplicate(['start_date' => '2026-06-01', 'end_date' => '2026-06-30', 'group' => 'month']));
        $this->assertSame(['period', 'code', 'name', 'hours', 'days', 'operator'], array_column($table['columns'], 'key'));
        $this->assertSame(12.0, (float) $table['rows'][0]['hours']);
        $this->assertSame('الإجمالي', collect($table['rows'])->last()['period']);
    }

    public function test_a_report_of_a_module_that_is_off_is_not_there_and_the_permission_is_needed(): void
    {
        $query = ['report' => 'equipment-hours', 'format' => 'xlsx', 'start_date' => '2026-06-01', 'end_date' => '2026-06-30'];
        $this->get(route('reports.export', $query))->assertOk();

        $this->actingAs($this->userWithRole($this->company, 'sales'));
        $this->get(route('reports.export', $query))->assertForbidden();

        $this->actingAs($this->userWithRole($this->company));
        $this->company->setSetting('disabled_modules', ['equipment', 'hr'], 'general', 'json');
        $this->get(route('reports.export', $query))->assertNotFound();
        $this->get(route('reports.export', ['report' => 'hr-gosi', 'format' => 'xlsx']))->assertNotFound();
        // The inventory reports belong to no optional module.
        $this->get(route('reports.export', ['report' => 'inv-valuation', 'format' => 'xlsx']))->assertOk();
    }
}
