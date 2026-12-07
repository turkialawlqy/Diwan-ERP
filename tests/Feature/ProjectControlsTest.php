<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\Attachment;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\LetterOfGuarantee;
use App\Models\PaymentAllocation;
use App\Models\PrintTemplate;
use App\Models\Product;
use App\Models\ProgressBilling;
use App\Models\Project;
use App\Models\ProjectBoqItem;
use App\Models\ProjectBudget;
use App\Models\ProjectClaim;
use App\Models\ProjectCost;
use App\Models\ProjectDailyReport;
use App\Models\ProjectFinanceEvent;
use App\Models\ProjectMaterialRequest;
use App\Models\ProjectMilestone;
use App\Models\ProjectProgressLog;
use App\Models\ProjectTimesheet;
use App\Models\ProjectVariation;
use App\Models\ProjectWipEntry;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Subcontract;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\Documents\FreeformLayout;
use App\Services\Documents\FreeformPresets;
use App\Services\Documents\FreeformRenderer;
use App\Services\Documents\TemplateData;
use App\Services\HR\PayrollService;
use App\Services\Inventory\StockService;
use App\Services\Projects\ProjectBudgets;
use App\Services\Projects\ProjectCancellation;
use App\Services\Projects\ProjectCashFlow;
use App\Services\Projects\ProjectMaterialRequests;
use App\Services\Projects\ProjectReport;
use App\Services\Projects\ProjectReports;
use App\Services\Projects\ProjectSchedule;
use App\Services\Projects\ProjectService;
use App\Services\Projects\ProjectWip;
use App\Services\Purchases\PurchaseCycleService;
use App\Services\RecycleBin;
use App\Services\Reports\ReportCatalog;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Contracting controls: numbering under the parent document, who may approve, what a closed project or an ended
 * subcontract refuses, what each «view» permission shows, and which branch sees a subcontract or a guarantee.
 */
class ProjectControlsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Customer $customer;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15 10:00:00');
        $this->company = Company::factory()->create();
        app(AccountingSetupService::class)->provision($this->company);
        app(TenantManager::class)->setTenant($this->company);
        $this->owner = $this->userWithRole($this->company);
        $this->actingAs($this->owner);
        $this->customer = Customer::create(['name' => 'وزارة', 'customer_type' => 'government', 'status' => 'active']);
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

    protected function project(array $data = []): Project
    {
        return $this->service()->create(
            $data + ['customer_id' => $this->customer->id, 'name' => 'مبنى إداري', 'advance_percent' => 10, 'retention_percent' => 5],
            [
                ['code' => 'A.1', 'description' => 'خرسانة', 'unit' => 'm3', 'quantity' => 100, 'unit_price' => 500, 'unit_cost' => 350],
                ['code' => 'A.2', 'description' => 'حديد', 'unit' => 'ton', 'quantity' => 20, 'unit_price' => 2500, 'unit_cost' => 2000],
            ],
        );
    }

    protected function subcontract(Project $project, float $value = 30000): Subcontract
    {
        $supplier = Supplier::create(['name' => 'مقاول باطن', 'status' => 'active']);

        return $this->service()->createSubcontract($project, ['supplier_id' => $supplier->id, 'scope' => 'أعمال كهرباء', 'contract_value' => $value, 'retention_percent' => 10]);
    }

    protected function variation(Project $project, float $amount = 5000)
    {
        return $this->service()->addVariation($project, ['date' => '2026-06-15', 'description' => 'أعمال إضافية', 'amount' => $amount]);
    }

    public function test_numbers_follow_the_parent_document_through_the_numbering_service(): void
    {
        $project = $this->project();
        $other = $this->project(['name' => 'مشروع آخر']);

        $this->assertSame("{$project->code}-VO-01", $this->variation($project)->number);
        $this->assertSame("{$project->code}-VO-02", $this->variation($project)->number);
        $this->assertSame("{$other->code}-VO-01", $this->variation($other)->number);

        $item = $project->boqItems()->where('code', 'A.1')->first();
        $billing = $this->service()->draftBilling($project, ['billing_date' => '2026-06-30'], [['boq_item_id' => $item->id, 'current_quantity' => 10]]);
        $this->assertSame("{$project->code}-IPC-01", $billing->number);

        $subcontract = $this->subcontract($project);
        $this->assertStringStartsWith('SBC-', $subcontract->number);
        $this->assertSame("{$subcontract->number}-C01", $this->service()->certify($subcontract, ['date' => '2026-06-20', 'cumulative_value' => 5000])->number);
        $this->assertSame("{$subcontract->number}-C02", $this->service()->certify($subcontract, ['date' => '2026-06-25', 'cumulative_value' => 9000])->number);
    }

    public function test_whoever_raised_a_variation_or_a_billing_does_not_approve_it(): void
    {
        $project = $this->project();
        $accountant = $this->userWithRole($this->company, 'accountant');
        $this->actingAs($accountant);

        $variation = $this->variation($project);
        $item = $project->boqItems()->where('code', 'A.1')->first();
        $billing = $this->service()->draftBilling($project, ['billing_date' => '2026-06-30'], [['boq_item_id' => $item->id, 'current_quantity' => 10]]);

        try {
            $this->service()->approveVariation($variation);
            $this->fail('The author approved his own variation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }
        try {
            $this->service()->approveBilling($billing);
            $this->fail('The author approved his own billing.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }

        // Another user (here the owner) approves both.
        $this->actingAs($this->owner);
        $this->service()->approveVariation($variation);
        $this->service()->approveBilling($billing);
        $this->assertSame('approved', $variation->fresh()->status);
        $this->assertSame('approved', $billing->fresh()->status);
    }

    public function test_an_approval_limit_holds_variations_and_subcontractor_certificates(): void
    {
        ApprovalRule::create(['document_type' => 'project_variation', 'min_amount' => 1000, 'is_active' => true]);
        ApprovalRule::create(['document_type' => 'subcontract_certificate', 'min_amount' => 1000, 'is_active' => true]);
        $project = $this->project();
        $variation = $this->variation($project, -6000);
        $subcontract = $this->subcontract($project);

        try {
            $this->service()->approveVariation($variation);
            $this->fail('A variation above the limit was approved without a request.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }
        try {
            $this->service()->certify($subcontract, ['date' => '2026-06-20', 'cumulative_value' => 5000]);
            $this->fail('A certificate above the limit was posted without a request.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }
        $this->assertSame('draft', $variation->fresh()->status);
        $this->assertSame(0.0, (float) $subcontract->fresh()->certified_to_date);
        $this->assertSame(2, ApprovalRequest::where('status', 'pending')->count());

        ApprovalRequest::query()->update(['status' => 'approved']);
        $this->service()->approveVariation($variation);
        $this->service()->certify($subcontract, ['date' => '2026-06-20', 'cumulative_value' => 5000]);
        $this->assertSame('approved', $variation->fresh()->status);
        $this->assertSame(5000.0, (float) $subcontract->fresh()->certified_to_date);
        $this->assertSame(2, ApprovalRequest::where('status', 'used')->count());
    }

    public function test_the_billing_that_completes_the_contract_recovers_the_whole_advance(): void
    {
        $project = $this->project();
        $this->service()->receiveAdvance($project, ['date' => '2026-06-15', 'amount' => 30000]);
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $a2 = $project->boqItems()->where('code', 'A.2')->first();

        $first = $this->service()->draftBilling($project, ['billing_date' => '2026-06-20'], [['boq_item_id' => $a1->id, 'current_quantity' => 100]]);
        $this->assertSame(5000.0, (float) $first->advance_recovery); // 10% of 50,000
        $this->service()->approveBilling($first);

        $last = $this->service()->draftBilling($project->fresh(), ['billing_date' => '2026-06-30'], [['boq_item_id' => $a2->id, 'current_quantity' => 20]]);
        $this->assertSame(25000.0, (float) $last->advance_recovery); // what is left, not 10%
        $this->service()->approveBilling($last);
        $this->assertSame(30000.0, (float) $project->fresh()->advance_recovered);
    }

    public function test_a_closed_project_takes_no_new_documents_and_keeps_its_rules_on_status(): void
    {
        $project = $this->project();
        $subcontract = $this->subcontract($project);
        $draft = $this->variation($project);
        $payload = ['name' => $project->name, 'advance_percent' => 10, 'retention_percent' => 5];

        // A variation still waiting blocks the closing; dates are checked.
        $this->put(route('projects.update', $project->id), $payload + ['status' => 'closed'])->assertSessionHasErrors('status');
        $this->put(route('projects.update', $project->id), $payload + ['status' => 'active', 'start_date' => '2026-06-10', 'end_date' => '2026-06-01'])->assertSessionHasErrors('end_date');

        $this->post(route('projects.variations.reject', [$project->id, $draft->id]))->assertSessionHasNoErrors();
        $this->service()->recordCost($project, ['date' => '2026-06-15', 'category' => 'labour', 'description' => 'أجور', 'amount' => 100, 'paid_from' => 'accrued']);
        $this->put(route('projects.update', $project->id), $payload + ['status' => 'planning'])->assertSessionHasErrors('status');
        $this->put(route('projects.update', $project->id), $payload + ['status' => 'closed'])->assertSessionHasNoErrors()->assertRedirect(route('projects.show', $project->id));

        $project = $project->fresh();
        $item = $project->boqItems()->where('code', 'A.1')->first();
        $refused = [
            fn () => $this->variation($project),
            fn () => $this->service()->receiveAdvance($project, ['date' => '2026-06-15', 'amount' => 1000]),
            fn () => $this->service()->draftBilling($project, ['billing_date' => '2026-06-30'], [['boq_item_id' => $item->id, 'current_quantity' => 1]]),
            fn () => $this->subcontract($project),
            fn () => $this->service()->certify($subcontract->fresh(), ['date' => '2026-06-20', 'cumulative_value' => 1000]),
        ];
        foreach ($refused as $i => $action) {
            try {
                $action();
                $this->fail("Action {$i} went through on a closed project.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('project', $e->errors());
            }
        }

        $this->get(route('projects.edit', $project->id))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Projects/Edit')->where('project.id', $project->id));
    }

    public function test_a_subcontract_changes_value_by_addendum_and_stops_when_ended(): void
    {
        $project = $this->project();
        $subcontract = $this->subcontract($project, 10000);

        $this->post(route('projects.subcontracts.certify', $subcontract->id), ['date' => '2026-06-20', 'cumulative_value' => 12000])->assertSessionHasErrors('cumulative_value');

        $this->post(route('projects.subcontracts.addenda.store', $subcontract->id), ['date' => '2026-06-18', 'description' => 'أعمال إضافية', 'amount' => 5000, 'new_end_date' => '2026-12-31'])->assertSessionHasNoErrors();
        $subcontract = $subcontract->fresh();
        $this->assertSame(15000.0, (float) $subcontract->contract_value);
        $this->assertSame(10000.0, (float) $subcontract->original_value);
        $this->assertSame('2026-12-31', $subcontract->end_date->toDateString());
        $this->assertSame(1, $subcontract->addenda()->count());

        $this->post(route('projects.subcontracts.certify', $subcontract->id), ['date' => '2026-06-20', 'cumulative_value' => 12000])->assertSessionHasNoErrors();
        $this->post(route('projects.certificates.approve', $subcontract->certificates()->where('status', 'draft')->value('id')))->assertSessionHasNoErrors();
        // An addendum cannot take the contract below what was certified, and the retention rate is fixed once certified.
        $this->post(route('projects.subcontracts.addenda.store', $subcontract->id), ['date' => '2026-06-21', 'description' => 'تخفيض', 'amount' => -4000])->assertSessionHasErrors('amount');
        $this->put(route('projects.subcontracts.update', $subcontract->id), ['scope' => 'كهرباء وتيار خفيف', 'retention_percent' => 5])->assertSessionHasErrors('retention_percent');
        $this->put(route('projects.subcontracts.update', $subcontract->id), ['scope' => 'كهرباء وتيار خفيف', 'retention_percent' => 10])->assertSessionHasNoErrors();
        $this->assertSame('كهرباء وتيار خفيف', $subcontract->fresh()->scope);

        $this->post(route('projects.subcontracts.terminate', $subcontract->id), ['date' => '2026-06-25', 'reason' => 'إخلال بالجدول', 'status' => 'terminated'])->assertSessionHasNoErrors();
        $this->assertSame('terminated', $subcontract->fresh()->status);
        $this->post(route('projects.subcontracts.certify', $subcontract->id), ['date' => '2026-06-26', 'cumulative_value' => 13000])->assertSessionHasErrors('subcontract');
        $this->post(route('projects.subcontracts.advance', $subcontract->id), ['date' => '2026-06-26', 'amount' => 500, 'payment_method' => 'cash'])->assertSessionHasErrors('subcontract');
        // What was held is still released after the end.
        $this->post(route('projects.subcontracts.release-retention', $subcontract->id), ['date' => '2026-06-27', 'amount' => 1200])->assertSessionHasNoErrors();
    }

    public function test_each_part_of_the_project_file_needs_its_own_view_permission(): void
    {
        $project = $this->project();
        $this->subcontract($project);
        $this->service()->recordCost($project, ['date' => '2026-06-15', 'category' => 'labour', 'description' => 'أجور', 'amount' => 100, 'paid_from' => 'accrued']);

        $this->get(route('projects.show', $project->id))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sections.boq', true)->has('boq', 2)->missing('costs')   // the tabs come in a second request
            ->loadDeferredProps('tabs', fn (AssertableInertia $tabs) => $tabs->has('subcontracts', 1)->has('costs', 1)->where('costsTotal', 1)));

        // The equipment role opens projects but holds none of the parts' permissions.
        $this->actingAs($this->userWithRole($this->company, 'equipment_manager'));
        $this->get(route('projects.show', $project->id))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sections.boq', false)->where('sections.costs', false)->where('sections.subcontracts', false)
            ->has('boq', 0)->has('billings', 0)
            ->loadDeferredProps('tabs', fn (AssertableInertia $tabs) => $tabs->has('subcontracts', 0)->has('costs', 0)->has('dailyReports', 0)->has('guarantees', 0)));
    }

    public function test_a_daily_report_is_not_overwritten_by_another_user(): void
    {
        $project = $this->project();
        $manager = $this->userWithRole($this->company, 'project_manager');
        $this->actingAs($manager);
        $this->post(route('projects.daily-reports.store', $project->id), ['date' => '2026-06-15', 'work_done' => 'صب القواعد', 'manpower' => 12])->assertSessionHasNoErrors();
        $this->post(route('projects.daily-reports.store', $project->id), ['date' => '2026-06-15', 'work_done' => 'صب القواعد والأعمدة', 'manpower' => 14])->assertSessionHasNoErrors();
        $this->assertSame(1, ProjectDailyReport::count());

        // Someone who can write reports but not edit the project does not replace his colleague's.
        $other = $this->userWithRole($this->company, 'project_manager');
        $other->roles->first()?->revokePermissionTo('projects.projects.edit');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($other->fresh());
        $this->post(route('projects.daily-reports.store', $project->id), ['date' => '2026-06-15', 'work_done' => 'نص آخر'])->assertSessionHasErrors('date');

        $report = ProjectDailyReport::first();
        $this->assertSame('صب القواعد والأعمدة', $report->work_done);
        $this->assertSame($manager->id, (int) $report->created_by);
        $this->assertSame($manager->id, (int) $report->updated_by);
    }

    public function test_subcontracts_and_guarantees_follow_the_branch_of_their_project(): void
    {
        $a = Branch::create(['name_ar' => 'فرع أ', 'code' => 'BRA', 'is_main' => true, 'is_active' => true]);
        $b = Branch::create(['name_ar' => 'فرع ب', 'code' => 'BRB', 'is_active' => true]);
        $inA = $this->project(['branch_id' => $a->id]);
        $inB = $this->project(['branch_id' => $b->id, 'name' => 'مشروع الفرع ب']);
        $subA = $this->subcontract($inA);
        $subB = $this->subcontract($inB);
        foreach ([$inA, $inB, null] as $i => $project) {
            LetterOfGuarantee::create(['project_id' => $project?->id, 'type' => 'performance', 'number' => "LG-{$i}", 'bank_name' => 'بنك', 'beneficiary' => 'وزارة', 'amount' => 1000, 'issue_date' => '2026-06-01', 'expiry_date' => '2027-06-01', 'status' => 'active']);
        }

        $user = $this->userWithRole($this->company, 'accountant');
        $user->branches()->sync([$a->id]);
        $this->actingAs($user->fresh());

        $this->assertSame([$subA->id], Subcontract::pluck('id')->all());
        $this->assertSame(['LG-0', 'LG-2'], LetterOfGuarantee::orderBy('number')->pluck('number')->all()); // his branch's and the one tied to no project
        $this->post(route('projects.subcontracts.certify', $subB->id), ['date' => '2026-06-20', 'cumulative_value' => 1000])->assertNotFound();
    }

    public function test_a_large_boq_is_saved_and_progressed_in_bulk_and_the_list_carries_figures(): void
    {
        $boq = [];
        foreach (range(1, 30) as $g) {
            $boq[] = ['code' => "G{$g}", 'description' => "باب {$g}", 'is_group' => true];
            foreach (range(1, 40) as $n) {
                $boq[] = ['code' => "G{$g}.{$n}", 'parent_code' => "G{$g}", 'description' => "بند {$n}", 'unit' => 'm', 'quantity' => 10, 'unit_price' => 100, 'unit_cost' => 70];
            }
        }
        $project = $this->service()->create(['customer_id' => $this->customer->id, 'name' => 'مشروع كبير', 'advance_percent' => 0, 'retention_percent' => 0], $boq);

        $this->assertSame(1230, $project->boqItems()->count());
        $this->assertSame(1200000.0, (float) $project->fresh()->contract_value);
        $group = $project->boqItems()->where('code', 'G7')->first();
        $this->assertSame(40, $project->boqItems()->where('parent_id', $group->id)->count());
        $this->assertSame($this->company->id, (int) $group->company_id);

        // Progress on every line in one request, then a billing of all of them.
        $lines = $project->boqItems()->where('is_group', false)->pluck('id');
        DB::enableQueryLog();
        app(ProjectWip::class)->updateProgress($project, $lines->map(fn ($id) => ['boq_item_id' => $id, 'executed_quantity' => 4])->all());
        $this->assertLessThan(40, count(DB::getQueryLog()), 'Progress of 1,200 lines must not query line by line.');
        DB::disableQueryLog();
        $this->assertSame(1200, $project->boqItems()->where('executed_quantity', 4)->count());
        $this->assertSame(1200, ProjectProgressLog::where('project_id', $project->id)->count());

        $billing = $this->service()->draftBilling($project, ['billing_date' => '2026-06-30'], $lines->map(fn ($id) => ['boq_item_id' => $id, 'current_quantity' => 2])->all());
        $this->assertSame(240000.0, (float) $billing->current_value);
        $this->assertSame(1200, $billing->items()->count());
        $this->service()->approveBilling($billing);
        $this->assertSame(1200, $project->boqItems()->where('billed_quantity', 2)->count());

        $this->service()->recordCost($project, ['date' => '2026-06-15', 'category' => 'labour', 'description' => 'أجور', 'amount' => 5000, 'paid_from' => 'accrued']);
        $this->get(route('projects.index'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('projects.data.0.billed_to_date', fn ($v) => (float) $v === 240000.0)
            ->where('projects.data.0.cost_to_date', fn ($v) => (float) $v === 5000.0)
            ->where('projects.data.0.progress_percent', fn ($v) => (float) $v === 20.0));
    }

    public function test_the_wip_adjustment_is_posted_for_every_running_project_at_once(): void
    {
        $first = $this->project();
        $second = $this->project(['name' => 'مشروع ثانٍ']);
        $closed = $this->project(['name' => 'مشروع مغلق']);
        foreach ([$first, $second, $closed] as $project) {
            $item = $project->boqItems()->where('code', 'A.1')->first();
            app(ProjectWip::class)->updateProgress($project, [['boq_item_id' => $item->id, 'executed_quantity' => 10]]);
        }
        $closed->update(['status' => 'closed']);

        $this->post(route('projects.wip.post-all'), ['date' => '2026-06-15'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(2, ProjectWipEntry::count());
        $this->assertSame(0, ProjectWipEntry::where('project_id', $closed->id)->count());

        // Asked again for the same date: nothing is posted twice, and the projects are named.
        $this->post(route('projects.wip.post-all'), ['date' => '2026-06-15'])->assertSessionHas('warning');
        $this->assertSame(2, ProjectWipEntry::count());
    }

    public function test_a_subcontractor_certificate_is_drafted_approved_by_another_and_carries_deductions(): void
    {
        $project = $this->project();
        $subcontract = $this->subcontract($project, 100000);   // 10% retention
        $accountant = $this->userWithRole($this->company, 'accountant');
        $this->actingAs($accountant);

        $this->post(route('projects.subcontracts.certify', $subcontract->id), ['date' => '2026-06-20', 'cumulative_value' => 20000, 'vat_rate' => 15, 'deductions' => [
            ['kind' => 'penalty', 'description' => 'غرامة تأخير أسبوع', 'amount' => 1500],
            ['kind' => 'backcharge', 'description' => 'مواد صُرفت له', 'amount' => 500],
        ]])->assertSessionHasNoErrors();

        $draft = $subcontract->certificates()->first();
        $this->assertSame('draft', $draft->status);
        $this->assertSame(2000.0, (float) $draft->deductions);
        $this->assertSame(19000.0, (float) $draft->net_payable);   // 20,000 + 3,000 VAT − 2,000 retention − 2,000 deductions
        $this->assertNull($draft->purchase_invoice_id);
        // Nothing is posted by a draft, and it is not in the VAT return.
        $this->assertSame(0.0, (float) $subcontract->fresh()->certified_to_date);
        $this->assertSame(0.0, round((float) Account::find(app(AccountMap::class)->id('vat_input'))->balance, 2));
        // One draft at a time, and its author does not approve it.
        $this->post(route('projects.subcontracts.certify', $subcontract->id), ['date' => '2026-06-21', 'cumulative_value' => 25000])->assertSessionHasErrors('cumulative_value');
        $this->post(route('projects.certificates.approve', $draft->id))->assertSessionHasErrors('approval');
        $this->post(route('projects.certificates.cancel', $draft->id), ['reason' => 'خطأ إدخال'])->assertSessionHasErrors('certificate');

        $this->actingAs($this->owner);
        $this->post(route('projects.certificates.approve', $draft->id))->assertSessionHasNoErrors();
        $certificate = $draft->fresh();
        $this->assertSame('approved', $certificate->status);
        $this->assertSame($this->owner->id, (int) $certificate->approved_by);

        $balance = fn (string $role) => round((float) Account::find(app(AccountMap::class)->id($role))->balance, 2);
        $this->assertSame(18000.0, $balance('subcontractor_costs'));   // the work less what was taken off him
        $this->assertSame(3000.0, $balance('vat_input'));
        $this->assertSame(19000.0, $balance('payables'));
        $this->assertSame(2000.0, $balance('retention_payable'));
        $bill = PurchaseInvoice::findOrFail($certificate->purchase_invoice_id);
        $this->assertSame(23000.0, (float) $bill->total);
        $this->assertSame(19000.0, (float) $bill->remaining_amount);
        $this->assertSame(18000.0, (float) ProjectCost::where('project_id', $project->id)->where('source', 'subcontract')->sum('amount'));
        $this->assertSame(20000.0, (float) $subcontract->fresh()->certified_to_date);

        // A second draft can be dropped; cancelling the approved one puts everything back.
        $this->post(route('projects.subcontracts.certify', $subcontract->id), ['date' => '2026-06-25', 'cumulative_value' => 30000])->assertSessionHasNoErrors();
        $second = $subcontract->certificates()->where('status', 'draft')->first();
        $this->delete(route('projects.certificates.destroy', $second->id))->assertSessionHasNoErrors();
        $this->assertSame(1, $subcontract->certificates()->count());
        $this->post(route('projects.certificates.cancel', $certificate->id), ['reason' => 'أُعيد قياس الأعمال'])->assertSessionHasNoErrors();
        $this->assertSame(0.0, $balance('subcontractor_costs'));
        $this->assertSame(0.0, $balance('payables'));
        $this->assertSame(0.0, (float) $subcontract->fresh()->certified_to_date);

        // Deductions may not pass what is payable.
        $this->post(route('projects.subcontracts.certify', $subcontract->id), ['date' => '2026-06-26', 'cumulative_value' => 1000, 'deductions' => [['kind' => 'other', 'description' => 'كبير', 'amount' => 5000]]])->assertSessionHasErrors('deductions');
    }

    public function test_purchase_orders_of_a_project_and_open_subcontracts_are_its_commitments_and_forecast(): void
    {
        $project = $this->project();   // contract 100,000 — estimated cost 75,000
        $supplier = Supplier::create(['name' => 'مورد حديد', 'status' => 'active']);
        $report = fn () => app(ProjectReport::class)->summary($project->fresh());
        $this->assertSame(0.0, (float) $report()['committed_total']);
        $this->assertSame(75000.0, (float) $report()['forecast_cost']);

        $this->post(route('purchases.orders.store'), ['supplier_id' => $supplier->id, 'project_id' => $project->id, 'order_date' => '2026-06-15',
            'items' => [['item_name' => 'حديد تسليح', 'quantity' => 10, 'unit_price' => 3000, 'tax_rate' => 15]]])->assertSessionHasNoErrors();
        $order = PurchaseOrder::firstOrFail();
        $this->assertSame($project->id, (int) $order->project_id);
        // A draft order binds nothing yet.
        $this->assertSame(0.0, (float) $report()['committed_orders']);

        $this->post(route('purchases.orders.submit', $order->id))->assertSessionHasNoErrors();
        $this->assertSame('approved', $order->fresh()->status);
        $this->subcontract($project, 40000);
        $summary = $report();
        $this->assertSame(30000.0, (float) $summary['committed_orders']);        // before VAT
        $this->assertSame(1, $summary['open_orders']);
        $this->assertSame(40000.0, (float) $summary['committed_subcontracts']);
        $this->assertSame(75000.0, (float) $summary['forecast_cost']);            // still within the estimate

        // Billing part of the order moves that part from commitment to actual cost, on the project.
        $item = $order->items()->first();
        $this->post(route('purchases.orders.convert', $order->id), ['lines' => [['item_id' => $item->id, 'quantity' => 4]]])->assertSessionHasNoErrors();
        $bill = PurchaseInvoice::where('purchase_order_id', $order->id)->firstOrFail();
        $this->assertSame($project->id, (int) $bill->project_id);
        $this->assertSame($project->cost_center_id, (int) $bill->cost_center_id);
        $summary = $report();
        $this->assertSame(18000.0, (float) $summary['committed_orders']);
        $this->assertSame(12000.0, (float) $summary['actual_cost']);

        // Commitments beyond the estimate show as an overrun at completion.
        $this->subcontract($project, 30000);
        $summary = $report();
        $this->assertSame(100000.0, (float) $summary['forecast_cost']);           // 12,000 spent + 18,000 + 70,000 committed
        $this->assertSame(-25000.0, (float) $summary['forecast_variance']);
        $this->assertSame(0.0, (float) $summary['forecast_profit']);
    }

    public function test_a_project_budget_is_revised_approved_by_another_and_compared_with_the_cost(): void
    {
        $project = $this->project();   // estimated cost of the BOQ 75,000
        $owner = auth()->user();
        $report = fn () => app(ProjectReport::class)->summary($project->fresh());
        $budgets = app(ProjectBudgets::class);
        $lines = fn (array $amounts) => collect($amounts)->map(fn ($amount, $category) => ['category' => $category, 'amount' => $amount])->values()->all();

        // The project manager prepares the budget but does not approve it.
        $manager = $this->userWithRole($this->company, 'project_manager');
        $this->actingAs($manager);
        $this->post(route('projects.budgets.store', $project->id), ['date' => '2026-06-01', 'lines' => $lines(['material' => 40000, 'labour' => 20000, 'subcontract' => 20000, 'overhead' => 0])])->assertSessionHasNoErrors();
        $first = ProjectBudget::firstOrFail();
        $this->assertSame([1, 'draft', 80000.0, 3], [$first->revision, $first->status, (float) $first->total, $first->lines()->count()]);
        $this->post(route('projects.budgets.store', $project->id), ['date' => '2026-06-02', 'lines' => $lines(['material' => 1])])->assertSessionHasErrors('budget');
        $this->post(route('projects.budgets.approve', [$project->id, $first->id]))->assertForbidden();
        try {
            $budgets->approve($first);
            $this->fail('The author approved his own budget.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }
        // A draft is not the yardstick yet.
        $this->assertSame(0.0, (float) $report()['budget_total']);
        $this->assertSame(75000.0, (float) $report()['forecast_cost']);

        $this->put(route('projects.budgets.update', [$project->id, $first->id]), ['date' => '2026-06-01', 'lines' => $lines(['material' => 40000, 'labour' => 25000, 'subcontract' => 20000])])->assertSessionHasNoErrors();
        $this->actingAs($owner);
        $this->post(route('projects.budgets.approve', [$project->id, $first->id]))->assertSessionHasNoErrors();
        $this->assertSame('approved', $first->fresh()->status);
        $this->assertSame(85000.0, (float) $report()['budget_total']);
        $this->assertSame(85000.0, (float) $report()['forecast_cost']);
        // An approved revision is closed: changes come as a new revision.
        $this->put(route('projects.budgets.update', [$project->id, $first->id]), ['date' => '2026-06-01', 'lines' => $lines(['material' => 1])])->assertSessionHasErrors('budget');
        $this->delete(route('projects.budgets.destroy', [$project->id, $first->id]))->assertSessionHasErrors('budget');

        // Cost against the budget, per type and per BOQ line.
        $item = $project->boqItems()->where('code', 'A.1')->first();
        $this->service()->recordCost($project, ['date' => '2026-06-15', 'category' => 'labour', 'description' => 'أجور', 'amount' => 30000, 'paid_from' => 'accrued', 'boq_item_id' => $item->id]);
        $this->service()->recordCost($project, ['date' => '2026-06-16', 'category' => 'equipment', 'description' => 'رافعة', 'amount' => 2000, 'paid_from' => 'accrued']);
        $rows = collect($budgets->comparison($project)['rows'])->keyBy('category');
        $this->assertSame([25000.0, 30000.0, -5000.0, 120.0], [$rows['labour']['budget'], $rows['labour']['actual'], $rows['labour']['variance'], $rows['labour']['used_percent']]);
        $this->assertSame([0.0, 2000.0, null], [$rows['equipment']['budget'], $rows['equipment']['actual'], $rows['equipment']['used_percent']]);
        $this->assertSame(40000.0, $rows['material']['variance']);

        // A second revision replaces the first once approved; the first stays on record.
        $this->actingAs($manager);
        $this->post(route('projects.budgets.store', $project->id), ['date' => '2026-07-01', 'notes' => 'ارتفاع الأجور', 'lines' => $lines(['material' => 40000, 'labour' => 35000, 'equipment' => 5000, 'subcontract' => 20000])])->assertSessionHasNoErrors();
        $second = ProjectBudget::where('revision', 2)->firstOrFail();
        $this->assertSame(1, $budgets->current($project)->revision);
        $this->actingAs($owner);
        $this->post(route('projects.budgets.approve', [$project->id, $second->id]))->assertSessionHasNoErrors();
        $this->assertSame(2, $budgets->current($project)->revision);
        $this->assertSame(100000.0, (float) $report()['budget_total']);
        $this->assertSame(100000.0, (float) $report()['forecast_variance'] + (float) $report()['forecast_cost']);

        $this->get(route('projects.show', $project->id))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sections.budget', true)->where('boq.0.actual_cost', fn ($v) => (float) $v === 30000.0)
            ->loadDeferredProps('tabs', fn (AssertableInertia $tabs) => $tabs->where('budget.comparison.revision', 2)->has('budget.revisions', 2)->has('budget.comparison.rows', 6)));

        // A budget of another project is not reached through this one.
        $other = $this->project(['name' => 'مشروع آخر']);
        $this->post(route('projects.budgets.approve', [$other->id, $second->id]))->assertNotFound();
        // Without the costs permission the budget is withheld.
        $this->actingAs($this->userWithRole($this->company, 'equipment_manager'));
        $this->get(route('projects.show', $project->id))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sections.budget', false)->loadDeferredProps('tabs', fn (AssertableInertia $tabs) => $tabs->where('budget', null)));
    }

    public function test_revenue_by_cost_to_cost_and_the_provision_for_an_expected_loss(): void
    {
        $project = $this->project(['revenue_method' => 'cost']);   // contract 100,000 — estimated cost 75,000
        $this->assertSame('cost', $project->fresh()->revenue_method);
        $wip = app(ProjectWip::class);
        $map = app(AccountMap::class);
        $balance = fn (string $role) => round((float) JournalEntryLine::where('account_id', $map->id($role))
            ->whereHas('journalEntry', fn ($q) => $q->whereIn('status', ['posted', 'reversed']))->selectRaw('COALESCE(SUM(debit - credit), 0) as v')->value('v'), 2);

        // 30,000 spent of 75,000 expected: 40% of the contract is earned, none billed yet.
        $this->service()->recordCost($project, ['date' => '2026-06-15', 'category' => 'labour', 'description' => 'أجور', 'amount' => 30000, 'paid_from' => 'accrued']);
        $f = $wip->figures($project->fresh(), Carbon::parse('2026-06-30'));
        $this->assertSame(['cost', 30000.0, 75000.0, 40.0, 40000.0, 40000.0, 0.0], [$f['method'], $f['cost'], $f['cost_at_completion'], $f['percent'], $f['earned'], $f['wip'], $f['expected_loss']]);
        $this->assertSame(0.0, $wip->figures($project->fresh(), Carbon::parse('2026-06-10'))['earned']);   // before the cost was booked
        $june = $wip->post($project, '2026-06-30');
        $this->assertSame(['cost', 40.0, 40000.0, 0.0], [$june->method, (float) $june->percent, (float) $june->amount, (float) $june->loss_provision]);

        // A subcontract of 90,000 takes the cost at completion to 120,000: a loss of 20,000 on the contract,
        // a quarter of it already in the books with the work done, the rest held as a provision.
        $subcontract = $this->subcontract($project, 90000);
        $f = $wip->figures($project->fresh(), Carbon::parse('2026-07-31'));
        $this->assertSame([120000.0, 25.0, 25000.0, 20000.0, 15000.0, 0.0], [$f['cost_at_completion'], $f['percent'], $f['earned'], $f['expected_loss'], $f['loss_required'], $f['loss_held']]);
        $july = $wip->post($project, '2026-07-31');
        $this->assertSame(15000.0, (float) $july->loss_provision);
        $this->assertSame(-15000.0, $balance('contract_loss_provision'));
        $this->assertSame(15000.0, $balance('contract_loss_expense'));
        // The provision is not cost incurred: the percentage does not feed on it.
        $this->assertSame(30000.0, app(ProjectReport::class)->actualCost($project->fresh()));
        $summary = app(ProjectReport::class)->summary($project->fresh());
        $this->assertSame([20000.0, 15000.0], [(float) $summary['expected_loss'], (float) $summary['loss_provision']]);
        // The asset is reversed the next day; the provision stays.
        $this->assertSame(0.0, $balance('contract_asset'));

        // Once the commitment goes, so does the loss: the next run releases the provision.
        $this->service()->terminateSubcontract($subcontract->fresh(), '2026-08-10', 'أُلغي نطاق العمل');
        $this->post(route('projects.wip.post', $project->id), ['date' => '2026-08-31'])->assertSessionHasNoErrors();
        $august = ProjectWipEntry::whereDate('date', '2026-08-31')->firstOrFail();
        $this->assertSame([-15000.0, 40000.0], [(float) $august->loss_provision, (float) $august->amount]);
        $this->assertSame(0.0, $balance('contract_loss_provision'));
        $this->assertSame(0.0, $balance('contract_loss_expense'));

        // The monthly run does every running project of every company, and leaves a date already done alone.
        $this->artisan('erp:project-revenue', ['--date' => '2026-09-30'])->assertSuccessful();
        $this->assertSame(1, ProjectWipEntry::whereDate('date', '2026-09-30')->count());
        $this->artisan('erp:project-revenue', ['--date' => '2026-09-30'])->assertSuccessful();
        $this->assertSame(1, ProjectWipEntry::whereDate('date', '2026-09-30')->count());

        // The method is chosen on the project and can be changed.
        $this->put(route('projects.update', $project->id), ['name' => $project->name, 'status' => 'active', 'advance_percent' => 10, 'retention_percent' => 5, 'revenue_method' => 'output'])->assertSessionHasNoErrors();
        $this->assertSame('output', $wip->figures($project->fresh())['method']);
        $this->assertSame(0.0, $wip->figures($project->fresh())['earned']);   // nothing executed on the BOQ
    }

    public function test_the_payroll_charges_pay_to_projects_by_the_hours_logged_on_them(): void
    {
        $project = $this->project();
        $item = $project->boqItems()->where('code', 'A.1')->first();
        $employee = Employee::create(['name' => 'سالم', 'job_title' => 'نجار', 'department' => 'التنفيذ', 'hire_date' => '2020-01-01', 'nationality' => 'SA',
            'basic_salary' => 10000, 'housing_allowance' => 2500, 'transport_allowance' => 1000, 'other_allowances' => 0, 'total_salary' => 13500,
            'status' => 'active', 'gosi_registered' => true, 'employee_number' => 'E900']);
        $office = Employee::create(['name' => 'ماجد', 'job_title' => 'محاسب', 'department' => 'المالية', 'hire_date' => '2020-01-01', 'nationality' => 'SA',
            'basic_salary' => 5000, 'housing_allowance' => 0, 'transport_allowance' => 0, 'other_allowances' => 0, 'total_salary' => 5000,
            'status' => 'active', 'gosi_registered' => false, 'employee_number' => 'E901']);

        // Fifteen days of eight hours on the project: half of the month the payroll pays for.
        foreach (range(1, 15) as $day) {
            $this->post(route('projects.timesheets.store', $project->id), ['date' => sprintf('2026-06-%02d', $day), 'rows' => [['employee_id' => $employee->id, 'hours' => 8, 'boq_item_id' => $item->id]]])->assertSessionHasNoErrors();
        }
        $this->assertSame(15, ProjectTimesheet::count());
        // The same day again replaces the hours; another project's item is refused, and so are more than 24 hours in a day.
        $this->post(route('projects.timesheets.store', $project->id), ['date' => '2026-06-15', 'rows' => [['employee_id' => $employee->id, 'hours' => 8, 'boq_item_id' => $item->id]]])->assertSessionHasNoErrors();
        $this->assertSame(120.0, (float) ProjectTimesheet::sum('hours'));
        $other = $this->project(['name' => 'مشروع آخر']);
        $this->post(route('projects.timesheets.store', $other->id), ['date' => '2026-06-15', 'rows' => [['employee_id' => $employee->id, 'hours' => 8, 'boq_item_id' => $item->id]]])->assertSessionHasErrors('rows');
        $this->post(route('projects.timesheets.store', $other->id), ['date' => '2026-06-15', 'rows' => [['employee_id' => $employee->id, 'hours' => 17]]])->assertSessionHasErrors('rows');

        $payrolls = app(PayrollService::class);
        $payroll = $payrolls->generate(2026, 6);
        $payrolls->approve($payroll);
        $payroll = $payroll->fresh('items');
        $mine = $payroll->items->firstWhere('employee_id', $employee->id);
        $this->assertSame(30.0, (float) $mine->days_worked);
        $expense = (float) $mine->gross_salary;
        $employer = (float) $mine->gosi_employer;
        $this->assertGreaterThan(0, $employer);

        $lines = JournalEntryLine::whereHas('journalEntry', fn ($q) => $q->where('source_type', $payroll->getMorphClass())->where('source_id', $payroll->id))->get();
        $onProject = $lines->where('project_id', $project->id);
        $this->assertSame(round($expense / 2, 2) + round($employer / 2, 2), round((float) $onProject->sum('debit'), 2));
        $this->assertTrue($onProject->every(fn ($l) => (int) $l->cost_center_id === (int) $project->cost_center_id));
        // The entry still carries the whole payroll and balances.
        $this->assertSame(round((float) $lines->sum('debit'), 2), round((float) $lines->sum('credit'), 2));
        $this->assertSame(round($expense + $employer + 5000, 2), round((float) $lines->sum('debit'), 2));

        $charged = round($expense / 2, 2) + round($employer / 2, 2);
        $cost = ProjectCost::where('project_id', $project->id)->where('source', 'payroll')->firstOrFail();
        $this->assertSame([$charged, 'labour', $item->id, 120.0, $payroll->payroll_number], [(float) $cost->amount, $cost->category, (int) $cost->boq_item_id, (float) $cost->quantity, $cost->reference]);
        $this->assertSame($charged, app(ProjectReport::class)->actualCost($project->fresh()));
        $this->assertSame(0.0, app(ProjectReport::class)->actualCost($other->fresh()));

        // The hours of an approved month are closed, and the register line is not cancelled by hand.
        $this->post(route('projects.timesheets.store', $project->id), ['date' => '2026-06-20', 'rows' => [['employee_id' => $employee->id, 'hours' => 8]]])->assertSessionHasErrors('rows');
        $this->delete(route('projects.timesheets.destroy', [$project->id, ProjectTimesheet::firstOrFail()->id]))->assertSessionHasErrors('rows');
        $this->post(route('projects.costs.cancel', $cost->id), ['reason' => 'تجربة'])->assertSessionHasErrors();

        $this->get(route('projects.show', $project->id))->assertInertia(fn (AssertableInertia $page) => $page->where('sections.timesheets', true)
            ->loadDeferredProps('tabs', fn (AssertableInertia $tabs) => $tabs->has('timesheets', 15)->where('timesheetHours', 120)->has('employees', 2)));

        // Unapproving the payroll takes the charge back and reopens the hours.
        $payrolls->unapprove($payroll);
        $this->assertSame(0, ProjectCost::where('source', 'payroll')->count());
        $this->assertSame(0.0, app(ProjectReport::class)->actualCost($project->fresh()));
        $this->delete(route('projects.timesheets.destroy', [$project->id, ProjectTimesheet::firstOrFail()->id]))->assertSessionHasNoErrors();
        $this->assertSame(14, ProjectTimesheet::count());
    }

    public function test_a_contract_in_a_foreign_currency_bills_in_it_and_keeps_the_books_in_the_base_currency(): void
    {
        Currency::create(['code' => 'USD', 'name_ar' => 'دولار أمريكي', 'name_en' => 'US Dollar', 'symbol_ar' => '$', 'symbol_en' => 'USD', 'exchange_rate' => 3.75]);
        $project = $this->project(['currency_code' => 'USD']);   // contract 100,000 USD
        $this->assertSame(['USD', 3.75], [$project->currency_code, (float) $project->exchange_rate]);
        $map = app(AccountMap::class);
        $balance = fn (string $role) => round((float) JournalEntryLine::where('account_id', $map->id($role))
            ->whereHas('journalEntry', fn ($q) => $q->whereIn('status', ['posted', 'reversed']))->selectRaw('COALESCE(SUM(debit - credit), 0) as v')->value('v'), 2);

        // The advance: 10,000 USD at 3.75.
        $advance = $this->service()->receiveAdvance($project, ['date' => '2026-06-01', 'amount' => 10000, 'payment_method' => 'bank_transfer']);
        $this->assertSame(['USD', 3.75, 10000.0], [$advance->currency_code, (float) $advance->exchange_rate, (float) $advance->subtotal]);
        $this->assertSame(-37500.0, $balance('customer_advances'));
        $this->assertSame(10000.0, (float) $project->fresh()->advance_received);   // the project counts in its own currency

        // A billing of 5,000 USD at 3.80: 500 of the advance comes back at the 3.75 it was received at.
        $item = $project->boqItems()->where('code', 'A.1')->first();
        $billing = $this->service()->draftBilling($project->fresh(), ['billing_date' => '2026-06-30', 'exchange_rate' => 3.8], [['boq_item_id' => $item->id, 'current_quantity' => 10]]);
        $this->assertSame([5000.0, 500.0, 250.0], [(float) $billing->current_value, (float) $billing->advance_recovery, (float) $billing->retention]);
        $this->actingAs($this->userWithRole($this->company));
        $invoice = $this->service()->approveBilling($billing);
        $this->assertSame(['USD', 3.8, 5175.0, 4925.0], [$invoice->currency_code, (float) $invoice->exchange_rate, (float) $invoice->total, (float) $invoice->fresh()->remaining_amount]);
        $this->assertSame(3.8, (float) $billing->fresh()->exchange_rate);
        $this->assertSame(-19000.0, $balance('contract_revenue'));
        $this->assertSame(-35625.0, $balance('customer_advances'));       // 37,500 less 500 × 3.75
        $this->assertSame(950.0, $balance('retention_receivable'));
        $this->assertSame(25.0, $balance('fx_difference'));               // 500 × (3.80 − 3.75)
        $this->assertSame(18715.0, (float) $this->customer->fresh()->current_balance);

        // Figures: the contract in USD, profit judged in the base currency.
        $summary = app(ProjectReport::class)->summary($project->fresh());
        $this->assertSame(['USD', 3.75, 100000.0, 375000.0, 5000.0], [$summary['currency'], (float) $summary['rate'], (float) $summary['contract_value'], (float) $summary['contract_value_base'], (float) $summary['billed_to_date']]);
        $this->assertSame(300000.0, (float) $summary['forecast_profit']);   // 375,000 less the 75,000 estimate
        $wip = app(ProjectWip::class)->figures($project->fresh());
        $this->assertSame([375000.0, 19000.0], [$wip['contract_value'], $wip['billed']]);

        // The retention leaves the books at the rate it was held at.
        $this->service()->releaseRetention($project->fresh(), 250, '2026-07-15');
        $this->assertSame(0.0, $balance('retention_receivable'));
        $this->assertSame(5175.0, (float) $invoice->fresh()->remaining_amount);
        $this->assertSame(19665.0, (float) $this->customer->fresh()->current_balance);

        // Cancelling the release and then the billing puts the customer's balance back.
        $event = ProjectFinanceEvent::where('kind', 'retention_release')->firstOrFail();
        app(ProjectCancellation::class)->event($event, 'خطأ');
        $this->assertSame(18715.0, (float) $this->customer->fresh()->current_balance);
        app(ProjectCancellation::class)->billing($billing->fresh(), 'خطأ في الكميات');
        $this->assertSame(0.0, (float) $this->customer->fresh()->current_balance);
        $this->assertSame(0.0, $balance('contract_revenue'));
        $this->assertSame(-37500.0, $balance('customer_advances'));
    }

    public function test_a_billing_carries_materials_on_site_client_deductions_overrun_and_a_final_stage(): void
    {
        $project = $this->project(['overrun_percent' => 10, 'retention_first_percent' => 50, 'retention_period_days' => 30]);   // contract 100,000, retention 5%
        $item = $project->boqItems()->where('code', 'A.1')->first();   // 100 m3 at 500
        $map = app(AccountMap::class);
        $balance = fn (string $role) => round((float) JournalEntryLine::where('account_id', $map->id($role))
            ->whereHas('journalEntry', fn ($q) => $q->whereIn('status', ['posted', 'reversed']))->selectRaw('COALESCE(SUM(debit - credit), 0) as v')->value('v'), 2);
        $store = fn (array $data) => $this->post(route('projects.billings.store', $project->id), $data);

        // Work of 20,000, materials on site of 4,000, and a delay penalty of 1,000 taken off what is payable.
        $store(['billing_date' => '2026-06-30', 'materials_on_site' => 4000, 'lines' => [['boq_item_id' => $item->id, 'current_quantity' => 40]],
            'deductions' => [['kind' => 'penalty', 'description' => 'غرامة تأخير', 'amount' => 1000]]])->assertSessionHasNoErrors();
        $first = ProgressBilling::firstOrFail();
        $this->assertSame([24000.0, 1200.0, 3600.0, 1000.0, 25400.0], [(float) $first->current_value, (float) $first->retention, (float) $first->vat_amount, (float) $first->deductions, (float) $first->net_payable]);
        $invoice = $this->service()->approveBilling($first);
        $this->assertSame([27600.0, 25400.0, 2], [(float) $invoice->total, (float) $invoice->fresh()->remaining_amount, $invoice->items()->count()]);   // the tax invoice is whole
        $this->assertSame(-23000.0, $balance('contract_revenue'));   // the penalty comes out of the revenue
        $this->assertSame(25400.0, $balance('receivables'));
        $this->assertSame(25400.0, (float) $this->customer->fresh()->current_balance);
        $this->get(route('projects.billings.show', [$project->id, $first->id]))->assertInertia(fn (AssertableInertia $page) => $page->has('billing.deduction_lines', 1));

        // Not handed over yet: no retention is released.
        $this->assertThrows(fn () => $this->service()->releaseRetention($project->fresh(), 100, '2026-07-01'), ValidationException::class);

        // Deductions may not pass what is payable; a line may pass its quantity by the 10% allowed, not more.
        $store(['billing_date' => '2026-07-31', 'materials_on_site' => 4000, 'lines' => [['boq_item_id' => $item->id, 'current_quantity' => 1]],
            'deductions' => [['kind' => 'other', 'description' => 'كبير', 'amount' => 5000]]])->assertSessionHasErrors('deductions');
        $store(['billing_date' => '2026-07-31', 'lines' => [['boq_item_id' => $item->id, 'current_quantity' => 71]]])->assertSessionHasErrors('lines');
        $this->assertSame(1, ProgressBilling::count());

        // The final billing: 70 more (110 in all), the materials now built into the work leave the billing.
        $store(['billing_date' => '2026-07-31', 'materials_on_site' => 0, 'is_final' => true, 'lines' => [['boq_item_id' => $item->id, 'current_quantity' => 70]]])->assertSessionHasNoErrors();
        $final = ProgressBilling::where('sequence', 2)->firstOrFail();
        $this->assertSame([31000.0, 4000.0, 1550.0, true], [(float) $final->current_value, (float) $final->materials_previous, (float) $final->retention, $final->is_final]);
        $invoice = $this->service()->approveBilling($final);
        $this->assertSame([31000.0, 35650.0], [(float) $invoice->subtotal, (float) $invoice->total]);
        $this->assertSame(110.0, (float) $item->fresh()->billed_quantity);
        $this->assertSame(['completed', '2026-07-31'], [$project->fresh()->status, $project->fresh()->handover_date->toDateString()]);
        $store(['billing_date' => '2026-08-05', 'lines' => [['boq_item_id' => $project->boqItems()->where('code', 'A.2')->first()->id, 'current_quantity' => 1]]])->assertSessionHasErrors('billing');

        // Retention of 2,750: half at handover, the rest when the 30 days of the defects period are over.
        $this->assertSame(2750.0, (float) $project->fresh()->retention_held);
        $this->assertThrows(fn () => $this->service()->releaseRetention($project->fresh(), 2000, '2026-08-01'), ValidationException::class);
        $this->service()->releaseRetention($project->fresh(), 1375, '2026-08-01');
        $this->assertThrows(fn () => $this->service()->releaseRetention($project->fresh(), 1, '2026-08-02'), ValidationException::class);
        $this->service()->releaseRetention($project->fresh(), 1375, '2026-09-01');
        $this->assertSame(0.0, $balance('retention_receivable'));

        // Cancelling the final billing reopens the project to billing (after its retention release is taken back).
        foreach (ProjectFinanceEvent::where('kind', 'retention_release')->orderByDesc('id')->get() as $event) {
            app(ProjectCancellation::class)->event($event, 'تراجع');
        }
        app(ProjectCancellation::class)->billing($final->fresh(), 'أُعيد القياس');
        $this->assertNull($project->fresh()->handover_date);
        $this->assertSame(40.0, (float) $item->fresh()->billed_quantity);
    }

    public function test_a_variation_with_lines_changes_the_boq_and_an_accepted_claim_becomes_a_variation(): void
    {
        $project = $this->project();   // A.1 100 × 500, A.2 20 × 2,500 = 100,000
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $a2 = $project->boqItems()->where('code', 'A.2')->first();

        // Five tons less of A.2 and a new line: the order is worth what its lines add up to.
        $this->post(route('projects.variations.store', $project->id), ['date' => '2026-06-10', 'description' => 'تعديل التسليح وإضافة عزل', 'time_impact_days' => 7, 'items' => [
            ['boq_item_id' => $a2->id, 'quantity' => -5],
            ['description' => 'عزل مائي', 'unit' => 'm2', 'quantity' => 200, 'unit_price' => 40, 'unit_cost' => 30],
        ]])->assertSessionHasNoErrors();
        $variation = ProjectVariation::firstOrFail();
        $this->assertSame([-4500.0, -4000.0, 2], [(float) $variation->amount, (float) $variation->cost_impact, $variation->items()->count()]);
        // A new line cannot be negative, and a line of another project is refused.
        $this->post(route('projects.variations.store', $project->id), ['date' => '2026-06-10', 'description' => 'خطأ', 'items' => [['description' => 'حذف', 'quantity' => -1, 'unit_price' => 10]]])->assertSessionHasErrors('items');
        $foreign = $this->project(['name' => 'مشروع آخر'])->boqItems()->first();
        $this->post(route('projects.variations.store', $project->id), ['date' => '2026-06-10', 'description' => 'خطأ', 'items' => [['boq_item_id' => $foreign->id, 'quantity' => 1]]])->assertSessionHasErrors('items');
        $this->assertSame(1, ProjectVariation::where('project_id', $project->id)->count());

        $this->post(route('projects.variations.approve', [$project->id, $variation->id]))->assertSessionHasNoErrors();
        $this->assertSame(15.0, (float) $a2->fresh()->quantity);
        $added = $project->boqItems()->where('variation_id', $variation->id)->firstOrFail();
        $this->assertSame([$variation->number.'.2', 200.0, 40.0, 30.0], [$added->code, (float) $added->quantity, (float) $added->unit_price, (float) $added->unit_cost]);
        $this->assertSame(95500.0, (float) $project->fresh()->contract_value);
        $this->assertSame(95500.0, (float) $project->boqItems()->where('is_group', false)->get()->sum(fn ($i) => (float) $i->quantity * (float) $i->unit_price));

        // A line is not cut below what was already billed.
        $billing = $this->service()->draftBilling($project->fresh(), ['billing_date' => '2026-06-30'], [['boq_item_id' => $a1->id, 'current_quantity' => 40]]);
        $this->service()->approveBilling($billing);
        $cut = $this->service()->addVariation($project->fresh(), ['date' => '2026-07-01', 'description' => 'حذف خرسانة', 'items' => [['boq_item_id' => $a1->id, 'quantity' => -70]]]);
        $this->post(route('projects.variations.approve', [$project->id, $cut->id]))->assertSessionHasErrors('variation');
        $this->assertSame(['draft', 100.0], [$cut->fresh()->status, (float) $a1->fresh()->quantity]);

        // A claim: 20,000 and 15 days asked, 12,000 and 10 days granted, then turned into a variation order.
        $this->post(route('projects.claims.store', $project->id), ['date' => '2026-07-05', 'title' => 'تأخر تسليم الموقع', 'amount' => 20000, 'time_days' => 15])->assertSessionHasNoErrors();
        $this->post(route('projects.claims.store', $project->id), ['date' => '2026-07-05', 'title' => 'بلا قيمة'])->assertSessionHasErrors('amount');
        $claim = ProjectClaim::firstOrFail();
        $this->assertStringStartsWith($project->code.'-CLM-', $claim->number);
        $this->post(route('projects.claims.convert', [$project->id, $claim->id]))->assertSessionHasErrors('claim');   // not accepted yet
        $this->post(route('projects.claims.decide', [$project->id, $claim->id]), ['status' => 'accepted', 'decided_on' => '2026-07-20', 'approved_amount' => 25000])->assertSessionHasErrors('approved_amount');
        $this->post(route('projects.claims.decide', [$project->id, $claim->id]), ['status' => 'accepted', 'decided_on' => '2026-07-20', 'approved_amount' => 12000, 'approved_days' => 10])->assertSessionHasNoErrors();
        $this->post(route('projects.claims.convert', [$project->id, $claim->id]))->assertSessionHasNoErrors();
        $claim->refresh();
        $fromClaim = ProjectVariation::findOrFail($claim->variation_id);
        $this->assertSame(['converted', 'draft', 12000.0, 10], [$claim->status, $fromClaim->status, (float) $fromClaim->amount, (int) $fromClaim->time_impact_days]);
        $this->post(route('projects.claims.convert', [$project->id, $claim->id]))->assertSessionHasErrors('claim');
        // The contract moves only when that variation is approved.
        $this->assertSame(95500.0, (float) $project->fresh()->contract_value);
        $this->post(route('projects.variations.approve', [$project->id, $fromClaim->id]))->assertSessionHasNoErrors();
        $this->assertSame(107500.0, (float) $project->fresh()->contract_value);

        // A rejected claim stays on record and changes nothing.
        $this->post(route('projects.claims.store', $project->id), ['date' => '2026-07-25', 'title' => 'ارتفاع أسعار الحديد', 'amount' => 30000])->assertSessionHasNoErrors();
        $second = ProjectClaim::where('id', '!=', $claim->id)->firstOrFail();
        $this->post(route('projects.claims.decide', [$project->id, $second->id]), ['status' => 'rejected', 'decided_on' => '2026-08-01', 'decision_notes' => 'خارج شروط العقد'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $second->fresh()->status);

        $this->get(route('projects.show', $project->id))->assertInertia(fn (AssertableInertia $page) => $page->has('claims', 2)->has('variations.0.items', 2));
        // The project manager records claims but does not enter the client's decision.
        $this->actingAs($this->userWithRole($this->company, 'project_manager'));
        $this->post(route('projects.claims.store', $project->id), ['date' => '2026-08-02', 'title' => 'أعمال إضافية', 'amount' => 1000])->assertSessionHasNoErrors();
        $third = ProjectClaim::orderByDesc('id')->first();
        $this->post(route('projects.claims.decide', [$project->id, $third->id]), ['status' => 'accepted', 'decided_on' => '2026-08-03'])->assertForbidden();
    }

    public function test_the_programme_gives_planned_against_actual_progress_month_by_month(): void
    {
        $this->company->update(['trial_ends_at' => '2027-01-01']);   // the test moves the clock past the trial
        $project = $this->project();   // contract 100,000 — estimated cost 75,000
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $wip = app(ProjectWip::class);
        $stages = [
            ['name' => 'الأساسات', 'planned_start' => '2026-06-01', 'planned_end' => '2026-06-30', 'weight' => 40, 'actual_start' => '2026-06-01', 'actual_end' => '2026-07-05', 'progress_percent' => 60],
            ['name' => 'الهيكل', 'planned_start' => '2026-07-01', 'planned_end' => '2026-08-31', 'weight' => 60, 'progress_percent' => 20],
        ];

        try {
            Carbon::setTestNow('2026-06-20 10:00:00');
            $wip->updateProgress($project, [['boq_item_id' => $a1->id, 'executed_quantity' => 40]]);    // 20% by late June
            Carbon::setTestNow('2026-07-20 10:00:00');
            $wip->updateProgress($project, [['boq_item_id' => $a1->id, 'executed_quantity' => 80]]);    // 40% by late July
            $this->service()->recordCost($project, ['date' => '2026-06-15', 'category' => 'labour', 'description' => 'أجور', 'amount' => 15000, 'paid_from' => 'accrued']);
            Carbon::setTestNow('2026-08-15 10:00:00');

            $this->put(route('projects.schedule.update', $project->id), ['milestones' => [['name' => 'خطأ', 'planned_start' => '2026-07-01', 'planned_end' => '2026-06-01']]])->assertSessionHasErrors('milestones');
            $this->put(route('projects.schedule.update', $project->id), ['milestones' => $stages])->assertSessionHasNoErrors();
            $this->assertSame(2, ProjectMilestone::count());
            $this->assertSame(100.0, (float) ProjectMilestone::where('name', 'الأساسات')->value('progress_percent'));   // it has its actual end

            $overview = app(ProjectSchedule::class)->overview($project->fresh());
            $this->assertSame(['boq', 84.52, 40.0, 0.47, 2.0, 0], [$overview['basis'], $overview['planned_percent'], $overview['actual_percent'], $overview['spi'], $overview['cpi'], $overview['delayed']]);
            $this->assertSame([
                ['month' => '2026-06', 'planned' => 40.0, 'actual' => 20.0, 'cost' => 15000.0],
                ['month' => '2026-07', 'planned' => 70.0, 'actual' => 40.0, 'cost' => 15000.0],
                ['month' => '2026-08', 'planned' => 100.0, 'actual' => 40.0, 'cost' => 15000.0],
            ], $overview['points']);

            // Saving again keeps the stages by id, takes a new one and drops the one left out; a late stage is counted.
            $ids = ProjectMilestone::orderBy('sort')->pluck('id')->all();
            $this->put(route('projects.schedule.update', $project->id), ['milestones' => [
                ['id' => $ids[1]] + $stages[1] + ['actual_start' => '2026-07-10'],
                ['name' => 'التشطيبات', 'planned_start' => '2026-07-01', 'planned_end' => '2026-08-01', 'weight' => 20],
            ]])->assertSessionHasNoErrors();
            $this->assertSame([$ids[1]], ProjectMilestone::whereIn('id', $ids)->pluck('id')->all());
            $this->assertSame(1, app(ProjectSchedule::class)->overview($project->fresh())['delayed']);

            $this->get(route('projects.show', $project->id))->assertInertia(fn (AssertableInertia $page) => $page->where('sections.schedule', true)
                ->loadDeferredProps('tabs', fn (AssertableInertia $tabs) => $tabs->has('schedule.milestones', 2)->has('schedule.points', 2)));
            // Without the BOQ permission the programme is neither sent nor saved.
            $this->actingAs($this->userWithRole($this->company, 'equipment_manager'));
            $this->get(route('projects.show', $project->id))->assertInertia(fn (AssertableInertia $page) => $page->where('sections.schedule', false)
                ->loadDeferredProps('tabs', fn (AssertableInertia $tabs) => $tabs->where('schedule', null)));
            $this->put(route('projects.schedule.update', $project->id), ['milestones' => []])->assertForbidden();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_the_cash_flow_gives_what_was_received_and_paid_and_what_is_expected_month_by_month(): void
    {
        // Contract 100,000 (cost 75,000), advance 10%, retention 5%; today is 15 June and the works end on 31 August.
        $project = $this->project(['start_date' => '2026-06-01', 'end_date' => '2026-08-31']);
        $a1 = $project->boqItems()->where('code', 'A.1')->first();

        $this->service()->receiveAdvance($project, ['date' => '2026-06-05', 'amount' => 10000]);          // 11,500 in with VAT
        $billing = $this->service()->draftBilling($project->fresh(), ['billing_date' => '2026-06-10'], [['boq_item_id' => $a1->id, 'current_quantity' => 40]]);
        $invoice = $this->service()->approveBilling($billing);                                            // 20,000: net payable 19,700
        $this->assertSame(19700.0, (float) $invoice->fresh()->remaining_amount);
        $this->post(route('sales.payments.store'), ['customer_id' => $this->customer->id, 'invoice_id' => $invoice->id, 'payment_date' => '2026-06-12', 'amount' => 9700, 'payment_method' => 'bank_transfer'])->assertSessionHasNoErrors();
        $this->assertSame(10000.0, (float) $invoice->fresh()->remaining_amount);
        $this->service()->recordCost($project->fresh(), ['date' => '2026-06-11', 'category' => 'labour', 'description' => 'أجور', 'amount' => 15000, 'paid_from' => 'cash']);
        $subcontract = $this->subcontract($project->fresh());                                             // 30,000, retention 10%
        $this->service()->certify($subcontract, ['date' => '2026-06-12', 'cumulative_value' => 5000]);
        $bill = PurchaseInvoice::where('project_id', $project->id)->firstOrFail();
        $owed = (float) $bill->remaining_amount;
        $this->post(route('purchases.payments.store'), ['supplier_id' => $bill->supplier_id, 'purchase_invoice_id' => $bill->id, 'amount' => 2000, 'payment_date' => '2026-06-13', 'payment_method' => 'bank_transfer'])->assertSessionHasNoErrors();

        $flow = app(ProjectCashFlow::class)->overview($project->fresh());
        $month = fn (string $key) => collect($flow['months'])->firstWhere('month', $key);
        $source = fn (string $key) => collect($flow['sources'])->firstWhere('key', $key);
        $this->assertSame(['2026-06', '2026-07', '2026-08', '2026-09'], array_column($flow['months'], 'month'));

        // So far: 11,500 + 9,700 in; 15,000 + 2,000 out.
        $this->assertSame([21200.0, 17000.0, 4200.0], [$flow['totals']['received'], $flow['totals']['paid'], $flow['totals']['position']]);
        $this->assertSame([11500.0, 9700.0, 15000.0, 2000.0], [$source('advances')['actual'], $source('collections')['actual'], $source('direct_costs')['actual'], $source('supplier_payments')['actual']]);
        // Expected now: the rest of the invoice (overdue, so this month) and the rest of the subcontractor's bill.
        $this->assertSame([10000.0, round($owed - 2000, 2)], [$source('receivables')['forecast'], $source('payables')['forecast']]);
        // The 80,000 still to bill falls evenly on the three months left: each third brings (26,666.67 − 2,666.67 advance) × 1.15 − 1,333.33 retention, a month later.
        $this->assertEqualsWithDelta(78800.0, $source('unbilled')['forecast'], 0.02);
        $this->assertEqualsWithDelta(26266.67, $month('2026-09')['in_forecast'], 0.02);
        $this->assertSame(0.0, $month('2026-09')['out_forecast']);
        // Retention: the 1,000 held and the 4,000 to come, back at the end of the works; the subcontractor's 500 goes out then.
        $this->assertEqualsWithDelta(5000.0, $source('retention')['forecast'], 0.02);
        $this->assertSame(500.0, $source('sub_retention')['forecast']);
        $this->assertEqualsWithDelta(26266.67 + 5000, $month('2026-08')['in_forecast'], 0.02);
        // Cost to come: 75,000 at completion less the 20,000 booked, a third a month.
        $this->assertEqualsWithDelta(55000.0, $source('cost_to_come')['forecast'], 0.02);
        $this->assertEqualsWithDelta(18333.33 + 500, $month('2026-08')['out_forecast'], 0.02);
        // Everything the client will have paid is the contract with its VAT.
        $this->assertEqualsWithDelta(115000.0, $flow['totals']['received'] + $flow['totals']['expected_in'], 0.02);
        $june = 21200 - 17000 + 10000 - ($owed - 2000) - 18333.33;
        $this->assertEqualsWithDelta($june, $month('2026-06')['balance'], 0.02);
        $this->assertTrue($month('2026-07')['future'] && ! $month('2026-06')['future']);
        $this->assertEqualsWithDelta($flow['totals']['final'], $month('2026-09')['balance'], 0.02);
        if ($june < 0) {
            $this->assertSame('2026-06', $flow['totals']['peak_month']);
            $this->assertEqualsWithDelta(-$june, $flow['totals']['peak_need'], 0.02);
        }

        // A cancelled payment is no longer cash received.
        $payment = CustomerPayment::firstOrFail();
        PaymentAllocation::where('customer_payment_id', $payment->id)->delete();
        $this->assertSame(11500.0, app(ProjectCashFlow::class)->overview($project->fresh())['totals']['received']);

        // The collection period is the project's own, else the customer's payment terms, else 30 days.
        $this->customer->update(['payment_terms_days' => 45]);
        $this->assertSame(45, app(ProjectCashFlow::class)->overview($project->fresh())['collection_days']);
        $project->update(['collection_days' => 90]);
        $late = app(ProjectCashFlow::class)->overview($project->fresh());
        $this->assertSame(90, $late['collection_days']);
        $this->assertSame('2026-11', collect($late['months'])->last()['month']);   // August's billing is collected at the end of November
        $project->update(['collection_days' => null]);
        $this->customer->update(['payment_terms_days' => null]);

        $this->get(route('projects.show', $project->id))->assertInertia(fn (AssertableInertia $page) => $page->where('sections.cashflow', true)
            ->loadDeferredProps('tabs', fn (AssertableInertia $tabs) => $tabs->has('cashflow.months', 4)->has('cashflow.sources')->where('cashflow.collection_days', 30)));
        // Whoever does not see the billing and the cost gets no cash figures.
        $this->actingAs($this->userWithRole($this->company, 'equipment_manager'));
        $this->get(route('projects.show', $project->id))->assertInertia(fn (AssertableInertia $page) => $page->where('sections.cashflow', false)
            ->loadDeferredProps('tabs', fn (AssertableInertia $tabs) => $tabs->where('cashflow', null)));
    }

    public function test_the_contracting_reports_cover_all_projects_and_export(): void
    {
        $project = $this->project(['start_date' => '2026-06-01', 'end_date' => '2026-08-31']);   // contract 100,000, cost 75,000
        $idle = $this->project(['name' => 'مشروع لم يبدأ']);
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $this->service()->receiveAdvance($project, ['date' => '2026-06-05', 'amount' => 10000]);
        $this->service()->approveBilling($this->service()->draftBilling($project->fresh(), ['billing_date' => '2026-06-10'], [['boq_item_id' => $a1->id, 'current_quantity' => 40]]));
        $this->service()->recordCost($project->fresh(), ['date' => '2026-06-11', 'category' => 'labour', 'description' => 'أجور', 'amount' => 15000, 'paid_from' => 'cash']);
        $this->service()->certify($this->subcontract($project->fresh()), ['date' => '2026-06-12', 'cumulative_value' => 5000]);
        $this->variation($project->fresh(), 5000);
        $this->post(route('projects.claims.store', $project->id), ['date' => '2026-06-14', 'title' => 'تأخر تسليم الموقع', 'amount' => 20000, 'time_days' => 15])->assertSessionHasNoErrors();
        $this->put(route('projects.schedule.update', $project->id), ['milestones' => [['name' => 'الهيكل', 'planned_start' => '2026-06-01', 'planned_end' => '2026-08-31', 'weight' => 1]]])->assertSessionHasNoErrors();

        $reports = app(ProjectReports::class);
        $run = fn (string $type, array $filters = []) => $reports->run($type, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'), $filters);
        $row = fn (array $report) => collect($report['rows'])->firstWhere('id', $project->id);

        // Both projects are listed; the figures are those of the project's own page.
        $portfolio = $run('portfolio');
        $this->assertCount(2, $portfolio['rows']);
        $summary = app(ProjectReport::class)->summary($project->fresh());
        $mine = $row($portfolio);
        $this->assertSame([100000.0, 20000.0, 20.0, $summary['revenue'], $summary['actual_cost'], $summary['gross_profit']], [$mine['contract'], $mine['billed'], $mine['progress'], $mine['revenue'], $mine['cost'], $mine['profit']]);
        $this->assertSame([75000.0, 25000.0, 75000.0, 25000.0], [$mine['budget'], $mine['commitments'], $mine['forecast'], $mine['expected_profit']]);
        $this->assertSame(200000.0, $portfolio['totals']['contract']);
        $this->assertCount(1, $run('portfolio', ['project_id' => $idle->id])['rows']);
        $this->assertCount(0, $run('portfolio', ['status' => 'closed'])['rows']);

        $billing = $row($run('billings'));
        $this->assertSame([20000.0, 2000.0, 1000.0, 19700.0, 19700.0], [$billing['value'], $billing['advance_recovery'], $billing['retention'], $billing['net'], $billing['outstanding']]);
        $this->assertCount(0, $reports->run('billings', Carbon::parse('2026-07-01'), Carbon::parse('2026-07-31'))['rows']);
        $costs = $row($run('costs'));
        $this->assertSame([15000.0, 5000.0, 20000.0], [$costs['labour'], $costs['subcontract'], $costs['total']]);
        $sub = $row($run('subcontracts'));
        $this->assertSame([30000.0, 5000.0, 25000.0, 500.0], [$sub['value'], $sub['certified'], $sub['remaining'], $sub['retention']]);
        $retention = $run('retention');
        $this->assertCount(1, $retention['rows']);   // the idle project holds nothing
        $this->assertSame([1000.0, 1000.0, 8000.0], [$retention['rows'][0]['held'], $retention['rows'][0]['balance'], $retention['rows'][0]['advance_open']]);
        $this->assertSame(5000.0, $row($run('variations'))['amount']);
        $this->assertSame([20000.0, 15], [$row($run('claims'))['amount'], $row($run('claims'))['days']]);
        $progress = $run('progress');
        $this->assertCount(1, $progress['rows']);    // only projects with a programme
        $this->assertSame('2026-08-31', $progress['rows'][0]['end']);
        $cash = $row($run('cashflow'));
        $this->assertSame([11500.0, 15000.0, -3500.0], [$cash['received'], $cash['paid'], $cash['position']]);

        // The page, and every report as Excel and PDF with a closing totals row.
        foreach (array_keys(ProjectReports::TYPES) as $type) {
            $this->get(route('projects.reports.index', ['type' => $type, 'from' => '2026-06-01', 'to' => '2026-06-30']))
                ->assertInertia(fn (AssertableInertia $page) => $page->component('Projects/Reports/Index')->where('type', $type)->has('report.rows')->has('columns')->has('types', 9));
            $query = ['report' => "projects-{$type}", 'from' => '2026-06-01', 'to' => '2026-06-30'];
            $this->assertSame(200, $this->get(route('reports.export', $query + ['format' => 'xlsx']))->getStatusCode(), "xlsx of {$type}");
            $this->assertStringStartsWith('%PDF', $this->get(route('reports.export', $query + ['format' => 'pdf']))->getContent(), "pdf of {$type}");
        }
        $table = app(ReportCatalog::class)->build('projects-portfolio', request()->duplicate([]));
        $this->assertSame(['الإجمالي', 200000.0], [collect($table['rows'])->last()['code'], collect($table['rows'])->last()['contract']]);
        $this->get(route('projects.reports.index', ['type' => 'nothing']))->assertSessionHasErrors('type');

        // The reports need their own permission: the project manager has it, the equipment manager does not.
        $this->actingAs($this->userWithRole($this->company, 'project_manager'));
        $this->get(route('projects.reports.index'))->assertOk();
        $this->actingAs($this->userWithRole($this->company, 'equipment_manager'));
        $this->get(route('projects.reports.index'))->assertForbidden();
        $this->get(route('reports.export', ['report' => 'projects-portfolio', 'format' => 'xlsx']))->assertForbidden();
    }

    public function test_the_project_file_takes_documents_by_folder_and_so_do_its_own_documents(): void
    {
        Storage::fake('local');
        $pdf = fn (string $name) => UploadedFile::fake()->create($name, 50, 'application/pdf');
        $project = $this->project();
        $other = $this->project(['name' => 'مشروع آخر']);
        $url = route('attachments.store', ['kind' => 'project', 'id' => $project->id]);

        $this->post($url, ['file' => $pdf('عقد.pdf'), 'category' => 'contract'])->assertCreated();
        $this->post($url, ['file' => $pdf('مخطط.pdf'), 'category' => 'drawings'])->assertCreated();
        $this->post($url, ['file' => $pdf('متفرقات.pdf')])->assertCreated();
        $this->postJson($url, ['file' => $pdf('x.pdf'), 'category' => 'nonsense'])->assertStatus(422);
        $list = $this->get(route('attachments.index', ['kind' => 'project', 'id' => $project->id]))->assertOk()->json('data');
        $this->assertEquals(['contract' => 'عقد.pdf', 'drawings' => 'مخطط.pdf', '' => 'متفرقات.pdf'], collect($list)->mapWithKeys(fn ($a) => [(string) $a['category'] => $a['original_name']])->all());
        $this->get(route('attachments.index', ['kind' => 'project', 'id' => $other->id]))->assertOk()->assertJsonCount(0, 'data');

        // A billing, a subcontract, a variation and a claim each keep their own files; folders are for the project file only.
        $billing = $this->service()->draftBilling($project->fresh(), ['billing_date' => '2026-06-10'], [['boq_item_id' => $project->boqItems()->where('code', 'A.1')->first()->id, 'current_quantity' => 10]]);
        $subcontract = $this->subcontract($project->fresh());
        $variation = $this->variation($project->fresh());
        $this->post(route('projects.claims.store', $project->id), ['date' => '2026-06-14', 'title' => 'تأخر', 'amount' => 1000])->assertSessionHasNoErrors();
        $claim = ProjectClaim::firstOrFail();
        foreach (['project-billing' => $billing->id, 'subcontract' => $subcontract->id, 'project-variation' => $variation->id, 'project-claim' => $claim->id] as $kind => $id) {
            $this->post(route('attachments.store', ['kind' => $kind, 'id' => $id]), ['file' => $pdf("{$kind}.pdf")])->assertCreated();
            $this->get(route('attachments.index', ['kind' => $kind, 'id' => $id]))->assertOk()->assertJsonCount(1, 'data');
            $this->postJson(route('attachments.store', ['kind' => $kind, 'id' => $id]), ['file' => $pdf('y.pdf'), 'category' => 'contract'])->assertStatus(422);
        }
        $this->assertSame(7, Attachment::count());
        $file = Attachment::where('original_name', 'subcontract.pdf')->firstOrFail();
        $this->get(route('attachments.download', $file))->assertOk();

        // The project manager files documents; without the subcontracts permission a subcontract's files stay closed.
        $this->actingAs($this->userWithRole($this->company, 'project_manager'));
        $this->post($url, ['file' => $pdf('محضر.pdf'), 'category' => 'handover'])->assertCreated();
        $this->actingAs($this->userWithRole($this->company, 'equipment_manager'));
        $this->get(route('attachments.download', $file))->assertForbidden();
        $this->postJson(route('attachments.store', ['kind' => 'subcontract', 'id' => $subcontract->id]), ['file' => $pdf('z.pdf')])->assertForbidden();
    }

    public function test_a_letter_of_guarantee_posts_its_margin_commission_extension_release_and_liquidation(): void
    {
        $project = $this->project();
        $map = app(AccountMap::class);
        $bank = BankAccount::create(['name' => 'الراجحي', 'type' => 'bank', 'currency' => 'SAR', 'opening_balance' => 0, 'current_balance' => 0, 'account_id' => $map->id('default_bank'), 'is_active' => true]);
        $sum = fn ($q) => round((float) $q->whereHas('journalEntry', fn ($e) => $e->whereIn('status', ['posted', 'reversed']))->selectRaw('COALESCE(SUM(debit - credit), 0) as v')->value('v'), 2);
        $balance = fn (string $role) => $sum(JournalEntryLine::where('account_id', $map->id($role)));
        $letter = fn (string $number) => LetterOfGuarantee::where('number', $number)->firstOrFail();
        $data = ['project_id' => $project->id, 'type' => 'performance', 'bank_name' => 'الراجحي', 'beneficiary' => 'وزارة', 'amount' => 10000, 'issue_date' => '2026-06-01', 'expiry_date' => '2026-12-31'];
        $costBefore = app(ProjectReport::class)->actualCost($project);

        // Issue: 2,000 margin blocked and 150 commission, both out of the bank; the commission is a cost of the project.
        $this->post(route('projects.guarantees.store'), $data + ['number' => 'LG-A', 'cash_margin' => 2000, 'commission' => 150, 'bank_account_id' => $bank->id])->assertSessionHasNoErrors();
        $this->assertSame([2000.0, 150.0, -2150.0], [$balance('guarantee_margins'), $balance('bank_charges'), $balance('default_bank')]);
        $this->assertSame([2000.0, 150.0, 'active'], [(float) $letter('LG-A')->margin_held, (float) $letter('LG-A')->commission_total, $letter('LG-A')->status]);
        $this->assertSame($costBefore + 150, app(ProjectReport::class)->actualCost($project));
        // A commission needs the bank it was taken from; a margin cannot pass the amount.
        $this->post(route('projects.guarantees.store'), $data + ['number' => 'LG-X', 'commission' => 100])->assertSessionHasErrors('bank_account_id');
        $this->post(route('projects.guarantees.store'), $data + ['number' => 'LG-X', 'cash_margin' => 20000])->assertSessionHasErrors('cash_margin');

        // What is posted is not changed through the form, nor is the status.
        $edit = fn (array $over) => $this->put(route('projects.guarantees.update', $letter('LG-A')->id), $over + $data + ['number' => 'LG-A', 'cash_margin' => 2000, 'bank_account_id' => $bank->id, 'status' => 'active']);
        $edit(['cash_margin' => 500])->assertSessionHasErrors('cash_margin');
        $edit(['status' => 'released'])->assertSessionHasErrors('status');
        $edit(['beneficiary' => 'وزارة النقل'])->assertSessionHasNoErrors();
        $this->assertSame('وزارة النقل', $letter('LG-A')->beneficiary);

        // Extension: a later date and its commission.
        $this->post(route('projects.guarantees.extend', $letter('LG-A')->id), ['date' => '2026-12-01', 'expiry_date' => '2026-11-30'])->assertSessionHasErrors('expiry_date');
        $this->post(route('projects.guarantees.extend', $letter('LG-A')->id), ['date' => '2026-06-14', 'expiry_date' => '2027-06-30', 'commission' => 75])->assertSessionHasNoErrors();
        $this->assertSame(['2027-06-30', '2026-12-31', 225.0], [$letter('LG-A')->expiry_date->toDateString(), $letter('LG-A')->original_expiry_date->toDateString(), (float) $letter('LG-A')->commission_total]);
        $this->assertSame(225.0, $balance('bank_charges'));

        // Release: the margin returns to the bank.
        $this->post(route('projects.guarantees.release', $letter('LG-A')->id), ['date' => '2026-06-15'])->assertSessionHasNoErrors();
        $this->assertSame([0.0, -225.0, 'released', 0.0], [$balance('guarantee_margins'), $balance('default_bank'), $letter('LG-A')->status, (float) $letter('LG-A')->margin_held]);
        $this->post(route('projects.guarantees.release', $letter('LG-A')->id), ['date' => '2026-06-15'])->assertSessionHasErrors('status');
        $this->post(route('projects.guarantees.extend', $letter('LG-A')->id), ['date' => '2026-06-15', 'expiry_date' => '2028-01-01'])->assertSessionHasErrors('expiry_date');
        $this->assertSame(['issue', 'extension', 'release'], $letter('LG-A')->events()->orderBy('id')->pluck('kind')->all());

        // Liquidation: the client calls 10,000 — 3,000 of margin is used, 7,000 leaves the bank, and the project bears it.
        $this->post(route('projects.guarantees.store'), $data + ['number' => 'LG-B', 'cash_margin' => 3000, 'bank_account_id' => $bank->id])->assertSessionHasNoErrors();
        $costs = $balance('project_costs');
        $this->post(route('projects.guarantees.liquidate', $letter('LG-B')->id), ['date' => '2026-06-15', 'amount' => 20000])->assertSessionHasErrors('amount');
        $this->post(route('projects.guarantees.liquidate', $letter('LG-B')->id), ['date' => '2026-06-15'])->assertSessionHasNoErrors();
        $this->assertSame([0.0, $costs + 10000, -225.0 - 10000, 'liquidated'], [$balance('guarantee_margins'), $balance('project_costs'), $balance('default_bank'), $letter('LG-B')->status]);

        // A letter recorded without a bank is a register entry: nothing is posted, and its status is still set by hand.
        $entries = JournalEntry::count();
        $this->post(route('projects.guarantees.store'), $data + ['number' => 'LG-C', 'cash_margin' => 1000])->assertSessionHasNoErrors();
        $this->put(route('projects.guarantees.update', $letter('LG-C')->id), $data + ['number' => 'LG-C', 'cash_margin' => 1000, 'status' => 'released'])->assertSessionHasNoErrors();
        $this->assertSame(['released', $entries], [$letter('LG-C')->status, JournalEntry::count()]);

        $this->get(route('projects.guarantees.index'))->assertInertia(fn (AssertableInertia $page) => $page->has('guarantees.data', 3)->has('bankAccounts', 1)->has('guarantees.data.0.events'));
        // The project manager sees the letters but does not act on them.
        $this->actingAs($this->userWithRole($this->company, 'project_manager'));
        $this->post(route('projects.guarantees.release', $letter('LG-C')->id), ['date' => '2026-06-15'])->assertForbidden();
    }

    public function test_a_site_material_request_is_approved_issued_from_stock_and_its_shortfall_goes_to_purchasing(): void
    {
        $warehouse = Warehouse::firstOrCreate(['code' => 'W-MR'], ['name_ar' => 'مستودع المشروع', 'is_main' => true, 'is_active' => true]);
        $project = $this->project(['warehouse_id' => $warehouse->id]);
        $a1 = $project->boqItems()->where('code', 'A.1')->first();
        $stock = app(StockService::class);
        $cement = Product::create(['name_ar' => 'أسمنت', 'sku' => 'MR-C', 'selling_price' => 20, 'purchase_price' => 15, 'track_inventory' => true, 'is_active' => true]);
        $steel = Product::create(['name_ar' => 'حديد', 'sku' => 'MR-S', 'selling_price' => 3000, 'purchase_price' => 2500, 'track_inventory' => true, 'is_active' => true]);
        $stock->receive(['product_id' => $cement->id, 'warehouse_id' => $warehouse->id, 'quantity' => 60, 'unit_cost' => 15, 'type' => 'opening']);
        $owner = auth()->user();
        $manager = $this->userWithRole($this->company, 'project_manager');

        // The project manager asks for 100 cement and 5 steel; the same material twice is one line.
        $this->actingAs($manager);
        $this->post(route('projects.material-requests.store', $project->id), ['date' => '2026-06-15', 'required_date' => '2026-06-20', 'lines' => []])->assertSessionHasErrors('lines');
        $this->post(route('projects.material-requests.store', $project->id), ['date' => '2026-06-15', 'required_date' => '2026-06-20', 'lines' => [
            ['product_id' => $cement->id, 'quantity' => 70, 'boq_item_id' => $a1->id], ['product_id' => $cement->id, 'quantity' => 30, 'boq_item_id' => $a1->id], ['product_id' => $steel->id, 'quantity' => 5],
        ]])->assertSessionHasNoErrors();
        $request = ProjectMaterialRequest::with('items')->firstOrFail();
        $this->assertStringStartsWith($project->code.'-MR-', $request->number);
        $this->assertSame(['pending', 2, 100.0], [$request->status, $request->items->count(), (float) $request->items->firstWhere('product_id', $cement->id)->quantity]);
        $cementLine = $request->items->firstWhere('product_id', $cement->id);
        $steelLine = $request->items->firstWhere('product_id', $steel->id);
        $issue = fn (array $lines) => $this->post(route('projects.material-requests.issue', [$project->id, $request->id]), ['date' => '2026-06-16', 'lines' => $lines]);

        // Nothing is issued before approval, and he does not approve his own request.
        $issue([['item_id' => $cementLine->id, 'quantity' => 10]])->assertSessionHasErrors('request');
        $this->post(route('projects.material-requests.decide', [$project->id, $request->id]), ['decision' => 'approve'])->assertSessionHasErrors('request');
        $this->actingAs($owner);
        $this->post(route('projects.material-requests.decide', [$project->id, $request->id]), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(['approved', $owner->id], [$request->fresh()->status, (int) $request->fresh()->approved_by]);

        // The warehouse holds 60 cement: they go out as a material issue charged to the project and its BOQ line.
        $issue([['item_id' => $cementLine->id, 'quantity' => 120]])->assertSessionHasErrors('lines');
        $issue([['item_id' => $cementLine->id, 'quantity' => 60], ['item_id' => $steelLine->id, 'quantity' => 0]])->assertSessionHasNoErrors();
        $this->assertSame([0.0, 60.0, 'approved'], [$stock->onHand($cement->id, $warehouse->id), (float) $cementLine->fresh()->issued_quantity, $request->fresh()->status]);
        $cost = ProjectCost::where('project_id', $project->id)->where('source', 'material_issue')->firstOrFail();
        $this->assertSame([900.0, $request->number, $a1->id], [(float) $cost->amount, $cost->reference, (int) $cost->boq_item_id]);

        // The shortfall (40 cement, 5 steel) becomes one purchase request for the project; a second click finds nothing left.
        $this->post(route('projects.material-requests.purchase', [$project->id, $request->id]))->assertSessionHasNoErrors();
        $purchase = PurchaseRequest::with('items')->firstOrFail();
        $this->assertSame([$project->id, 2, 40.0, 5.0], [(int) $purchase->project_id, $purchase->items->count(), (float) $purchase->items->firstWhere('product_id', $cement->id)->quantity, (float) $purchase->items->firstWhere('product_id', $steel->id)->quantity]);
        $this->assertSame([$purchase->id, 40.0], [(int) $request->fresh()->purchase_request_id, (float) $cementLine->fresh()->ordered_quantity]);
        $this->post(route('projects.material-requests.purchase', [$project->id, $request->id]))->assertSessionHasErrors('request');
        // The order raised from that purchase request follows the project (it then counts in its commitments).
        $supplier = Supplier::create(['name' => 'مورد مواد', 'status' => 'active']);
        $order = app(PurchaseCycleService::class)->createOrder(['supplier_id' => $supplier->id, 'order_date' => '2026-06-17', 'purchase_request_id' => $purchase->id],
            [['product_id' => $steel->id, 'item_name' => 'حديد', 'quantity' => 5, 'unit_price' => 2500]]);
        $this->assertSame($project->id, (int) $order->project_id);

        // The goods arrive: the rest is issued and the request is fulfilled.
        $stock->receive(['product_id' => $cement->id, 'warehouse_id' => $warehouse->id, 'quantity' => 40, 'unit_cost' => 15, 'type' => 'opening']);
        $stock->receive(['product_id' => $steel->id, 'warehouse_id' => $warehouse->id, 'quantity' => 5, 'unit_cost' => 2500, 'type' => 'opening']);
        $this->get(route('projects.show', $project->id))->assertInertia(fn (AssertableInertia $page) => $page->where('sections.materials', true)
            ->loadDeferredProps('tabs', fn (AssertableInertia $tabs) => $tabs->has('materialRequests', 1)->has('materialRequests.0.items', 2)->where('materialRequests.0.purchase_request.id', $purchase->id)));
        $issue([['item_id' => $cementLine->id, 'quantity' => 40], ['item_id' => $steelLine->id, 'quantity' => 5]])->assertSessionHasNoErrors();
        $this->assertSame('fulfilled', $request->fresh()->status);
        $this->post(route('projects.material-requests.close', [$project->id, $request->id]))->assertSessionHasErrors('request');

        // A rejection needs its reason; a request of another project is not reached through this one.
        $second = app(ProjectMaterialRequests::class)->record($project->fresh(), ['date' => '2026-06-18', 'lines' => [['product_id' => $steel->id, 'quantity' => 1]]]);
        $this->actingAs($manager);   // the owner raised it, the manager decides
        $this->post(route('projects.material-requests.decide', [$project->id, $second->id]), ['decision' => 'reject'])->assertSessionHasErrors('reason');
        $this->post(route('projects.material-requests.decide', [$project->id, $second->id]), ['decision' => 'reject', 'reason' => 'متوفر في موقع آخر'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $second->fresh()->status);
        $other = $this->project(['name' => 'مشروع آخر']);
        $this->post(route('projects.material-requests.close', [$other->id, $second->id]))->assertNotFound();
        // Without the permission the tab is not sent and nothing is raised.
        $this->actingAs($this->userWithRole($this->company, 'equipment_manager'));
        $this->get(route('projects.show', $project->id))->assertInertia(fn (AssertableInertia $page) => $page->where('sections.materials', false)
            ->loadDeferredProps('tabs', fn (AssertableInertia $tabs) => $tabs->has('materialRequests', 0)));
        $this->post(route('projects.material-requests.store', $project->id), ['date' => '2026-06-18', 'lines' => [['product_id' => $steel->id, 'quantity' => 1]]])->assertForbidden();
    }

    public function test_an_empty_project_goes_to_the_recycle_bin_and_internal_and_joint_projects_behave(): void
    {
        // --- Deletion: only a project that carries nothing, and only with the permission.
        $project = $this->project();
        $costCenter = $project->cost_center_id;
        $busy = $this->project(['name' => 'مشروع عليه عقد باطن']);
        $this->subcontract($busy);
        $this->actingAs($this->userWithRole($this->company, 'project_manager'));
        $this->delete(route('projects.destroy', $project->id))->assertForbidden();
        $this->actingAs($this->owner);
        $this->delete(route('projects.destroy', $busy->id))->assertSessionHasErrors('document');
        $this->delete(route('projects.destroy', $project->id))->assertSessionHasNoErrors()->assertRedirect(route('projects.index'));
        $this->assertSoftDeleted('projects', ['id' => $project->id]);
        $this->assertFalse((bool) CostCenter::find($costCenter)->is_active);
        $this->get(route('projects.show', $project->id))->assertNotFound();
        $this->get(route('recycle-bin.index'))->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1)->where('rows.0.type', 'project')->where('rows.0.number', $project->code)->where('rows.0.party', 'وزارة'));
        // Restored as it was, then deleted again and erased with its BOQ and cost centre.
        $this->post(route('recycle-bin.restore', ['project', $project->id]))->assertSessionHasNoErrors();
        $this->assertTrue((bool) CostCenter::find($costCenter)->is_active);
        $this->get(route('projects.show', $project->id))->assertOk();
        $this->delete(route('projects.destroy', $project->id))->assertSessionHasNoErrors();
        Project::onlyTrashed()->whereKey($project->id)->update(['deleted_at' => now()->subDays(91)]);
        $this->assertSame(1, app(RecycleBin::class)->purgeExpired());
        $this->assertSame([0, 0, 0], [Project::withTrashed()->whereKey($project->id)->count(), ProjectBoqItem::where('project_id', $project->id)->count(), CostCenter::whereKey($costCenter)->count()]);

        // --- Internal project: no client, cost only.
        $this->post(route('projects.store'), ['name' => 'بلا عميل'])->assertSessionHasErrors('customer_id');
        $this->post(route('projects.store'), ['kind' => 'internal', 'name' => 'مبنى الإدارة', 'advance_percent' => 10, 'contract_value' => 5000,
            'boq' => [['code' => 'B.1', 'description' => 'هيكل', 'unit' => 'm3', 'quantity' => 10, 'unit_price' => 900, 'unit_cost' => 700]]])->assertSessionHasNoErrors();
        $internal = Project::where('name', 'مبنى الإدارة')->firstOrFail();
        $this->assertSame(['internal', null, 0.0, 0.0], [$internal->kind, $internal->customer_id, (float) $internal->contract_value, (float) $internal->advance_percent]);
        $refused = function (callable $act) {
            try {
                $act();
            } catch (ValidationException $e) {
                return array_key_first($e->errors());
            }

            return null;
        };
        $this->assertSame(['project', 'project', 'project', 'project'], [
            $refused(fn () => $this->service()->receiveAdvance($internal, ['amount' => 1000, 'date' => '2026-06-15'])),
            $refused(fn () => $this->service()->draftBilling($internal, ['date' => '2026-06-15'], [])),
            $refused(fn () => $this->service()->releaseRetention($internal, 100, '2026-06-15')),
            $refused(fn () => $this->variation($internal)),
        ]);
        // Its cost is recorded as on any project; nothing is earned, so the period-end adjustment skips it.
        $this->service()->recordCost($internal, ['date' => '2026-06-15', 'category' => 'labour', 'description' => 'أجور', 'amount' => 400, 'paid_from' => 'accrued']);
        $this->assertNull(app(ProjectWip::class)->post($internal, '2026-06-30'));
        $this->get(route('projects.show', $internal->id))->assertInertia(fn (AssertableInertia $page) => $page->where('sections.billings', false)->where('summary.kind', 'internal')
            ->where('summary.actual_cost', fn ($v) => (float) $v === 400.0)->where('project.customer', null));
        $this->get(route('projects.index'))->assertOk();
        // With a cost on it, it is no longer deletable.
        $this->delete(route('projects.destroy', $internal->id))->assertSessionHasErrors('document');

        // --- Joint venture: our share of the contract and of the profit.
        $joint = ['customer_id' => $this->customer->id, 'name' => 'مشروع مشترك', 'contract_value' => 200000, 'jv_share_percent' => 60];
        $this->post(route('projects.store'), $joint)->assertSessionHasErrors('jv_partner');
        $this->post(route('projects.store'), $joint + ['jv_partner' => 'شركة الشريك'])->assertSessionHasNoErrors();
        $jv = Project::where('name', 'مشروع مشترك')->firstOrFail();
        $summary = app(ProjectReport::class)->summary($jv);
        $this->assertSame([60.0, 'شركة الشريك', 120000.0, round($summary['forecast_profit'] * 0.6, 2)], [$summary['jv_share'], $summary['jv_partner'], $summary['our_contract'], $summary['our_forecast_profit']]);
        $row = collect(app(ProjectReports::class)->run('portfolio', now()->startOfYear(), now()->endOfYear(), [])['rows'])->firstWhere('id', $jv->id);
        $this->assertSame([60.0, round($row['expected_profit'] * 0.6, 2)], [$row['share'], $row['our_profit']]);
        // The share is edited with the project; back at 100% the partner is no longer needed.
        $edit = ['name' => $jv->name, 'status' => 'active', 'advance_percent' => 0, 'retention_percent' => 0];
        $this->put(route('projects.update', $jv->id), $edit + ['jv_share_percent' => 40, 'jv_partner' => ''])->assertSessionHasErrors('jv_partner');
        $this->put(route('projects.update', $jv->id), $edit + ['jv_share_percent' => 100, 'jv_partner' => ''])->assertSessionHasNoErrors();
        $this->assertSame(100.0, app(ProjectReport::class)->summary($jv->fresh())['jv_share']);
    }

    public function test_billings_and_subcontract_certificates_print_through_the_template_designer(): void
    {
        $project = $this->project();
        $item = $project->boqItems()->where('code', 'A.1')->first();
        $billing = $this->service()->draftBilling($project, ['billing_date' => '2026-06-30', 'period_from' => '2026-06-01', 'period_to' => '2026-06-30'], [['boq_item_id' => $item->id, 'current_quantity' => 10]]);
        $certificate = $this->service()->certify($this->subcontract($project), ['date' => '2026-06-20', 'cumulative_value' => 5000]);
        $data = app(TemplateData::class);

        // The billing: its own fields, columns and totals, built from the document.
        $built = $data->build($billing->fresh());
        $this->assertSame([$billing->number, $project->name, 'وزارة', '5,000.00', '0.00', '250.00'], [$built['fields']['doc.number'], $built['fields']['doc.project'], $built['fields']['party.name'],
            $built['fields']['totals.current'], $built['fields']['totals.advance_recovery'], $built['fields']['totals.retention']]);
        $this->assertSame(['A.1', '100', '500.00', '0', '10', '10', '5,000.00', '10%'], array_values(array_intersect_key($built['items'][0],
            array_flip(['code', 'contract_quantity', 'previous_quantity', 'current_quantity', 'cumulative_quantity', 'unit_price', 'total', 'percent']))));
        $this->assertNotSame('', $built['fields']['totals.words']);
        $sub = $data->build($certificate->fresh());
        $this->assertSame(['مقاول باطن', '5,000.00', '500.00', $certificate->number], [$sub['fields']['party.name'], $sub['fields']['totals.current'], $sub['fields']['totals.retention'], $sub['fields']['doc.number']]);

        // Both print as a PDF from the built-in design, and each is a kind the company can design.
        foreach (['billing' => $billing, 'sub_certificate' => $certificate] as $type => $document) {
            $this->assertStringStartsWith('%PDF', $this->get(route('documents.pdf', ['type' => $type, 'id' => $document->id]))->assertOk()->getContent(), $type);
            $this->post(route('templates.store'), ['name' => 'تصميم '.$type, 'mode' => 'freeform', 'template_type' => $type])->assertSessionHasNoErrors();
            $template = PrintTemplate::latest('id')->first();
            $this->assertSame($type, $template->template_type);
            $this->get(route('templates.designer', $template))->assertOk();
            $this->assertStringStartsWith('%PDF', $this->get(route('documents.pdf', ['type' => $type, 'id' => $document->id, 'template' => $template->id]))->assertOk()->getContent());
        }
        $catalogue = TemplateData::catalogue('billing');
        $this->assertContains('cumulative_quantity', array_column($catalogue['columns'], 'key'));
        $this->assertContains('totals.retention', collect($catalogue['groups'])->flatMap(fn ($g) => array_column($g['fields'], 'key'))->all());
        // The billing's own table columns survive the layout sanitizer.
        $layout = FreeformLayout::sanitize(FreeformPresets::for('billing'), $this->company->id);
        $table = collect($layout['elements'])->firstWhere('type', 'table');
        $this->assertSame(['code', 'description', 'unit', 'contract_quantity', 'unit_price', 'contract_total', 'previous_quantity', 'current_quantity', 'cumulative_quantity', 'previous_amount', 'total',
            'cumulative_amount', 'remaining_quantity', 'remaining_amount'], array_column($table['columns'], 'key'));

        // The form owners ask for: the whole bill of quantities across the page (billed this period or not), then a closing page.
        $this->assertSame(['A4', 297.0], [$layout['page']['size'], (float) $layout['page']['width']]);
        $this->assertSame(['A.1', 'A.2', ''], array_column($built['items'], 'code'));
        $this->assertSame(['0', '0.00', '20', '50,000.00'], [$built['items'][1]['current_quantity'], $built['items'][1]['total'], $built['items'][1]['remaining_quantity'], $built['items'][1]['remaining_amount']]);
        $this->assertSame(['الإجمالي العام', '100,000.00', '5,000.00', '95,000.00'], [$built['items'][2]['description'], $built['items'][2]['contract_total'], $built['items'][2]['total'], $built['items'][2]['remaining_amount']]);
        $this->assertSame(['أعمال العقد', 'إجمالي ملخص القوائم بدون ضريبة القيمة المضافة'], array_column($built['summary'], 'description'));
        // The next billing carries what the first one took, also for an item it does not bill.
        $this->service()->approveBilling($billing->fresh());
        $steel = $project->boqItems()->where('code', 'A.2')->first();
        $second = $this->service()->draftBilling($project->fresh(), ['billing_date' => '2026-07-31', 'period_from' => '2026-07-01', 'period_to' => '2026-07-31'], [['boq_item_id' => $steel->id, 'current_quantity' => 2]]);
        $next = $data->build($second->fresh());
        $this->assertSame(['10', '0', '10', '5,000.00', '0.00', '90'], array_values(array_intersect_key($next['items'][0], array_flip(['previous_quantity', 'current_quantity', 'cumulative_quantity', 'previous_amount', 'total', 'remaining_quantity']))));
        $this->assertSame(['2', '5,000.00', '10,000.00'], [$next['items'][1]['current_quantity'], $next['items'][1]['total'], $next['summary'][0]['cumulative_amount']]);
        // The closing page is one more page than the item pages.
        $company = Company::find($this->company->id);
        $this->assertCount(2, app(FreeformRenderer::class)->pages($layout, $next, $company));
        $this->assertStringStartsWith('%PDF', $this->get(route('documents.pdf', ['type' => 'billing', 'id' => $second->id]))->assertOk()->getContent());

        // Without the permission the certificate's PDF is refused.
        $this->actingAs($this->userWithRole($this->company, 'equipment_manager'));
        $this->get(route('documents.pdf', ['type' => 'sub_certificate', 'id' => $certificate->id]))->assertForbidden();
    }
}
