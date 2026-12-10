<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\ProgressBilling;
use App\Models\Project;
use App\Models\ProjectAdvance;
use App\Models\ProjectCost;
use App\Models\ProjectFinanceEvent;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingReports;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\PostingService;
use App\Services\Inventory\StockService;
use App\Services\Projects\ProjectReport;
use App\Services\Projects\ProjectService;
use App\Services\Projects\ProjectWip;
use App\Services\Purchases\PurchaseCycleService;
use App\Services\Purchases\PurchaseInvoiceChanges;
use App\Services\Purchases\SupplierStatement;
use App\Services\Sales\InvoiceChanges;
use App\Services\Sales\SalesCycleService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProjectsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Customer $customer;

    protected Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15 10:00:00');
        $this->company = Company::factory()->create();
        app(AccountingSetupService::class)->provision($this->company);
        app(TenantManager::class)->setTenant($this->company);
        $this->actingAs($this->userWithRole($this->company));
        $this->customer = Customer::create(['name' => 'وزارة', 'customer_type' => 'government', 'status' => 'active']);
        $this->warehouse = Warehouse::create(['name_ar' => 'رئيسي', 'code' => 'W1', 'is_main' => true, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    protected function service(): ProjectService
    {
        return app(ProjectService::class);
    }

    protected function balance(string $role): float
    {
        return round((float) Account::find(app(AccountMap::class)->id($role))->balance, 2);
    }

    protected function project(): Project
    {
        return $this->service()->create(
            ['customer_id' => $this->customer->id, 'name' => 'مبنى إداري', 'advance_percent' => 10, 'retention_percent' => 5],
            [
                ['code' => 'A', 'description' => 'أعمال خرسانية', 'is_group' => true],
                ['code' => 'A.1', 'parent_code' => 'A', 'description' => 'خرسانة', 'unit' => 'm3', 'quantity' => 100, 'unit_price' => 500, 'unit_cost' => 350],
                ['code' => 'A.2', 'parent_code' => 'A', 'description' => 'حديد', 'unit' => 'ton', 'quantity' => 20, 'unit_price' => 2500, 'unit_cost' => 2000],
            ],
        );
    }

    public function test_contract_value_from_boq_and_cost_center(): void
    {
        $project = $this->project();

        $this->assertSame(100000.0, (float) $project->contract_value);
        $this->assertSame($project->code, $project->costCenter->code);
        $this->assertNotNull($project->boqItems()->where('code', 'A.1')->value('parent_id'));
    }

    public function test_advance_billing_retention_and_release(): void
    {
        $project = $this->project();
        $advance = $this->service()->receiveAdvance($project, ['date' => '2026-06-15', 'amount' => 10000]);

        $this->assertSame(11500.0, (float) $advance->total);
        $this->assertSame(10000.0, $this->balance('customer_advances'));
        $this->assertSame(1500.0, $this->balance('vat_output'));

        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $billing = $this->service()->draftBilling($project, ['billing_date' => '2026-06-30'], [['boq_item_id' => $a1->id, 'current_quantity' => 40]]);

        $this->assertSame(20000.0, (float) $billing->current_value);
        $this->assertSame(2000.0, (float) $billing->advance_recovery);   // 10%
        $this->assertSame(1000.0, (float) $billing->retention);          // 5%
        $this->assertSame(18000.0, (float) $billing->taxable_amount);
        $this->assertSame(2700.0, (float) $billing->vat_amount);
        $this->assertSame(19700.0, (float) $billing->net_payable);

        $invoice = $this->service()->approveBilling($billing);
        $this->assertSame(20700.0, (float) $invoice->total);              // taxable + VAT on the tax invoice
        $this->assertSame(19700.0, (float) $invoice->remaining_amount);   // retention held back
        $this->assertSame(20000.0, $this->balance('contract_revenue'));
        $this->assertSame(8000.0, $this->balance('customer_advances'));
        $this->assertSame(1000.0, $this->balance('retention_receivable'));
        $this->assertSame(40.0, (float) $a1->fresh()->billed_quantity);
        $this->assertSame(19700.0, (float) $this->customer->fresh()->current_balance);

        // Cannot bill beyond the contract quantity.
        try {
            $this->service()->draftBilling($project, ['billing_date' => '2026-07-31'], [['boq_item_id' => $a1->id, 'current_quantity' => 61]]);
            $this->fail('Over-billing accepted');
        } catch (ValidationException) {
        }

        $this->service()->releaseRetention($project->fresh(), 1000, '2026-12-31');
        $this->assertSame(0.0, $this->balance('retention_receivable'));
        $this->assertSame(20700.0, (float) $this->customer->fresh()->current_balance);

        $this->assertEqualsWithDelta((float) JournalEntryLine::sum('debit'), (float) JournalEntryLine::sum('credit'), 0.001);
    }

    public function test_variation_becomes_billable_and_changes_contract(): void
    {
        $project = $this->project();
        $variation = $this->service()->addVariation($project, ['date' => '2026-06-20', 'description' => 'أعمال إضافية', 'amount' => 15000, 'cost_impact' => 9000]);
        $this->service()->approveVariation($variation);

        $this->assertSame(115000.0, (float) $project->fresh()->contract_value);
        $vo = $project->boqItems()->where('variation_id', $variation->id)->first();
        $billing = $this->service()->draftBilling($project, ['billing_date' => '2026-06-30'], [['boq_item_id' => $vo->id, 'current_quantity' => 1]]);
        $this->assertSame(15000.0, (float) $billing->current_value);
    }

    public function test_subcontract_certificate_and_costs_roll_into_profitability(): void
    {
        $project = $this->project();
        $supplier = Supplier::create(['name' => 'مقاول باطن', 'status' => 'active']);
        $sub = $this->service()->createSubcontract($project, ['supplier_id' => $supplier->id, 'scope' => 'أعمال الحديد', 'contract_value' => 40000, 'retention_percent' => 10]);
        $this->service()->paySubcontractAdvance($sub, ['date' => '2026-06-15', 'amount' => 4000]);

        $certificate = $this->service()->certify($sub, ['date' => '2026-06-30', 'cumulative_value' => 20000]);
        $this->assertSame(2000.0, (float) $certificate->advance_recovery); // 10% of the work
        $this->assertSame(2000.0, (float) $certificate->retention);
        $this->assertSame(3000.0, (float) $certificate->vat_amount);
        $this->assertSame(19000.0, (float) $certificate->net_payable);       // 20000 + 3000 - 2000 - 2000
        $this->assertSame(2000.0, $this->balance('retention_payable'));
        $this->assertSame(19000.0, (float) $supplier->fresh()->current_balance);

        // Materials and labour.
        $cement = Product::create(['name_ar' => 'أسمنت', 'sku' => 'C1', 'selling_price' => 20, 'track_inventory' => true, 'is_active' => true]);
        app(StockService::class)->receive(['product_id' => $cement->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 100, 'unit_cost' => 15, 'type' => 'opening']);
        $this->service()->moveMaterials($project, ['date' => '2026-06-16'], [['product_id' => $cement->id, 'quantity' => 60]]);
        $this->service()->moveMaterials($project, ['date' => '2026-06-20'], [['product_id' => $cement->id, 'quantity' => 10]], true);
        $this->assertSame(50.0, app(StockService::class)->onHand($cement->id));

        $this->service()->recordCost($project, ['date' => '2026-06-30', 'category' => 'labour', 'description' => 'عمالة يونيو', 'amount' => 5000, 'paid_from' => 'accrued']);

        $summary = app(ProjectReport::class)->summary($project->fresh());
        $this->assertSame(25750.0, $summary['actual_cost']); // 20000 sub + 750 materials + 5000 labour
        $this->assertSame(20000.0, $summary['costs_by_category']['subcontract']);
        $this->assertSame(750.0, $summary['costs_by_category']['material']);
        $this->assertSame(75000.0, $summary['estimated_cost']);
        $this->assertEqualsWithDelta((float) JournalEntryLine::sum('debit'), (float) JournalEntryLine::sum('credit'), 0.001);
    }

    public function test_a_draft_billing_is_edited_under_its_number_and_an_approved_one_is_not(): void
    {
        $project = $this->project();
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $this->post(route('projects.billings.store', $project), ['billing_date' => '2026-06-30', 'lines' => [['boq_item_id' => $a1->id, 'current_quantity' => 10]],
            'deductions' => [['kind' => 'penalty', 'description' => 'تأخير', 'amount' => 50]]])->assertSessionHasNoErrors();
        $billing = ProgressBilling::firstOrFail();
        $number = $billing->number;
        $before = (float) $billing->current_value;

        // The project page hands the draft its lines, to open them in the dialog.
        $this->get(route('projects.show', $project))->assertInertia(fn ($p) => $p->where('billings.0.items.0.boq_item_id', $a1->id)->has('billings.0.deduction_lines', 1));

        $this->put(route('projects.billings.update', [$project, $billing]), ['billing_date' => '2026-07-05', 'notes' => 'معدَّل',
            'lines' => [['boq_item_id' => $a1->id, 'current_quantity' => 25]]])->assertSessionHasNoErrors()->assertRedirect(route('projects.billings.show', [$project, $billing]));
        $billing->refresh();
        $this->assertSame(1, ProgressBilling::count());
        $this->assertSame($number, $billing->number);
        $this->assertSame('2026-07-05', $billing->billing_date->toDateString());
        $this->assertSame('معدَّل', $billing->notes);
        $this->assertSame(1, $billing->items()->count());
        $this->assertEqualsWithDelta(25.0, (float) $billing->items()->first()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta($before * 2.5, (float) $billing->current_value, 0.01);
        $this->assertSame(0, $billing->deductionLines()->count());
        $this->assertEqualsWithDelta(0.0, (float) $billing->deductions, 0.001);

        // Once approved it is no longer edited.
        $this->post(route('projects.billings.approve', [$project, $billing]))->assertSessionHasNoErrors();
        $this->put(route('projects.billings.update', [$project, $billing]), ['billing_date' => '2026-07-06', 'lines' => [['boq_item_id' => $a1->id, 'current_quantity' => 5]]])->assertSessionHasErrors('billing');
        $this->assertEqualsWithDelta(25.0, (float) $billing->items()->first()->current_quantity, 0.0001);
    }

    public function test_project_pages_render(): void
    {
        $project = $this->project();
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $this->post(route('projects.billings.store', $project), ['billing_date' => '2026-06-30', 'lines' => [['boq_item_id' => $a1->id, 'current_quantity' => 10]]])->assertSessionHasNoErrors();
        $billing = ProgressBilling::firstOrFail();
        $this->post(route('projects.billings.approve', [$project, $billing]))->assertSessionHasNoErrors();
        $this->post(route('projects.daily-reports.store', $project), ['date' => '2026-06-15', 'work_done' => 'صب أعمدة'])->assertSessionHasNoErrors();
        $this->post(route('projects.guarantees.store'), ['project_id' => $project->id, 'type' => 'performance', 'number' => 'LG-1', 'bank_name' => 'الراجحي',
            'beneficiary' => 'وزارة', 'amount' => 5000, 'issue_date' => '2026-06-01', 'expiry_date' => '2026-07-01'])->assertSessionHasNoErrors();

        foreach ([route('projects.index'), route('projects.create'), route('projects.show', $project), route('projects.billings.show', [$project, $billing]), route('projects.guarantees.index')] as $url) {
            $this->get($url)->assertOk();
        }
        $this->assertNotNull($billing->fresh()->invoice_id);
    }

    public function test_input_vat_on_a_project_cost_reaches_the_vat_return_and_matches_the_ledger(): void
    {
        $project = $this->project();
        $this->service()->recordCost($project, ['date' => '2026-06-20', 'category' => 'labour', 'description' => 'مقاول عمالة', 'amount' => 1000, 'vat_amount' => 150, 'paid_from' => 'accrued']);

        $return = app(AccountingReports::class)->vatReturn(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
        $box7 = collect($return['boxes'])->firstWhere('no', 7);
        $this->assertEquals(150.0, $box7['vat']);
        $this->assertEquals(1000.0, $box7['amount']);
    }

    public function test_returns_are_limited_to_what_was_issued_and_a_closed_project_takes_nothing(): void
    {
        $project = $this->project();
        $cement = Product::create(['name_ar' => 'أسمنت', 'sku' => 'C9', 'selling_price' => 20, 'track_inventory' => true, 'is_active' => true]);
        app(StockService::class)->receive(['product_id' => $cement->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 100, 'unit_cost' => 15, 'type' => 'opening']);
        $this->service()->moveMaterials($project, ['date' => '2026-06-16'], [['product_id' => $cement->id, 'quantity' => 10]]);

        $this->assertThrows(fn () => $this->service()->moveMaterials($project, ['date' => '2026-06-20'], [['product_id' => $cement->id, 'quantity' => 11]], true), ValidationException::class);
        $this->assertSame(90.0, app(StockService::class)->onHand($cement->id));      // nothing came back

        $project->update(['status' => 'closed']);
        $this->assertThrows(fn () => $this->service()->recordCost($project->fresh(), ['date' => '2026-06-21', 'category' => 'labour', 'description' => 'x', 'amount' => 100, 'paid_from' => 'accrued']), ValidationException::class);
    }

    public function test_subcontractor_retention_is_released_to_his_account_and_closing_checks_drafts(): void
    {
        $project = $this->project();
        $supplier = Supplier::create(['name' => 'مقاول باطن', 'status' => 'active']);
        $sub = $this->service()->createSubcontract($project, ['supplier_id' => $supplier->id, 'scope' => 'أعمال', 'contract_value' => 40000, 'retention_percent' => 10]);
        $this->service()->certify($sub, ['date' => '2026-06-30', 'cumulative_value' => 20000]);
        $this->assertSame(2000.0, $this->balance('retention_payable'));
        $owedBefore = (float) $supplier->fresh()->current_balance;

        $this->post(route('projects.subcontracts.release-retention', $sub->id), ['date' => '2026-07-10', 'amount' => 2500])->assertSessionHasErrors('amount');
        $this->post(route('projects.subcontracts.release-retention', $sub->id), ['date' => '2026-07-10', 'amount' => 1500])->assertSessionHasNoErrors();

        $this->assertSame(500.0, $this->balance('retention_payable'));
        $this->assertSame($owedBefore + 1500, (float) $supplier->fresh()->current_balance);
        $this->assertSame(1500.0, (float) $sub->fresh()->retention_released);

        // A project with a draft billing cannot be closed; unreleased retention is only warned about.
        ProgressBilling::unguarded(fn () => ProgressBilling::create(['project_id' => $project->id, 'number' => 'B-DRAFT', 'sequence' => 1, 'billing_date' => '2026-06-30', 'status' => 'draft']));
        $payload = ['name' => $project->name, 'status' => 'closed', 'advance_percent' => 0, 'retention_percent' => 0];
        $this->put(route('projects.update', $project->id), $payload)->assertSessionHasErrors('status');
        $this->assertNotSame('closed', $project->fresh()->status);
    }

    public function test_revenue_by_progress_posts_a_contract_asset_reversed_the_next_day(): void
    {
        $project = $this->project();
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $billing = $this->service()->draftBilling($project, ['billing_date' => '2026-06-20'], [['boq_item_id' => $a1->id, 'current_quantity' => 40]]);
        $this->service()->approveBilling($billing);                         // 20,000 billed and recognised

        $wip = app(ProjectWip::class);
        $wip->updateProgress($project, [['boq_item_id' => $a1->id, 'executed_quantity' => 80]]);   // 40,000 earned
        $this->assertThrows(fn () => $wip->updateProgress($project, [['boq_item_id' => $a1->id, 'executed_quantity' => 30]]), ValidationException::class);   // below what was certified
        $this->assertThrows(fn () => $wip->updateProgress($project, [['boq_item_id' => $a1->id, 'executed_quantity' => 101]]), ValidationException::class);  // beyond the contract

        $figures = $wip->figures($project);
        $this->assertSame([100000.0, 40000.0, 20000.0, 20000.0, 40.0], [$figures['contract_value'], $figures['earned'], $figures['billed'], $figures['wip'], $figures['percent']]);

        $entry = $wip->post($project, '2026-06-30');
        $this->assertSame(20000.0, (float) $entry->amount);
        $june = app(AccountingReports::class)->incomeStatement(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
        $this->assertSame(40000.0, (float) collect($june['revenue']['rows'])->firstWhere('id', app(AccountMap::class)->id('contract_revenue'))['amount']);
        $july = app(AccountingReports::class)->incomeStatement(Carbon::parse('2026-07-01'), Carbon::parse('2026-07-31'));
        $this->assertSame(-20000.0, (float) collect($july['revenue']['rows'])->firstWhere('id', app(AccountMap::class)->id('contract_revenue'))['amount']);   // the adjustment comes back
        $this->assertSame(0.0, $this->balance('contract_asset'));

        $this->assertThrows(fn () => $wip->post($project, '2026-06-30'), ValidationException::class);   // one adjustment per date
        $this->assertEqualsWithDelta((float) JournalEntryLine::sum('debit'), (float) JournalEntryLine::sum('credit'), 0.001);
    }

    public function test_entries_carry_the_project_and_its_branch_whatever_branch_is_active(): void
    {
        $other = Branch::create(['name_ar' => 'فرع المشروع', 'code' => 'B2', 'is_active' => true]);
        $project = $this->project();
        $project->update(['branch_id' => $other->id]);
        $supplier = Supplier::create(['name' => 'مقاول باطن', 'status' => 'active']);

        $this->service()->recordCost($project->fresh(), ['date' => '2026-06-15', 'category' => 'labour', 'description' => 'عمالة', 'amount' => 500, 'paid_from' => 'accrued']);
        $sub = $this->service()->createSubcontract($project, ['supplier_id' => $supplier->id, 'scope' => 'أعمال', 'contract_value' => 40000, 'retention_percent' => 10]);
        $this->service()->paySubcontractAdvance($sub, ['date' => '2026-06-15', 'amount' => 4000, 'payment_method' => 'cash']);
        $this->service()->certify($sub, ['date' => '2026-06-15', 'cumulative_value' => 10000]);
        $this->service()->releaseSubcontractRetention($sub->fresh(), 500, '2026-06-15');

        $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->get();
        $this->assertCount(4, $entries);
        $this->assertSame([$other->id], $entries->pluck('branch_id')->unique()->values()->all());   // never the active branch

        // Every line on the project's cost centre is tagged with the project too.
        $lines = JournalEntryLine::where('cost_center_id', $project->cost_center_id)->get();
        $this->assertTrue($lines->isNotEmpty());
        $this->assertSame([$project->id], $lines->pluck('project_id')->unique()->values()->all());
    }

    public function test_an_advance_invoice_is_tied_to_the_project_and_cannot_be_changed_or_credited(): void
    {
        $project = $this->project();
        $invoice = $this->service()->receiveAdvance($project, ['date' => '2026-06-15', 'amount' => 10000]);

        $this->assertSame($project->id, (int) $invoice->fresh()->project_id);
        $this->assertDatabaseHas('project_advances', ['project_id' => $project->id, 'invoice_id' => $invoice->id, 'amount' => 10000]);
        // Whatever the branch's e-invoicing setting, the advance is one of the links that freeze an invoice.
        $this->assertNotNull(app(InvoiceChanges::class)->blocker($invoice->fresh()));
        $this->assertArrayHasKey('project_advances', (new \ReflectionClassConstant(InvoiceChanges::class, 'LINKS'))->getValue());
        $this->assertThrows(fn () => app(SalesCycleService::class)->guardCredit($invoice->fresh(), 100, 'credit'), ValidationException::class);
    }

    public function test_an_omission_variation_caps_billing_and_progress_at_the_contract_value(): void
    {
        $project = $this->project();   // 100,000: A.1 50,000 + A.2 50,000
        $omission = $this->service()->addVariation($project, ['date' => '2026-06-16', 'description' => 'حذف جزء من الحديد', 'amount' => -20000]);
        $this->service()->approveVariation($omission);
        $this->assertSame(80000.0, (float) $project->fresh()->contract_value);

        [$a1, $a2] = [$project->boqItems()->where('code', 'A.1')->first(), $project->boqItems()->where('code', 'A.2')->first()];
        $all = [['boq_item_id' => $a1->id, 'current_quantity' => 100], ['boq_item_id' => $a2->id, 'current_quantity' => 20]];
        $this->assertThrows(fn () => $this->service()->draftBilling($project, ['billing_date' => '2026-06-30'], $all), ValidationException::class);   // 100,000 > 80,000
        $this->assertSame(0, ProgressBilling::count());   // the refused draft left nothing behind

        $billing = $this->service()->draftBilling($project, ['billing_date' => '2026-06-30'], [['boq_item_id' => $a1->id, 'current_quantity' => 100], ['boq_item_id' => $a2->id, 'current_quantity' => 12]]);
        $this->assertSame(80000.0, (float) $billing->current_value);

        $wip = app(ProjectWip::class);
        $this->assertThrows(fn () => $wip->updateProgress($project, [['boq_item_id' => $a1->id, 'executed_quantity' => 100], ['boq_item_id' => $a2->id, 'executed_quantity' => 20]]), ValidationException::class);
        $this->assertSame(0.0, (float) $a1->fresh()->executed_quantity);
    }

    public function test_wip_of_a_past_period_end_uses_the_progress_and_billings_of_that_date(): void
    {
        $project = $this->project();
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $wip = app(ProjectWip::class);

        Carbon::setTestNow('2026-06-10 10:00:00');
        $wip->updateProgress($project, [['boq_item_id' => $a1->id, 'executed_quantity' => 30]]);    // 15,000 earned in June
        Carbon::setTestNow('2026-07-20 10:00:00');
        $wip->updateProgress($project, [['boq_item_id' => $a1->id, 'executed_quantity' => 80]]);    // 40,000 by late July
        $this->service()->approveBilling($this->service()->draftBilling($project, ['billing_date' => '2026-07-15'], [['boq_item_id' => $a1->id, 'current_quantity' => 20]]));

        $june = $wip->figures($project, Carbon::parse('2026-06-30'));
        $this->assertSame([15000.0, 0.0, 15000.0], [$june['earned'], $june['billed'], $june['wip']]);
        $now = $wip->figures($project);
        $this->assertSame([40000.0, 10000.0, 30000.0], [$now['earned'], $now['billed'], $now['wip']]);

        $entry = $wip->post($project, '2026-06-30');   // posted late, still June's figures
        $this->assertSame(15000.0, (float) $entry->amount);
    }

    public function test_a_cost_cannot_be_charged_to_another_projects_boq_line(): void
    {
        $project = $this->project();
        $foreign = $this->project()->boqItems()->where('code', 'A.1')->first();
        $own = $project->boqItems()->where('code', 'A.1')->first();
        $payload = ['date' => '2026-06-15', 'category' => 'labour', 'description' => 'عمالة', 'amount' => 100, 'paid_from' => 'accrued'];

        $this->post(route('projects.costs.store', $project), $payload + ['boq_item_id' => $foreign->id])->assertSessionHasErrors('boq_item_id');
        $this->post(route('projects.costs.store', $project), $payload + ['boq_item_id' => $own->id])->assertSessionHasNoErrors();
        $this->assertSame(1, ProjectCost::where('project_id', $project->id)->count());
    }

    public function test_the_project_summary_counts_costs_booked_outside_the_module(): void
    {
        $project = $this->project();
        $this->service()->recordCost($project, ['date' => '2026-06-15', 'category' => 'labour', 'description' => 'عمالة', 'amount' => 1000, 'paid_from' => 'accrued']);

        // An expense of another screen tagged with the project only (no cost centre), and one on its cost centre only.
        $map = app(AccountMap::class);
        $post = fn (array $dimension) => app(PostingService::class)->post(['date' => '2026-06-15', 'description' => 'مصروف موسوم بالمشروع', 'lines' => [
            ['role' => 'general_expense', 'debit' => 300] + $dimension,
            ['role' => 'accrued_expenses', 'credit' => 300],
        ]]);
        $post(['project_id' => $project->id]);
        $post(['cost_center_id' => $project->cost_center_id]);

        $this->assertSame(1600.0, (float) app(ProjectReport::class)->summary($project->fresh())['actual_cost']);
    }

    public function test_cancelling_a_billing_reverses_it_with_a_credit_note_and_frees_the_quantities(): void
    {
        $project = $this->project();
        $this->service()->receiveAdvance($project, ['date' => '2026-06-15', 'amount' => 10000]);
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $first = $this->service()->draftBilling($project, ['billing_date' => '2026-06-15'], [['boq_item_id' => $a1->id, 'current_quantity' => 40]]);
        $this->service()->approveBilling($first);
        $second = $this->service()->draftBilling($project, ['billing_date' => '2026-06-15'], [['boq_item_id' => $a1->id, 'current_quantity' => 10]]);
        $invoice = $this->service()->approveBilling($second);

        // Only the last one, and with a reason.
        $this->post(route('projects.billings.cancel', [$project, $first]), ['reason' => 'خطأ في الكميات'])->assertSessionHasErrors('billing');
        $this->post(route('projects.billings.cancel', [$project, $second]), [])->assertSessionHasErrors('reason');
        $this->post(route('projects.billings.cancel', [$project, $second]), ['reason' => 'خطأ في الكميات'])->assertSessionHasNoErrors();

        $second->refresh();
        $this->assertSame('cancelled', $second->status);
        $note = CreditNote::findOrFail($second->credit_note_id);
        $this->assertSame((float) $invoice->total, (float) $note->total);
        $this->assertSame(0.0, (float) $invoice->fresh()->remaining_amount);
        // Back to where the first billing left things.
        $this->assertSame(40.0, (float) $a1->fresh()->billed_quantity);
        $this->assertSame(20000.0, $this->balance('contract_revenue'));
        $this->assertSame(8000.0, $this->balance('customer_advances'));
        $this->assertSame(1000.0, $this->balance('retention_receivable'));
        $this->assertSame(19700.0, (float) $this->customer->fresh()->current_balance);
        $this->assertSame([2000.0, 1000.0], [(float) $project->fresh()->advance_recovered, (float) $project->fresh()->retention_held]);
        $this->assertSame(20000.0, (float) app(ProjectReport::class)->summary($project->fresh())['billed_to_date']);

        // The quantities are billable again, under the next number.
        $third = $this->service()->draftBilling($project, ['billing_date' => '2026-06-15'], [['boq_item_id' => $a1->id, 'current_quantity' => 60]]);
        $this->assertSame(3, (int) $third->sequence);
        $this->assertEqualsWithDelta((float) JournalEntryLine::sum('debit'), (float) JournalEntryLine::sum('credit'), 0.001);
    }

    public function test_a_collected_billing_is_not_cancelled_and_an_advance_is_cancelled_only_while_unrecovered(): void
    {
        $project = $this->project();
        $this->service()->receiveAdvance($project, ['date' => '2026-06-15', 'amount' => 10000]);
        $advance = ProjectAdvance::firstOrFail();
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $billing = $this->service()->draftBilling($project, ['billing_date' => '2026-06-15'], [['boq_item_id' => $a1->id, 'current_quantity' => 40]]);
        $invoice = $this->service()->approveBilling($billing);

        // 2,000 of the advance was recovered by the billing: 10,000 cannot go back.
        $this->post(route('projects.advances.cancel', $advance), ['reason' => 'ألغي العقد'])->assertSessionHasErrors('advance');

        $invoice->update(['paid_amount' => 500]);
        $this->post(route('projects.billings.cancel', [$project, $billing]), ['reason' => 'خطأ'])->assertSessionHasErrors('billing');
        $invoice->update(['paid_amount' => 0]);
        $this->post(route('projects.billings.cancel', [$project, $billing]), ['reason' => 'خطأ'])->assertSessionHasNoErrors();

        $cash = fn () => round((float) JournalEntryLine::whereIn('account_id', Account::where('type', 'asset')->where('code', 'like', '11%')->pluck('id'))->whereHas('journalEntry', fn ($q) => $q->where('source_type', (new Invoice)->getMorphClass()))->selectRaw('COALESCE(SUM(debit - credit), 0) as v')->value('v'), 2);
        $this->post(route('projects.advances.cancel', $advance), ['reason' => 'ألغي العقد'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $advance->fresh()->status);
        $this->assertSame(0.0, (float) $project->fresh()->advance_received);
        $this->assertSame(0.0, $this->balance('customer_advances'));
        $this->assertSame(0.0, $this->balance('vat_output'));
        $this->assertSame(0.0, $cash());   // the money went back out
        $this->post(route('projects.advances.cancel', $advance), ['reason' => 'مرة ثانية'])->assertSessionHasErrors('advance');
    }

    public function test_cancelling_a_subcontract_certificate_a_cost_and_a_release_puts_everything_back(): void
    {
        $project = $this->project();
        $supplier = Supplier::create(['name' => 'مقاول باطن', 'status' => 'active']);
        $sub = $this->service()->createSubcontract($project, ['supplier_id' => $supplier->id, 'scope' => 'أعمال', 'contract_value' => 40000, 'retention_percent' => 10]);
        $this->service()->paySubcontractAdvance($sub, ['date' => '2026-06-15', 'amount' => 4000, 'payment_method' => 'cash']);
        $c1 = $this->service()->certify($sub, ['date' => '2026-06-15', 'cumulative_value' => 10000]);
        $c2 = $this->service()->certify($sub->fresh(), ['date' => '2026-06-15', 'cumulative_value' => 20000]);
        $this->service()->releaseSubcontractRetention($sub->fresh(), 2000, '2026-06-15');
        $cost = $this->service()->recordCost($project, ['date' => '2026-06-15', 'category' => 'labour', 'description' => 'عمالة', 'amount' => 1000, 'vat_amount' => 150, 'paid_from' => 'payables', 'supplier_id' => $supplier->id]);
        $owed = (float) $supplier->fresh()->current_balance;

        // Not the first while a later one stands; not the last while its retention is released.
        $this->post(route('projects.certificates.cancel', $c1), ['reason' => 'خطأ'])->assertSessionHasErrors('certificate');
        $this->post(route('projects.certificates.cancel', $c2), ['reason' => 'خطأ'])->assertSessionHasErrors('certificate');
        // The advance is partly recovered by the certificates.
        $advanceEvent = ProjectFinanceEvent::where('kind', 'sub_advance')->firstOrFail();
        $this->post(route('projects.finance-events.cancel', $advanceEvent), ['reason' => 'خطأ'])->assertSessionHasErrors('event');

        $release = ProjectFinanceEvent::where('kind', 'sub_retention_release')->firstOrFail();
        $this->post(route('projects.finance-events.cancel', $release), ['reason' => 'أُفرج خطأً'])->assertSessionHasNoErrors();
        $this->assertSame(0.0, (float) $sub->fresh()->retention_released);
        $this->assertSame(2000.0, $this->balance('retention_payable'));

        $this->post(route('projects.certificates.cancel', $c2), ['reason' => 'خطأ في القيمة'])->assertSessionHasNoErrors();
        $sub->refresh();
        $this->assertSame([10000.0, 1000.0, 1000.0], [(float) $sub->certified_to_date, (float) $sub->advance_recovered, (float) $sub->retention_held]);
        $this->assertSame(10000.0, $this->balance('subcontractor_costs'));
        $this->assertSame(1, ProjectCost::where('source', 'subcontract')->count());

        $this->post(route('projects.costs.cancel', $cost), ['reason' => 'مكرر'])->assertSessionHasNoErrors();
        $this->assertSame(0.0, $this->balance('project_costs'));
        $this->post(route('projects.costs.cancel', $cost), ['reason' => 'مكرر'])->assertSessionHasErrors('cost');

        // The supplier is owed what the first certificate left him, no more.
        $this->assertSame(round((float) $c1->net_payable, 2), round((float) $supplier->fresh()->current_balance, 2));
        $this->assertLessThan($owed, (float) $supplier->fresh()->current_balance);

        // Input VAT of the cancelled cost and certificate left the return; the first certificate stays.
        $return = app(AccountingReports::class)->vatReturn(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
        $this->assertEquals(1500.0, collect($return['boxes'])->firstWhere('no', 7)['vat']);
        $this->assertSame(11000.0, (float) app(ProjectReport::class)->summary($project->fresh())['actual_cost'] + 1000.0);
        $this->assertEqualsWithDelta((float) JournalEntryLine::sum('debit'), (float) JournalEntryLine::sum('credit'), 0.001);
    }

    public function test_a_certificate_carries_a_supplier_bill_that_is_paid_aged_and_released_onto(): void
    {
        $project = $this->project();
        $supplier = Supplier::create(['name' => 'مقاول باطن', 'status' => 'active']);
        $sub = $this->service()->createSubcontract($project, ['supplier_id' => $supplier->id, 'scope' => 'أعمال', 'contract_value' => 40000, 'retention_percent' => 10]);
        $this->service()->paySubcontractAdvance($sub, ['date' => '2026-06-15', 'amount' => 4000, 'payment_method' => 'cash']);
        $certificate = $this->service()->certify($sub, ['date' => '2026-06-15', 'cumulative_value' => 10000, 'supplier_invoice_number' => 'S-77']);

        // 10,000 + 1,500 VAT, of which 1,000 advance recovered and 1,000 retention are not payable now.
        $bill = PurchaseInvoice::findOrFail($certificate->fresh()->purchase_invoice_id);
        $this->assertSame(['project', 11500.0, 9500.0, 'unpaid', 'S-77'], [$bill->source, (float) $bill->total, (float) $bill->remaining_amount, $bill->payment_status, $bill->supplier_invoice_number]);
        $this->assertSame($project->id, (int) $bill->project_id);
        $this->assertSame(9500.0, (float) $supplier->fresh()->current_balance);
        $this->assertCount(1, JournalEntry::where('source_type', $certificate->getMorphClass())->get());   // no second entry for the bill
        $this->assertSame(0, JournalEntry::where('source_type', $bill->getMorphClass())->count());

        // It is what the payment screen offers, and it is not edited, deleted or returned on its own.
        $this->getJson(route('purchases.payments.open-invoices', ['supplier_id' => $supplier->id]))->assertOk()->assertJsonPath('data.0.id', $bill->id);
        $this->assertArrayHasKey('subcontract_certificates', (new \ReflectionClassConstant(PurchaseInvoiceChanges::class, 'LINKS'))->getValue());
        $this->assertNotNull(app(PurchaseInvoiceChanges::class)->blocker($bill));
        $this->assertThrows(fn () => app(PurchaseCycleService::class)->returnInvoice($bill, ['return_date' => '2026-06-15'], []), ValidationException::class);

        // Input VAT once (from the bill), and the statement ends on what he is owed.
        $return = app(AccountingReports::class)->vatReturn(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
        $this->assertEquals(1500.0, collect($return['boxes'])->firstWhere('no', 7)['vat']);
        $statement = app(SupplierStatement::class)->build($supplier->fresh());
        $this->assertSame(9500.0, (float) $statement['closing']);

        // Released retention becomes payable on the same bill.
        $this->service()->releaseSubcontractRetention($sub->fresh(), 600, '2026-06-15');
        $this->assertSame(10100.0, (float) $bill->fresh()->remaining_amount);
        $this->assertSame(600.0, (float) $certificate->fresh()->retention_released);
        $this->assertSame(10100.0, (float) app(SupplierStatement::class)->build($supplier->fresh())['closing']);
        $this->assertSame(10100.0, (float) $supplier->fresh()->current_balance);

        // Paid: neither the release nor the certificate is cancelled from under the payment.
        $bill->fresh()->update(['paid_amount' => 10100, 'remaining_amount' => 0, 'payment_status' => 'paid']);
        $release = ProjectFinanceEvent::where('kind', 'sub_retention_release')->firstOrFail();
        $this->post(route('projects.finance-events.cancel', $release), ['reason' => 'خطأ'])->assertSessionHasErrors('event');
        $bill->fresh()->update(['paid_amount' => 0, 'remaining_amount' => 10100, 'payment_status' => 'unpaid']);
        $this->post(route('projects.finance-events.cancel', $release), ['reason' => 'خطأ'])->assertSessionHasNoErrors();
        $this->assertSame(9500.0, (float) $bill->fresh()->remaining_amount);

        $bill->fresh()->update(['paid_amount' => 100]);
        $this->post(route('projects.certificates.cancel', $certificate), ['reason' => 'خطأ'])->assertSessionHasErrors('certificate');
        $bill->fresh()->update(['paid_amount' => 0]);
        $this->post(route('projects.certificates.cancel', $certificate), ['reason' => 'خطأ'])->assertSessionHasNoErrors();
        $this->assertNull(PurchaseInvoice::find($bill->id));
        $this->assertSame(0.0, (float) $supplier->fresh()->current_balance);
        $return = app(AccountingReports::class)->vatReturn(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
        $this->assertEquals(0.0, (float) (collect($return['boxes'])->firstWhere('no', 7)['vat'] ?? 0));
    }

    public function test_released_client_retention_is_collectable_on_the_billing_invoices_and_a_credit_cost_has_a_bill(): void
    {
        $project = $this->project();
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $invoices = [];
        foreach ([40, 20] as $quantity) {
            $invoices[] = $this->service()->approveBilling($this->service()->draftBilling($project, ['billing_date' => '2026-06-15'], [['boq_item_id' => $a1->id, 'current_quantity' => $quantity]]));
        }
        // Retention 1,000 + 500. Releasing 1,200 fills the first invoice, then 200 of the second.
        [$first, $second] = [(float) $invoices[0]->remaining_amount, (float) $invoices[1]->remaining_amount];
        $this->service()->releaseRetention($project->fresh(), 1200, '2026-06-15');
        $this->assertSame([$first + 1000, $second + 200], [(float) $invoices[0]->fresh()->remaining_amount, (float) $invoices[1]->fresh()->remaining_amount]);
        $this->assertSame((float) $invoices[0]->fresh()->total, (float) $invoices[0]->fresh()->remaining_amount);
        // The customer owes exactly what is open on his invoices.
        $this->assertSame(round((float) $this->customer->fresh()->current_balance, 2), round((float) Invoice::sum('remaining_amount'), 2));

        $release = ProjectFinanceEvent::where('kind', 'retention_release')->firstOrFail();
        $this->post(route('projects.finance-events.cancel', $release), ['reason' => 'خطأ'])->assertSessionHasNoErrors();
        $this->assertSame([$first, $second], [(float) $invoices[0]->fresh()->remaining_amount, (float) $invoices[1]->fresh()->remaining_amount]);

        $supplier = Supplier::create(['name' => 'مورد', 'status' => 'active']);
        $cost = $this->service()->recordCost($project, ['date' => '2026-06-15', 'category' => 'other', 'description' => 'تأجير سقالات', 'amount' => 1000, 'vat_amount' => 150, 'paid_from' => 'payables', 'supplier_id' => $supplier->id]);
        $bill = PurchaseInvoice::findOrFail($cost->fresh()->purchase_invoice_id);
        $this->assertSame([1150.0, 1150.0], [(float) $bill->total, (float) $bill->remaining_amount]);
        $this->assertEquals(150.0, collect(app(AccountingReports::class)->vatReturn(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'))['boxes'])->firstWhere('no', 7)['vat']);
        $this->assertSame(1150.0, (float) app(SupplierStatement::class)->build($supplier->fresh())['closing']);
    }
}
