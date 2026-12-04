<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CostCenter;
use App\Models\PrintTemplate;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\PostingService;
use App\Services\Reports\ReportCatalog;
use App\Services\Reports\ReportTemplates;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The print design of each report: standard print without one, the designed PDF with one. */
class ReportTemplateTest extends TestCase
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
        $cc = CostCenter::create(['code' => 'M-1', 'name_ar' => 'شيول', 'is_active' => true]);
        app(PostingService::class)->post(['date' => '2026-06-05', 'description' => 'صيانة', 'lines' => [['role' => 'maintenance_expense', 'debit' => 300, 'cost_center_id' => $cc->id], ['role' => 'default_cash', 'credit' => 300]]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    public function test_every_report_of_the_catalog_has_a_name_in_the_designer(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(ReportCatalog::PERMISSIONS), array_keys(ReportTemplates::TITLES));
        $this->get(route('templates.index'))->assertOk()->assertInertia(fn ($p) => $p->has('reports', count(ReportTemplates::TITLES)));

        // A report of a module that is off is not offered.
        $this->company->setSetting('disabled_modules', ['equipment'], 'general', 'json');
        $this->get(route('templates.index'))->assertInertia(fn ($p) => $p->where('reports', fn ($r) => collect($r)->pluck('key')->doesntContain('equipment-hours') && collect($r)->pluck('key')->contains('inv-valuation')));
    }

    public function test_opening_a_report_makes_its_design_from_the_standard_one(): void
    {
        $this->get(route('templates.reports.open', 'cost-center-statement'))->assertRedirect();
        $template = PrintTemplate::where('template_type', 'report:cost-center-statement')->firstOrFail();
        $this->assertSame('report', $template->layout_data['mode']);
        $this->assertContains('debit', array_column($template->layout_data['table']['columns'], 'key'));

        // Opening again does not make a second one; the report templates are not in the documents' list.
        $this->get(route('templates.reports.open', 'cost-center-statement'));
        $this->assertSame(1, PrintTemplate::where('template_type', 'report:cost-center-statement')->count());
        $this->get(route('templates.index'))->assertInertia(fn ($p) => $p->where('templates', [])->where('reports.12.template_id', $template->id));
        $this->get(route('templates.reports.designer', $template))->assertOk()->assertInertia(fn ($p) => $p->component('Templates/ReportDesigner')->where('report.key', 'cost-center-statement')->has('sample.rows'));
        $this->get(route('templates.reports.open', 'nope'))->assertNotFound();
    }

    public function test_the_design_is_saved_sanitized_and_applied_to_the_table(): void
    {
        $this->get(route('templates.reports.open', 'cost-center-statement'));
        $template = PrintTemplate::where('template_type', 'report:cost-center-statement')->firstOrFail();
        $columns = $template->layout_data['table']['columns'];

        // Hide the entry column, rename the debit one, move the credit first; hostile values are clamped.
        $layout = $template->layout_data;
        $layout['table']['columns'] = array_values(array_merge(
            array_filter($columns, fn ($c) => $c['key'] === 'credit'),
            array_map(fn ($c) => $c['key'] === 'entry' ? ['visible' => false] + $c : ($c['key'] === 'debit' ? ['label' => 'عليه'] + $c : $c), array_filter($columns, fn ($c) => $c['key'] !== 'credit')),
        ));
        $layout['page'] = ['orientation' => 'landscape', 'size' => 'A9', 'margin' => 999, 'font_size' => 1];
        $layout['header']['title'] = str_repeat('س', 500);
        $layout['table']['header_bg'] = 'url(javascript:alert(1))';
        $this->put(route('templates.reports.update', $template), ['layout' => $layout])->assertSessionHasNoErrors();

        $saved = $template->fresh()->layout_data;
        $this->assertSame('credit', $saved['table']['columns'][0]['key']);
        $this->assertEquals(['landscape', 'A4', 30, 7], [$saved['page']['orientation'], $saved['page']['size'], $saved['page']['margin'], $saved['page']['font_size']]);
        $this->assertSame(120, mb_strlen($saved['header']['title']));
        $this->assertSame('#f1f5f9', $saved['table']['header_bg']);

        $table = app(ReportCatalog::class)->build('cost-center-statement', request()->duplicate(['cost_center_id' => CostCenter::value('id'), 'start_date' => '2026-06-01', 'end_date' => '2026-06-30']));
        $applied = app(ReportTemplates::class)->apply($table, $saved);
        $keys = array_column($applied['columns'], 'key');
        $this->assertSame('credit', $keys[0]);
        $this->assertNotContains('entry', $keys);
        $this->assertSame('عليه', collect($applied['columns'])->firstWhere('key', 'debit')['label']);
    }

    public function test_a_designed_report_prints_with_its_design_and_the_others_the_standard_way(): void
    {
        $query = ['cost_center_id' => CostCenter::value('id'), 'start_date' => '2026-06-01', 'end_date' => '2026-06-30'];
        $standard = $this->get(route('reports.export', ['report' => 'cost-center-statement', 'format' => 'pdf'] + $query))->assertOk();
        $this->assertStringStartsWith('%PDF', $standard->getContent());

        $this->get(route('templates.reports.open', 'cost-center-statement'));
        $template = PrintTemplate::where('template_type', 'report:cost-center-statement')->firstOrFail();
        $layout = $template->layout_data;
        $layout['page']['orientation'] = 'landscape';
        $layout['footer']['signatures'] = ['المحاسب', 'المدير'];
        $this->put(route('templates.reports.update', $template), ['layout' => $layout]);

        $designed = $this->get(route('reports.export', ['report' => 'cost-center-statement', 'format' => 'pdf', 'inline' => 1] + $query))->assertOk();
        $this->assertStringStartsWith('%PDF', $designed->getContent());
        $this->assertStringContainsString('inline', $designed->headers->get('Content-Disposition'));
        $this->assertNotSame(md5($standard->getContent()), md5($designed->getContent()));
        $this->get(route('templates.reports.pdf', $template))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Another report is untouched; the page carries which reports are designed (the print button follows it).
        $this->assertTrue(app(ReportTemplates::class)->forReport('ledger') === null);
        $this->get(route('dashboard'))->assertInertia(fn ($p) => $p->where('reportTemplates.cost-center-statement', true));

        // Back to the standard print.
        $this->delete(route('templates.reports.reset', $template))->assertRedirect(route('templates.index'));
        $this->assertSame(0, PrintTemplate::where('template_type', 'like', 'report:%')->count());
        $this->assertSame('%PDF', substr($this->get(route('reports.export', ['report' => 'cost-center-statement', 'format' => 'pdf'] + $query))->getContent(), 0, 4));
    }

    public function test_it_needs_the_templates_permission(): void
    {
        $this->actingAs($this->userWithRole($this->company, 'sales'));
        $this->get(route('templates.reports.open', 'ledger'))->assertForbidden();
        $this->assertSame(0, PrintTemplate::where('template_type', 'like', 'report:%')->count());
    }
}
