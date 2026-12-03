<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentBilling;
use App\Models\EquipmentRental;
use App\Models\EquipmentRentalContract;
use App\Models\Invoice;
use App\Models\Project;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** One contract for a group of equipment: a line per equipment with its own price, one invoice for the contract. */
class EquipmentContractTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Equipment $loader;

    protected Equipment $truck;

    protected Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 09:00:00');
        $this->withoutVite();
        $this->company = Company::factory()->create();
        app(AccountingSetupService::class)->provision($this->company);
        app(TenantManager::class)->setTenant($this->company);
        $this->actingAs($this->userWithRole($this->company));
        $this->loader = Equipment::create(['code' => 'LD-01', 'name' => 'شيول', 'meter_type' => 'hours', 'current_hours' => 100, 'status' => 'available']);
        $this->truck = Equipment::create(['code' => 'TR-01', 'name' => 'قلاب', 'meter_type' => 'km', 'current_km' => 5000, 'status' => 'available']);
        $this->customer = Customer::create(['name' => 'شركة البناء', 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    protected function payload(array $override = []): array
    {
        return $override + [
            'type' => 'customer', 'customer_id' => $this->customer->id, 'start_date' => '2026-06-01', 'site' => 'موقع الرياض',
            'lines' => [
                ['equipment_id' => $this->loader->id, 'billing_basis' => 'daily', 'rate' => 1000, 'tax_rate' => 15],
                ['equipment_id' => $this->truck->id, 'billing_basis' => 'daily', 'rate' => 500, 'tax_rate' => 15],
            ],
        ];
    }

    public function test_one_contract_holds_several_equipment_each_with_its_own_price(): void
    {
        $this->post(route('equipment.contracts.store'), $this->payload())->assertSessionHasNoErrors();

        $contract = EquipmentRentalContract::firstOrFail();
        $this->assertSame(2, $contract->lines()->count());
        $this->assertSame([1000.0, 500.0], $contract->lines()->orderBy('id')->pluck('rate')->map(fn ($r) => (float) $r)->all());
        $this->assertSame('rented', $this->loader->fresh()->status);
        $this->assertSame('rented', $this->truck->fresh()->status);
        $this->assertSame('موقع الرياض', $contract->lines()->first()->site);
        $this->get(route('equipment.contracts.show', $contract))->assertOk();
    }

    public function test_the_whole_contract_is_billed_on_one_invoice_once(): void
    {
        $this->post(route('equipment.contracts.store'), $this->payload());
        $contract = EquipmentRentalContract::firstOrFail();

        $preview = $this->getJson(route('equipment.contracts.preview', ['contract' => $contract, 'period_from' => '2026-06-01', 'period_to' => '2026-06-10']))->assertOk()->json();
        $this->assertSame(15000.0, (float) $preview['amount']);
        $this->assertSame(2250.0, (float) $preview['tax']);

        $this->post(route('equipment.contracts.bill', $contract), ['period_from' => '2026-06-01', 'period_to' => '2026-06-10'])->assertSessionHasNoErrors();

        $this->assertSame(1, Invoice::count());
        $invoice = Invoice::firstOrFail();
        $this->assertSame(15000.0, (float) $invoice->subtotal);
        $this->assertSame(2250.0, (float) $invoice->tax_amount);
        $this->assertSame(2, $invoice->items()->count());
        $this->assertSame(2, EquipmentBilling::where('invoice_id', $invoice->id)->count());
        $this->assertSame(2250.0, round((float) EquipmentBilling::where('invoice_id', $invoice->id)->sum('tax_amount'), 2));
        $this->assertSame(15000.0, round((float) Account::find(app(AccountMap::class)->id('rental_revenue'))->balance, 2));
        $this->assertSame(['2026-06-10', '2026-06-10'], $contract->lines()->orderBy('id')->get()->map(fn ($l) => $l->billed_until->toDateString())->all());

        // The same period is not billed twice; the next one continues from there.
        $this->post(route('equipment.contracts.bill', $contract), ['period_from' => '2026-06-05', 'period_to' => '2026-06-10']);
        $this->assertSame(1, Invoice::count());
        $this->post(route('equipment.contracts.bill', $contract), ['period_from' => '2026-06-11', 'period_to' => '2026-06-15'])->assertSessionHasNoErrors();
        $this->assertSame(2, Invoice::count());
    }

    public function test_a_line_with_its_own_dates_is_billed_only_for_them(): void
    {
        $payload = $this->payload();
        $payload['lines'][1]['start_date'] = '2026-06-06';
        $this->post(route('equipment.contracts.store'), $payload)->assertSessionHasNoErrors();
        $contract = EquipmentRentalContract::firstOrFail();

        $this->post(route('equipment.contracts.bill', $contract), ['period_from' => '2026-06-01', 'period_to' => '2026-06-10'])->assertSessionHasNoErrors();
        // 10 days of the loader (10,000) and 5 days of the truck (2,500).
        $this->assertSame(12500.0, (float) Invoice::firstOrFail()->subtotal);
    }

    public function test_internal_project_contract_charges_each_equipment_to_the_project(): void
    {
        $project = Project::create(['code' => 'P-1', 'name' => 'مشروع', 'status' => 'active', 'start_date' => '2026-06-01', 'customer_id' => $this->customer->id]);
        $payload = $this->payload(['type' => 'project', 'project_id' => $project->id, 'customer_id' => null]);
        $this->post(route('equipment.contracts.store'), $payload)->assertSessionHasNoErrors();
        $contract = EquipmentRentalContract::firstOrFail();

        $this->post(route('equipment.contracts.bill', $contract), ['period_from' => '2026-06-01', 'period_to' => '2026-06-10'])->assertSessionHasNoErrors();
        $this->assertSame(0, Invoice::count());
        $this->assertSame(2, EquipmentBilling::whereNotNull('project_cost_id')->count());
    }

    public function test_equipment_cannot_be_on_two_active_contracts_or_twice_on_one(): void
    {
        $this->post(route('equipment.contracts.store'), $this->payload())->assertSessionHasNoErrors();

        $this->post(route('equipment.contracts.store'), $this->payload(['lines' => [['equipment_id' => $this->loader->id, 'billing_basis' => 'daily', 'rate' => 900]]]))
            ->assertSessionHasErrors('lines.0.equipment_id');
        $this->assertSame(1, EquipmentRentalContract::count());

        $twice = ['lines' => [['equipment_id' => $this->loader->id, 'billing_basis' => 'daily', 'rate' => 1], ['equipment_id' => $this->loader->id, 'billing_basis' => 'daily', 'rate' => 2]]];
        $this->post(route('equipment.contracts.store'), $this->payload($twice))->assertSessionHasErrors();
    }

    public function test_equipment_can_be_added_to_a_contract_later_and_the_contract_closed(): void
    {
        $crane = Equipment::create(['code' => 'CR-01', 'name' => 'رافعة', 'meter_type' => 'hours', 'current_hours' => 0, 'status' => 'available']);
        $payload = $this->payload();
        $payload['lines'] = [$payload['lines'][0]];
        $this->post(route('equipment.contracts.store'), $payload)->assertSessionHasNoErrors();
        $contract = EquipmentRentalContract::firstOrFail();

        $this->post(route('equipment.contracts.lines.store', $contract), ['equipment_id' => $crane->id, 'billing_basis' => 'monthly', 'rate' => 20000, 'tax_rate' => 15, 'start_date' => '2026-06-05'])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, $contract->lines()->count());

        $this->post(route('equipment.contracts.close', $contract), ['end_date' => '2026-06-30']);
        $this->assertSame('closed', $contract->fresh()->status);
        $this->assertSame(0, $contract->lines()->where('status', 'active')->count());
        $this->assertSame('available', $this->loader->fresh()->status);
        $this->assertSame('available', $crane->fresh()->status);
        $this->post(route('equipment.contracts.lines.store', $contract), ['equipment_id' => $this->truck->id, 'billing_basis' => 'daily', 'rate' => 1])->assertSessionHasErrors('equipment_id');
    }

    public function test_billing_needs_the_bill_right_and_other_companies_cannot_see_a_contract(): void
    {
        $this->post(route('equipment.contracts.store'), $this->payload());
        $contract = EquipmentRentalContract::firstOrFail();

        $keeper = $this->userWithRole($this->company, 'warehouse_keeper');
        $this->actingAs($keeper)->post(route('equipment.contracts.bill', $contract), ['period_from' => '2026-06-01', 'period_to' => '2026-06-10'])->assertForbidden();

        $other = Company::factory()->create();
        app(TenantManager::class)->setTenant($other);
        app(AccountingSetupService::class)->provision($other);
        $this->actingAs($this->userWithRole($other));
        $this->get(route('equipment.contracts.show', $contract->id))->assertNotFound();
        $this->assertSame(0, EquipmentRental::count());
    }
}
