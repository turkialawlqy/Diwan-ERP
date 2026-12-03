<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentBilling;
use App\Models\Invoice;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\Documents\TemplateData;
use App\Services\Equipment\EquipmentReports;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Rent of a piece of equipment invoiced from the sales form: equipment already added, a period, a quantity and a price. */
class EquipmentInvoiceLineTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Equipment $loader;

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
        Warehouse::create(['name_ar' => 'رئيسي', 'code' => 'W1', 'is_main' => true, 'is_active' => true]);
        $this->loader = Equipment::create(['code' => 'LD-01', 'name' => 'شيول', 'meter_type' => 'hours', 'current_hours' => 0, 'daily_rate' => 1200, 'status' => 'available']);
        $this->customer = Customer::create(['name' => 'شركة البناء', 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    protected function balance(string $role): float
    {
        return round((float) Account::find(app(AccountMap::class)->id($role))->balance, 2);
    }

    protected function payload(array $items): array
    {
        return ['customer_id' => $this->customer->id, 'invoice_date' => '2026-06-01', 'payment_method' => 'credit', 'payment_status' => 'unpaid', 'items' => $items];
    }

    protected function rent(string $from, string $to, float $qty = 10, float $price = 1000, array $extra = []): array
    {
        return $extra + ['equipment_id' => $this->loader->id, 'period_from' => $from, 'period_to' => $to, 'billing_basis' => 'daily', 'item_name' => 'x', 'quantity' => $qty, 'unit_price' => $price, 'tax_rate' => 15];
    }

    public function test_a_rent_line_is_rental_revenue_and_records_the_billed_period(): void
    {
        $service = ['item_name' => 'خدمة نقل', 'quantity' => 1, 'unit_price' => 100, 'tax_rate' => 15];
        $this->post(route('sales.invoices.store'), $this->payload([$service, $this->rent('2026-05-01', '2026-05-10')]))->assertSessionHasNoErrors();

        $invoice = Invoice::firstOrFail();
        $this->assertSame(10100.0, (float) $invoice->subtotal);
        $this->assertSame(10000.0, $this->balance('rental_revenue'));
        $this->assertSame(100.0, $this->balance('sales_revenue'));

        $item = $invoice->items()->whereNotNull('equipment_id')->firstOrFail();
        $this->assertStringContainsString('تأجير شيول (LD-01)', $item->item_name);
        $this->assertSame('2026-05-01', $item->period_from->toDateString());

        $billing = EquipmentBilling::firstOrFail();
        $this->assertSame([$this->loader->id, null, $invoice->id, 10.0, 10000.0], [$billing->equipment_id, $billing->rental_id, $billing->invoice_id, $billing->quantity, $billing->amount]);

        // Counted as the equipment's revenue.
        $row = collect(app(EquipmentReports::class)->profitability(Carbon::parse('2026-05-01'), Carbon::parse('2026-05-31'))['rows'])->firstWhere('code', 'LD-01');
        $this->assertSame(10000.0, (float) $row['revenue']);
    }

    public function test_a_period_cannot_be_invoiced_twice_but_the_next_one_can(): void
    {
        $this->post(route('sales.invoices.store'), $this->payload([$this->rent('2026-05-01', '2026-05-10')]))->assertSessionHasNoErrors();

        $this->post(route('sales.invoices.store'), $this->payload([$this->rent('2026-05-08', '2026-05-15')]))->assertSessionHasErrors('items.0.equipment_id');
        $this->assertSame(1, Invoice::count());
        $this->post(route('sales.invoices.store'), $this->payload([$this->rent('2026-05-11', '2026-05-15', 5)]))->assertSessionHasNoErrors();
        $this->assertSame(2, Invoice::count());

        // The same equipment twice in overlapping periods of one invoice is refused too.
        $this->post(route('sales.invoices.store'), $this->payload([$this->rent('2026-05-20', '2026-05-25'), $this->rent('2026-05-24', '2026-05-28')]))->assertSessionHasErrors('items.1.equipment_id');
    }

    public function test_the_form_quotes_the_quantity_and_the_cards_price(): void
    {
        $quote = $this->getJson(route('equipment.billing.quote', ['equipment_id' => $this->loader->id, 'basis' => 'daily', 'period_from' => '2026-05-01', 'period_to' => '2026-05-10']))->assertOk()->json();
        $this->assertSame(10.0, (float) $quote['quantity']);
        $this->assertSame(1200.0, (float) $quote['rate']);
    }

    public function test_it_needs_the_module_and_the_right_to_bill_rent(): void
    {
        // A salesperson sees no equipment on the form and cannot send a rent line.
        $sales = $this->userWithRole($this->company, 'sales');
        $this->actingAs($sales)->get(route('sales.invoices.create'))->assertOk()->assertInertia(fn ($p) => $p->where('equipment', null));
        $this->actingAs($sales)->post(route('sales.invoices.store'), $this->payload([$this->rent('2026-05-01', '2026-05-10')]))->assertForbidden();

        // The owner, with the module on, sees the equipment; switched off, nothing.
        $this->actingAs($this->userWithRole($this->company))->get(route('sales.invoices.create'))->assertInertia(fn ($p) => $p->has('equipment', 1));
        $this->company->setSetting('disabled_modules', ['equipment'], 'general', 'json');
        $this->get(route('sales.invoices.create'))->assertInertia(fn ($p) => $p->where('equipment', null));
        $this->post(route('sales.invoices.store'), $this->payload([$this->rent('2026-05-01', '2026-05-10')]))->assertForbidden();
        $this->assertSame(0, Invoice::count());
    }

    public function test_the_unit_column_of_a_template_shows_the_billing_basis_of_a_rent_line(): void
    {
        $service = ['item_name' => 'خدمة نقل', 'quantity' => 1, 'unit_price' => 100, 'tax_rate' => 15];
        $this->post(route('sales.invoices.store'), $this->payload([$service, $this->rent('2026-05-01', '2026-05-10')]))->assertSessionHasNoErrors();

        $items = app(TemplateData::class)->build(Invoice::firstOrFail())['items'];
        $this->assertSame(['', 'يوم'], array_column($items, 'unit'));
    }

    public function test_such_an_invoice_is_corrected_with_a_note_not_edited(): void
    {
        $this->post(route('sales.invoices.store'), $this->payload([$this->rent('2026-05-01', '2026-05-10')]));
        $invoice = Invoice::firstOrFail();

        $this->get(route('sales.invoices.edit', $invoice->id))->assertRedirect(route('sales.invoices.show', $invoice->id));
    }
}
