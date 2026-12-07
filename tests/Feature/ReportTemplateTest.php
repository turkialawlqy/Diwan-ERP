<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CostCenter;
use App\Models\PrintTemplate;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\PostingService;
use App\Services\Reports\ReportCatalog;
use App\Services\Reports\ReportFreeform;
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

    public function test_every_report_prints_with_the_built_in_free_design_without_any_setup(): void
    {
        $query = ['cost_center_id' => CostCenter::value('id'), 'start_date' => '2026-06-01', 'end_date' => '2026-06-30'];
        $pdf = $this->get(route('reports.export', ['report' => 'cost-center-statement', 'format' => 'pdf', 'inline' => 1] + $query))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('inline', $pdf->headers->get('Content-Disposition'));
        $this->assertSame(0, PrintTemplate::count(), 'printing makes no template');

        // The built-in design heads the page in the middle: the company, the report and its period.
        $designs = app(ReportTemplates::class);
        $layout = $designs->builtIn('cost-center-statement', $designs->columnsOf('cost-center-statement'), $this->company->id);
        $page = $layout['page']['width'];
        foreach (['{{company.name}}', '{{report.title}}', '{{report.subtitle}}'] as $field) {
            $el = collect($layout['elements'])->firstWhere('content', $field);
            $this->assertSame('center', $el['style']['align'], $field);
            $this->assertEqualsWithDelta($page / 2, $el['x'] + $el['w'] / 2, 0.01, $field.' is centred on the page');
        }
        $this->assertContains('debit', array_column(collect($layout['elements'])->firstWhere('type', 'table')['columns'], 'key'));
    }

    public function test_opening_a_report_makes_its_design_from_the_built_in_one(): void
    {
        $this->get(route('templates.reports.open', 'cost-center-statement'))->assertRedirect();
        $template = PrintTemplate::where('template_type', 'report:cost-center-statement')->firstOrFail();
        $this->assertTrue(ReportTemplates::isFreeform($template));
        $this->assertRedirectsToDesigner($template);

        // Opening again does not make a second one; the report templates are not in the documents' list.
        $this->get(route('templates.reports.open', 'cost-center-statement'));
        $this->assertSame(1, PrintTemplate::where('template_type', 'report:cost-center-statement')->count());
        $this->get(route('templates.index'))->assertInertia(fn ($p) => $p->where('templates', [])->where('reports.12.template_id', $template->id)->where('reports.12.edited', false));
        $this->get(route('templates.reports.open', 'nope'))->assertNotFound();

        // The same designer as the invoice's, with the report's own fields and columns.
        $this->get(route('templates.designer', $template))->assertOk()->assertInertia(fn ($p) => $p->component('Templates/FreeformDesigner')
            ->where('report.key', 'cost-center-statement')->where('catalogue.is_report', true)->has('catalogue.columns.0.key'));
    }

    protected function assertRedirectsToDesigner(PrintTemplate $template): void
    {
        $this->get(route('templates.reports.open', ReportTemplates::keyOf($template)))->assertRedirect(route('templates.designer', $template));
    }

    public function test_a_designed_report_prints_with_its_design_until_it_is_reset(): void
    {
        $query = ['cost_center_id' => CostCenter::value('id'), 'start_date' => '2026-06-01', 'end_date' => '2026-06-30'];
        $builtIn = $this->get(route('reports.export', ['report' => 'cost-center-statement', 'format' => 'pdf'] + $query))->assertOk()->getContent();

        $this->get(route('templates.reports.open', 'cost-center-statement'));
        $template = PrintTemplate::where('template_type', 'report:cost-center-statement')->firstOrFail();
        $layout = $template->layout_data['freeform'];
        $layout['page']['orientation'] = 'landscape';
        $layout['elements'][] = ['type' => 'text', 'x' => 10, 'y' => 190, 'w' => 60, 'h' => 6, 'content' => 'المراجع'];
        $layout['elements'][] = ['type' => 'script', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10];
        $this->post(route('templates.preview', $template), ['freeform' => $layout])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->put(route('templates.update', $template), ['name' => 'كشف المركز', 'freeform' => $layout])->assertSessionHasNoErrors();

        $saved = $template->fresh()->layout_data['freeform'];
        $this->assertSame('كشف المركز', $template->fresh()->name);
        $this->assertSame('landscape', $saved['page']['orientation']);
        $this->assertNotContains('script', array_column($saved['elements'], 'type'));
        $this->assertContains('المراجع', array_column($saved['elements'], 'content'));

        $designed = $this->get(route('reports.export', ['report' => 'cost-center-statement', 'format' => 'pdf'] + $query))->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', $designed);
        $this->assertEquals([297, 210], [$saved['page']['width'], $saved['page']['height']], 'the design turned the page');
        $this->assertNotSame(md5($builtIn), md5($designed));

        // Another report is untouched; the page carries which reports the company designed.
        $this->assertNull(app(ReportTemplates::class)->forReport('ledger'));
        $this->get(route('dashboard'))->assertInertia(fn ($p) => $p->where('reportTemplates.cost-center-statement', true));

        // Back to the built-in design.
        $this->delete(route('templates.reports.reset', $template))->assertRedirect(route('templates.index'));
        $this->assertSame(0, PrintTemplate::where('template_type', 'like', 'report:%')->count());
        $this->assertStringStartsWith('%PDF', $this->get(route('reports.export', ['report' => 'cost-center-statement', 'format' => 'pdf'] + $query))->getContent());
    }

    public function test_a_report_design_starts_from_the_new_template_page(): void
    {
        $this->get(route('templates.create'))->assertOk()->assertInertia(fn ($p) => $p->where('reports', fn ($r) => collect($r)->contains('key', 'ledger')));
        $this->followingRedirects()->post(route('templates.store'), ['name' => 'كشف حساب مروّس', 'template_type' => 'report:ledger'])->assertOk();
        $template = PrintTemplate::where('template_type', 'report:ledger')->firstOrFail();
        $this->assertTrue(ReportTemplates::isFreeform($template));
        $this->assertSame('كشف حساب مروّس', $template->name);

        // Choosing it again opens the same design.
        $this->followingRedirects()->post(route('templates.store'), ['name' => 'x', 'template_type' => 'report:ledger'])->assertOk();
        $this->assertSame(1, PrintTemplate::where('template_type', 'report:ledger')->count());
        $this->assertSame('كشف حساب مروّس', $template->fresh()->name);
        $this->post(route('templates.store'), ['name' => 'x', 'template_type' => 'report:nope'])->assertNotFound();
        $this->post(route('templates.store'), ['name' => 'x', 'template_type' => 'invoice_a4'])->assertSessionHasErrors('template_type');
    }

    public function test_designs_of_the_retired_quick_designer_are_not_used_and_start_over_when_opened(): void
    {
        $old = PrintTemplate::create(['template_type' => 'report:cost-center-statement', 'name' => 'قديم', 'layout_data' => ['mode' => 'report', 'table' => ['columns' => []]], 'is_default' => true]);
        $this->assertNull(app(ReportTemplates::class)->forReport('cost-center-statement'));
        $query = ['cost_center_id' => CostCenter::value('id'), 'start_date' => '2026-06-01', 'end_date' => '2026-06-30'];
        $this->assertStringStartsWith('%PDF', $this->get(route('reports.export', ['report' => 'cost-center-statement', 'format' => 'pdf'] + $query))->assertOk()->getContent());

        $this->get(route('templates.designer', $old))->assertRedirect(route('templates.reports.open', 'cost-center-statement'));
        $this->get(route('templates.reports.open', 'cost-center-statement'))->assertRedirect(route('templates.designer', $old));
        $this->assertTrue(ReportTemplates::isFreeform($old->fresh()));
        $this->assertSame(1, PrintTemplate::where('template_type', 'report:cost-center-statement')->count());

        // A document's old template becomes a free design of its document.
        $invoice = PrintTemplate::create(['template_type' => 'invoice_a4', 'name' => 'فاتورة قديمة', 'layout_data' => PrintTemplate::getDefaultLayoutData(), 'is_default' => true]);
        $this->get(route('templates.designer', $invoice))->assertOk()->assertInertia(fn ($p) => $p->component('Templates/FreeformDesigner')->where('template.template_type', 'invoice'));
        $this->assertSame('freeform', $invoice->fresh()->layout_data['mode']);
    }

    public function test_every_report_gets_its_free_design_in_the_templates_list(): void
    {
        $this->get(route('templates.index'))->assertOk()->assertInertia(fn ($p) => $p->where('templates', [])
            ->where('reports', fn ($r) => collect($r)->firstWhere('key', 'cost-center-statement')['template_id'] !== null && collect($r)->where('edited', true)->isEmpty()));
        $made = PrintTemplate::where('template_type', 'like', 'report:%')->count();
        $this->assertGreaterThan(20, $made);
        $template = PrintTemplate::where('template_type', 'report:cost-center-statement')->firstOrFail();
        $this->assertTrue(ReportTemplates::isUntouched($template));

        // Opening the list again makes nothing more; an untouched design prints as the built-in one.
        $this->get(route('templates.index'));
        $this->assertSame($made, PrintTemplate::where('template_type', 'like', 'report:%')->count());

        // Saved in the designer, it is the company's own; reset, the ready one comes back with the list.
        $this->put(route('templates.update', $template), ['freeform' => $template->layout_data['freeform']])->assertSessionHasNoErrors();
        $this->assertFalse(ReportTemplates::isUntouched($template->fresh()));
        $this->get(route('templates.index'))->assertInertia(fn ($p) => $p->where('reports', fn ($r) => collect($r)->firstWhere('key', 'cost-center-statement')['edited'] === true));
        $this->delete(route('templates.reports.reset', $template));
        $this->get(route('templates.index'))->assertInertia(fn ($p) => $p->where('reports', fn ($r) => collect($r)->firstWhere('key', 'cost-center-statement')['edited'] === false));
    }

    public function test_money_prints_as_accounting_packages_print_it(): void
    {
        $this->assertSame('1,250.50', ReportFreeform::money(1250.5));
        $this->assertSame('(300.00)', ReportFreeform::money(-300));
        $this->assertSame('-', ReportFreeform::money(0));
        $this->assertSame('', ReportFreeform::money(null));
    }

    public function test_it_needs_the_templates_permission(): void
    {
        $this->actingAs($this->userWithRole($this->company, 'sales'));
        $this->get(route('templates.reports.open', 'ledger'))->assertForbidden();
        $this->assertSame(0, PrintTemplate::where('template_type', 'like', 'report:%')->count());
    }
}
