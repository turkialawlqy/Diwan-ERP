<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Supplier;
use App\Models\SupplierGroup;
use App\Services\Accounting\AccountingControls;
use App\Services\Accounting\AccountingReports;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\PostingService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A supplier group can post its suppliers' payables to its own control account; a journal line only takes a party
 * that posts to the line's control account; changing a party's group moves its balance and keeps its history.
 */
class SupplierGroupTest extends TestCase
{
    use RefreshDatabase;

    protected Account $foreign;

    protected int $general;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-06-15 10:00:00');
        $company = Company::factory()->create(['currency' => 'SAR', 'country_code' => 'SA', 'tax_number' => '310122393500003']);
        app(AccountingSetupService::class)->provision($company);
        app(TenantManager::class)->setTenant($company);
        $this->actingAs($this->userWithRole($company));
        $this->general = app(AccountMap::class)->id('payables');
        $general = Account::find($this->general);
        $this->foreign = Account::create(['code' => $general->code.'901', 'name_ar' => 'موردون خارجيون', 'type' => 'liability', 'nature' => 'credit', 'parent_id' => $general->parent_id, 'is_parent' => false, 'is_active' => true, 'balance' => 0]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    protected function supplier(string $name, ?SupplierGroup $group = null): Supplier
    {
        return Supplier::create(['name' => $name, 'status' => 'active', 'supplier_group_id' => $group?->id]);
    }

    /** A credit purchase of $amount from the supplier, through the payables role as every document posts it. */
    protected function bill(Supplier $supplier, float $amount): JournalEntry
    {
        return app(PostingService::class)->post(['date' => '2026-06-10', 'description' => 'فاتورة مورد', 'lines' => [
            ['role' => 'purchases_cogs', 'debit' => $amount],
            ['role' => 'payables', 'credit' => $amount, 'party_type' => 'supplier', 'party_id' => $supplier->id],
        ]]);
    }

    protected function owedOn(int $accountId, string $kind, int $partyId): float
    {
        $q = JournalEntryLine::where('account_id', $accountId)->where('party_type', $kind)->where('party_id', $partyId);

        return round((float) (clone $q)->sum('credit') - (float) (clone $q)->sum('debit'), 2);
    }

    public function test_group_pages_and_quick_create(): void
    {
        $this->post(route('purchases.supplier-groups.store'), ['code' => 'SG001', 'name' => 'موردون خارجيون', 'account_id' => $this->foreign->id])->assertSessionHasNoErrors();
        $this->postJson(route('purchases.supplier-groups.store'), ['code' => 'SG003', 'name' => 'محليون'])->assertCreated()->assertJsonPath('record.label', 'محليون');
        $this->get(route('purchases.supplier-groups.index'))->assertOk()->assertInertia(fn ($p) => $p->component('Purchases/SupplierGroups/Index')->has('groups', 2));
        $this->get(route('purchases.supplier-groups.create'))->assertOk();
        $this->getJson(route('lookup.list', 'supplier_groups'))->assertOk()->assertJsonCount(2, 'data');

        // Not a payables account: an asset, or an account another role posts to.
        $this->post(route('purchases.supplier-groups.store'), ['code' => 'SG004', 'name' => 'أصل', 'account_id' => Account::where('type', 'asset')->where('is_parent', false)->value('id')])->assertSessionHasErrors('account_id');
        $this->post(route('purchases.supplier-groups.store'), ['code' => 'SG001', 'name' => 'مكرر'])->assertSessionHasErrors('code');
    }

    public function test_suppliers_of_a_group_post_to_its_account_and_the_reports_still_add_up(): void
    {
        $group = SupplierGroup::create(['code' => 'SG1', 'name' => 'خارجيون', 'account_id' => $this->foreign->id]);
        $inGroup = $this->supplier('مورد خارجي', $group);
        $plain = $this->supplier('مورد محلي');
        $this->bill($inGroup, 300);
        $this->bill($plain, 200);

        $this->assertSame(300.0, $this->owedOn($this->foreign->id, 'supplier', $inGroup->id));
        $this->assertSame(0.0, $this->owedOn($this->general, 'supplier', $inGroup->id));
        $this->assertSame(200.0, $this->owedOn($this->general, 'supplier', $plain->id));

        // The sub-ledger reports read every payables account.
        $balances = collect(app(AccountingControls::class)->partyBalances('supplier', Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31')));
        $this->assertEqualsWithDelta(500.0, $balances->sum(fn ($r) => (float) ($r['closing'] ?? 0)), 0.01);
        $control = collect(app(AccountingControls::class)->partyReconciliation()['control'])->firstWhere('label', 'الموردون');
        $this->assertEqualsWithDelta(500.0, $control['control'], 0.01);
        $this->assertEqualsWithDelta(0.0, $control['untagged'], 0.01);
        $this->assertIsArray(app(AccountingReports::class)->aging('payables', Carbon::parse('2026-06-30')));

        // The account is held by the group: it cannot be deleted from the chart.
        $this->delete(route('accounting.accounts.destroy', $this->foreign->id));
        $this->assertNotNull(Account::find($this->foreign->id));
    }

    public function test_a_journal_line_only_takes_a_party_of_its_control_account(): void
    {
        $group = SupplierGroup::create(['code' => 'SG1', 'name' => 'خارجيون', 'account_id' => $this->foreign->id]);
        $inGroup = $this->supplier('مورد خارجي', $group);
        $plain = $this->supplier('مورد محلي');
        $cash = app(AccountMap::class)->id('default_cash');

        $props = $this->get(route('accounting.journals.create'))->assertOk()->viewData('page')['props'];
        $this->assertSame('supplier', $props['partyAccounts'][(string) $this->foreign->id]);
        $this->assertSame('supplier', $props['partyAccounts'][(string) $this->general]);
        $this->assertSame($this->foreign->id, $props['partyGroups']['supplier']['groups'][$group->id]);
        $this->assertSame($this->general, $props['partyGroups']['supplier']['general']);

        // The pickers offer, per control account, only its own suppliers.
        $ids = fn (int $account) => collect($this->getJson(route('lookup.suppliers', ['control_account' => $account]))->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$inGroup->id], $ids($this->foreign->id));
        $this->assertSame([$plain->id], $ids($this->general));

        $entry = fn (int $account, Supplier $supplier) => ['date' => '2026-06-10', 'description' => 'تسوية مورد', 'save_as' => 'posted', 'lines' => [
            ['account_id' => $account, 'debit' => 50, 'credit' => 0, 'party_type' => 'supplier', 'party_id' => $supplier->id],
            ['account_id' => $cash, 'debit' => 0, 'credit' => 50],
        ]];

        $this->post(route('accounting.journals.store'), $entry($this->foreign->id, $inGroup))->assertSessionHasNoErrors();
        $this->post(route('accounting.journals.store'), $entry($this->general, $plain))->assertSessionHasNoErrors();
        $count = JournalEntry::count();

        // A supplier of the general account on the group's account, and the reverse, are refused by the server.
        $this->post(route('accounting.journals.store'), $entry($this->foreign->id, $plain))->assertSessionHasErrors('lines.0.party_id');
        $this->post(route('accounting.journals.store'), $entry($this->general, $inGroup))->assertSessionHasErrors('lines.0.party_id');
        $this->assertSame($count, JournalEntry::count());
    }

    public function test_changing_a_suppliers_group_moves_his_balance_and_keeps_his_history(): void
    {
        $group = SupplierGroup::create(['code' => 'SG1', 'name' => 'خارجيون', 'account_id' => $this->foreign->id]);
        $same = SupplierGroup::create(['code' => 'SG2', 'name' => 'بلا حساب خاص']);
        $supplier = $this->supplier('مورد');
        $bill = $this->bill($supplier, 400);
        $entries = JournalEntry::count();
        $data = ['name' => 'مورد', 'status' => 'active'];

        // A group that posts to the same account: nothing to move.
        $this->put(route('purchases.suppliers.update', $supplier->id), $data + ['supplier_group_id' => $same->id])->assertSessionHasNoErrors();
        $this->assertSame($same->id, (int) $supplier->fresh()->supplier_group_id);
        $this->assertSame($entries, JournalEntry::count());

        $this->put(route('purchases.suppliers.update', $supplier->id), $data + ['supplier_group_id' => $group->id])->assertSessionHasNoErrors();
        $this->assertSame($group->id, (int) $supplier->fresh()->supplier_group_id);
        $this->assertSame($entries + 1, JournalEntry::count());
        $this->assertSame(0.0, $this->owedOn($this->general, 'supplier', $supplier->id));
        $this->assertSame(400.0, $this->owedOn($this->foreign->id, 'supplier', $supplier->id));
        // The bill is still where it was posted.
        $this->assertSame($this->general, (int) $bill->lines()->where('party_id', $supplier->id)->value('account_id'));

        // New documents go to the new account, and the whole ledger still equals the sub-ledger.
        $this->bill($supplier, 100);
        $this->assertSame(500.0, $this->owedOn($this->foreign->id, 'supplier', $supplier->id));
        $control = collect(app(AccountingControls::class)->partyReconciliation()['control'])->firstWhere('label', 'الموردون');
        $this->assertEqualsWithDelta(500.0, $control['control'], 0.01);
        $this->assertEqualsWithDelta(500.0, $control['tagged'], 0.01);

        // Back to no group: the balance returns to the general account.
        $this->put(route('purchases.suppliers.update', $supplier->id), $data + ['supplier_group_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($supplier->fresh()->supplier_group_id);
        $this->assertSame(500.0, $this->owedOn($this->general, 'supplier', $supplier->id));
        $this->assertSame(0.0, $this->owedOn($this->foreign->id, 'supplier', $supplier->id));
    }

    public function test_changing_a_customers_group_moves_his_balance_too(): void
    {
        $receivables = Account::find(app(AccountMap::class)->id('receivables'));
        $vip = Account::create(['code' => $receivables->code.'901', 'name_ar' => 'عملاء مميزون', 'type' => 'asset', 'nature' => 'debit', 'parent_id' => $receivables->parent_id, 'is_parent' => false, 'is_active' => true, 'balance' => 0]);
        $group = CustomerGroup::create(['code' => 'CG1', 'name' => 'مميزون', 'account_id' => $vip->id]);
        $customer = Customer::create(['name' => 'عميل', 'customer_type' => 'individual', 'status' => 'active']);
        app(PostingService::class)->post(['date' => '2026-06-10', 'description' => 'فاتورة', 'lines' => [
            ['role' => 'receivables', 'debit' => 250, 'party_type' => 'customer', 'party_id' => $customer->id],
            ['role' => 'sales_revenue', 'credit' => 250],
        ]]);

        $this->put(route('sales.clients.update', $customer->id), ['name' => 'عميل', 'status' => 'active', 'customer_group_id' => $group->id])->assertSessionHasNoErrors();

        $this->assertSame($group->id, (int) $customer->fresh()->customer_group_id);
        $this->assertSame(-250.0, $this->owedOn($vip->id, 'customer', $customer->id));
        $this->assertSame(0.0, $this->owedOn($receivables->id, 'customer', $customer->id));
        $this->assertSame([$customer->id], collect($this->getJson(route('lookup.customers', ['control_account' => $vip->id]))->json('data'))->pluck('id')->all());
    }
}
