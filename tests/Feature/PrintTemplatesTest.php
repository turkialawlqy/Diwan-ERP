<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\PosOrder;
use App\Models\PosRegister;
use App\Models\PosSession;
use App\Models\PrintTemplate;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\PurchaseReturn;
use App\Models\SubscriptionPlan;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WorkCenter;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Documents\DocumentPdf;
use App\Services\Documents\FreeformLayout;
use App\Services\Documents\FreeformPresets;
use App\Services\Documents\TemplateData;
use App\Services\Documents\TemplateExtras;
use App\Services\Reports\PrintedReports;
use App\Services\Reports\ReportTemplates;
use App\Services\Saas\SubscriptionService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Everything prints through the template designer: each document is a kind with its own fields, columns and starting layout. */
class PrintTemplatesTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15 10:00:00');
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

    public function test_every_spec_kind_can_be_designed_and_previews_from_its_sample(): void
    {
        foreach (array_keys(TemplateExtras::SPECS) as $kind) {
            $this->assertArrayHasKey($kind, TemplateData::KINDS, $kind);
            $spec = TemplateExtras::SPECS[$kind];

            // The starting layout keeps its own table columns through the sanitizer, and names only fields the kind offers.
            $layout = FreeformLayout::sanitize(FreeformPresets::for($kind), $this->company->id);
            $table = collect($layout['elements'])->firstWhere('type', 'table');
            $this->assertSame(array_column($spec['preset']['table'], 0), $table ? array_column($table['columns'], 'key') : [], $kind);
            $catalogue = TemplateData::catalogue($kind);
            $offered = collect($catalogue['groups'])->flatMap(fn ($g) => array_column($g['fields'], 'key'))->all();
            preg_match_all('/\{\{([a-z_.]+)\}\}/', json_encode($layout['elements']), $used);
            $this->assertSame([], array_values(array_diff(array_unique($used[1]), $offered)), "$kind: the preset uses fields the designer does not offer");
            // Every sample row carries every column of the kind.
            foreach ($spec['sample'][1] as $row) {
                $this->assertSame([], array_values(array_diff(array_keys($spec['columns']), array_keys($row))), "$kind: sample row misses columns");
            }

            $this->post(route('templates.store'), ['name' => 'تصميم '.$kind, 'mode' => 'freeform', 'template_type' => $kind])->assertSessionHasNoErrors();
            $template = PrintTemplate::latest('id')->first();
            $this->get(route('templates.designer', $template))->assertOk();
            $this->post(route('templates.preview', $template), ['freeform' => $template->layout_data['freeform']])->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertSame($spec['title'][0], $this->get(route('templates.data', $template))->assertOk()->json()['fields']['doc.title'], $kind);
        }
    }

    public function test_every_document_kind_is_offered_in_the_templates_screens(): void
    {
        // The screens take the kinds from the server, so a new kind shows without listing it again in the page.
        $kinds = array_keys(TemplateData::KINDS);
        $this->get(route('templates.index'))->assertInertia(fn ($page) => $page->where('documentKinds', fn ($offered) => array_keys(collect($offered)->all()) === $kinds)
            ->where('documentKinds.billing', 'مستخلص أعمال'));
        $this->get(route('templates.create'))->assertInertia(fn ($page) => $page->where('documentKinds.billing', 'مستخلص أعمال')->where('documentKinds.pos_receipt', TemplateData::KINDS['pos_receipt'][0]));
    }

    public function test_stock_payroll_and_production_documents_print_from_their_data(): void
    {
        $supplier = Supplier::create(['name' => 'مورد المواد', 'status' => 'active']);
        $customer = Customer::create(['name' => 'عميل التسليم', 'customer_type' => 'company', 'status' => 'active']);
        $warehouse = Warehouse::create(['name_ar' => 'رئيسي', 'code' => 'W1', 'is_main' => true, 'is_active' => true]);
        $product = Product::create(['name_ar' => 'أسمنت', 'sku' => 'P-1', 'selling_price' => 20, 'purchase_price' => 15, 'track_inventory' => true, 'is_active' => true]);

        $receipt = GoodsReceipt::create(['warehouse_id' => $warehouse->id, 'supplier_id' => $supplier->id, 'receipt_number' => 'GRN-1', 'receipt_date' => '2026-06-10', 'status' => 'received', 'total_value' => 750]);
        $receipt->items()->create(['product_id' => $product->id, 'item_name' => 'أسمنت', 'quantity' => 50, 'unit_cost' => 15, 'batch_number' => 'B-1', 'serials' => ['S1', 'S2']]);
        $return = PurchaseReturn::create(['supplier_id' => $supplier->id, 'warehouse_id' => $warehouse->id, 'return_number' => 'PRT-1', 'return_date' => '2026-06-11', 'reason' => 'تالف', 'settlement' => 'credit',
            'subtotal' => 100, 'tax_amount' => 15, 'total' => 115, 'status' => 'posted']);
        $return->items()->create(['product_id' => $product->id, 'item_name' => 'أسمنت', 'quantity' => 5, 'unit_price' => 20, 'tax_rate' => 15, 'tax_amount' => 15, 'total' => 115]);
        $note = DeliveryNote::create(['warehouse_id' => $warehouse->id, 'customer_id' => $customer->id, 'delivery_number' => 'DLV-1', 'delivery_date' => '2026-06-12', 'status' => 'delivered', 'receiver_name' => 'سالم']);
        $note->items()->create(['product_id' => $product->id, 'item_name' => 'أسمنت', 'quantity' => 4, 'unit_price' => 20, 'tax_rate' => 15, 'unit_cost' => 15]);
        $employee = Employee::create(['name' => 'أحمد', 'employee_number' => 'EMP-7', 'job_title' => 'محاسب', 'basic_salary' => 6000, 'status' => 'active', 'hire_date' => '2024-01-01']);
        $payroll = Payroll::create(['payroll_number' => 'PAY-2026-06', 'month' => 6, 'year' => 2026, 'total_basic' => 6000, 'total_allowances' => 2000, 'total_deductions' => 585, 'net_total' => 7415, 'status' => 'approved']);
        $slip = PayrollItem::create(['payroll_id' => $payroll->id, 'employee_id' => $employee->id, 'basic_salary' => 6000, 'allowances' => 2000, 'deductions' => 585, 'net_salary' => 7415,
            'housing_allowance' => 1500, 'transport_allowance' => 500, 'gosi_employee' => 585, 'gross_salary' => 8000, 'days_worked' => 30]);
        $order = ProductionOrder::create(['order_number' => 'MO-1', 'product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 10, 'planned_start' => '2026-06-14', 'status' => 'planned']);
        $order->materials()->create(['product_id' => $product->id, 'planned_quantity' => 30]);
        $center = WorkCenter::create(['code' => 'WC-1', 'name' => 'خط الخلط', 'type' => 'machine']);
        $order->operations()->create(['seq' => 10, 'name' => 'خلط', 'work_center_id' => $center->id, 'planned_minutes' => 120]);

        $data = app(TemplateData::class);
        $documents = ['goods_receipt' => $receipt, 'purchase_return' => $return, 'delivery_note' => $note, 'payslip' => $slip, 'production_order' => $order];
        foreach ($documents as $type => $document) {
            $built = $data->build($document->fresh());
            $this->assertNotEmpty($built['items'], $type);
            $this->assertSame([], array_values(array_diff(array_keys(TemplateExtras::SPECS[$type]['columns']), array_keys($built['items'][0]))), "$type: a row misses columns");
            $this->assertStringStartsWith('%PDF', $this->get(route('documents.pdf', ['type' => $type, 'id' => $document->id]))->assertOk()->getContent(), $type);
        }

        $this->assertSame(['GRN-1', 'مورد المواد', '750.00', 'S1، S2'], [$data->build($receipt)['fields']['doc.number'], $data->build($receipt)['fields']['party.name'], $data->build($receipt)['fields']['totals.total'], $data->build($receipt)['items'][0]['serials']]);
        $this->assertSame(['115.00', 'خصم من رصيد المورد'], [$data->build($return)['fields']['totals.total'], $data->build($return)['fields']['doc.settlement']]);
        $this->assertSame(['عميل التسليم', 'سالم', '80.00'], [$data->build($note)['fields']['party.name'], $data->build($note)['fields']['doc.receiver'], $data->build($note)['fields']['totals.total']]);
        $pay = $data->build($slip);
        $this->assertSame(['أحمد', '2026/06', '8,000.00', '585.00', '7,415.00', 4], [$pay['fields']['party.name'], $pay['fields']['doc.period'], $pay['fields']['totals.gross'], $pay['fields']['totals.deductions'], $pay['fields']['totals.total'], count($pay['items'])]);
        $job = $data->build($order);
        $this->assertSame(['مادة', 'عملية', '120'], [$job['items'][0]['type'], $job['items'][1]['type'], $job['fields']['totals.minutes']]);

        // The job card route and the payslip page hand out the template PDF, not a page to print.
        $this->assertStringStartsWith('%PDF', $this->get(route('manufacturing.orders.print', $order->id))->assertOk()->getContent());
        $this->get(route('hr.payroll.payslip', [$payroll->id, $slip->id]))->assertInertia(fn ($page) => $page->where('pdfUrl', route('documents.pdf', ['type' => 'payslip', 'id' => $slip->id])));
    }

    public function test_statements_and_summary_reports_print_through_their_report_design(): void
    {
        $customer = Customer::create(['name' => 'عميل الكشف', 'customer_type' => 'company', 'status' => 'active']);
        $year = FiscalYear::orderBy('id')->first() ?? FiscalYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
        $params = [
            'customer-statement' => ['customer_id' => $customer->id, 'start_date' => '2026-01-01', 'end_date' => '2026-06-30'],
            'year-closing' => ['fiscal_year_id' => $year->id],
            'equipment-daily-maintenance' => ['from' => '2026-06-01', 'to' => '2026-06-30'],
            'summary-income' => ['start_date' => '2026-01-01', 'end_date' => '2026-06-30'],
            'summary-vat' => ['start_date' => '2026-04-01', 'end_date' => '2026-06-30'],
            'summary-inventory' => [],
        ];
        $this->assertSame(array_keys(PrintedReports::PERMISSIONS), array_keys($params));
        foreach ($params as $report => $query) {
            $this->assertArrayHasKey($report, ReportTemplates::TITLES);
            $pdf = $this->get(route('reports.export', ['report' => $report, 'format' => 'pdf', 'inline' => 1] + $query));
            $this->assertStringStartsWith('%PDF', $pdf->assertOk()->getContent(), $report);
            $this->get(route('reports.export', ['report' => $report, 'format' => 'xlsx'] + $query))->assertOk();
        }
        // The statement sent to the customer is the same designed report.
        $this->assertStringStartsWith('%PDF', app(DocumentPdf::class)->statement($customer)['content']);
        $table = app(PrintedReports::class)->customerStatementTable($customer, null, null);
        $this->assertSame('الرصيد الختامي (المستحق على العميل)', end($table['rows'])['type_ar']);
    }

    public function test_a_point_of_sale_receipt_prints_through_its_thermal_template(): void
    {
        $warehouse = Warehouse::create(['name_ar' => 'رئيسي', 'code' => 'W1', 'is_main' => true, 'is_active' => true]);
        $register = PosRegister::create(['name' => 'كاشير 1', 'warehouse_id' => $warehouse->id, 'is_active' => true]);
        $session = PosSession::create(['user_id' => auth()->id(), 'pos_register_id' => $register->id, 'opening_cash' => 0, 'status' => 'opened', 'opened_at' => now()]);
        $order = PosOrder::create(['pos_session_id' => $session->id, 'user_id' => auth()->id(), 'order_number' => 'POS-1', 'subtotal' => 40, 'discount' => 0, 'tax_amount' => 6, 'total' => 46,
            'paid_amount' => 50, 'change_amount' => 4, 'cash_amount' => 50, 'card_amount' => 0, 'payment_method' => 'cash', 'status' => 'completed', 'sold_at' => now()]);
        $product = Product::create(['name_ar' => 'قهوة', 'sku' => 'P-9', 'selling_price' => 20, 'purchase_price' => 10, 'is_active' => true]);
        $order->items()->create(['product_id' => $product->id, 'item_name' => 'قهوة', 'quantity' => 2, 'unit_price' => 20, 'discount' => 0, 'tax_rate' => 15, 'tax_amount' => 6, 'total' => 46]);

        $layout = FreeformLayout::sanitize(FreeformPresets::for('pos_receipt'), $this->company->id);
        $this->assertSame(['custom', 80.0], [$layout['page']['size'], (float) $layout['page']['width']]);
        $built = app(TemplateData::class)->build($order->fresh());
        $this->assertSame(['POS-1', 'عميل نقدي', '46.00', '4.00', 'نقدًا', 'كاشير 1'], [$built['fields']['doc.number'], $built['fields']['party.name'], $built['fields']['totals.total'],
            $built['fields']['totals.change'], $built['fields']['doc.payment_method'], $built['fields']['doc.register']]);
        $this->assertStringStartsWith('%PDF', $this->get(route('pos.order.receipt', $order->id))->assertOk()->getContent());
    }

    public function test_the_platform_subscription_invoice_prints_as_a_server_pdf(): void
    {
        $plan = SubscriptionPlan::create(['name_ar' => 'متقدمة', 'name_en' => 'Pro', 'slug' => 'pro-print', 'price_monthly' => 100, 'price_yearly' => 1000, 'is_active' => true]);
        $invoice = app(SubscriptionService::class)->request($this->company, $plan, 'monthly');

        $this->get(route('billing.invoices.show', $invoice))->assertOk()->assertSee('pdf=1', false)->assertDontSee('window.print', false);
        $this->assertStringStartsWith('%PDF', $this->get(route('billing.invoices.show', ['invoice' => $invoice->id, 'pdf' => 1]))->assertOk()->getContent());
    }

    /** The rule: nothing sends the page itself to the printer. The one exception is the slip of a sale kept offline, which the server does not have yet. */
    public function test_no_page_prints_itself(): void
    {
        $found = [];
        foreach ([resource_path('js'), resource_path('views')] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (! preg_match('/\.(vue|js|ts|php)$/', $file->getFilename())) {
                    continue;
                }
                foreach (file($file->getPathname()) as $n => $line) {
                    if (preg_match('/window\.print\s*\(|onclick="print/', $line) && ! str_contains($line, '// offline-receipt')) {
                        $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1)).':'.($n + 1);
                    }
                }
            }
        }
        $this->assertSame([], $found, 'الطباعة عبر قوالب الطباعة فقط (PrintButton / ExportButtons)، لا window.print()');
    }
}
