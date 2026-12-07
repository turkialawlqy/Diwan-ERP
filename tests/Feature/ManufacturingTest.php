<?php

namespace Tests\Feature;

use App\Jobs\RunMrp;
use App\Models\Account;
use App\Models\Bom;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\JournalEntry;
use App\Models\MrpRun;
use App\Models\ProcessCostPeriod;
use App\Models\ProcessStage;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductionOrder;
use App\Models\ProductSerial;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\Routing;
use App\Models\StockMovement;
use App\Models\SubcontractOrder;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WorkCenter;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\DocumentCancellation;
use App\Services\Inventory\StockService;
use App\Services\Manufacturing\CapacityPlanner;
use App\Services\Manufacturing\FiniteScheduler;
use App\Services\Manufacturing\ManufacturingReports;
use App\Services\Manufacturing\MrpService;
use App\Services\Manufacturing\ProcessCostingService;
use App\Services\Manufacturing\ProductionService;
use App\Services\Manufacturing\QualityService;
use App\Services\Manufacturing\StandardCostService;
use App\Services\Manufacturing\SubcontractService;
use App\Services\Manufacturing\TraceabilityService;
use App\Services\Purchases\PurchaseCycleService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Manufacturing with numbers: job costing, process costing, MRP, quality and subcontracting.
 */
class ManufacturingTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Warehouse $warehouse;

    protected Product $a;

    protected Product $b;

    protected Product $fg;

    protected WorkCenter $press;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 09:00:00');
        $this->company = Company::factory()->create();
        app(AccountingSetupService::class)->provision($this->company);
        app(TenantManager::class)->setTenant($this->company);
        $this->withoutVite();
        $this->actingAs($this->userWithRole($this->company));
        $this->warehouse = Warehouse::create(['name_ar' => 'رئيسي', 'code' => 'W1', 'is_main' => true, 'is_active' => true]);
        $this->a = $this->product('خام أ');
        $this->b = $this->product('خام ب');
        $this->fg = $this->product('منتج تام');
        $this->press = WorkCenter::create(['code' => 'PRS', 'name' => 'مكبس', 'type' => 'machine', 'capacity_hours_per_day' => 8, 'efficiency' => 100, 'labour_rate_per_hour' => 60, 'overhead_rate_per_hour' => 30]);
        $this->stock($this->a, 100, 10);
        $this->stock($this->b, 200, 5);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    protected function product(string $name): Product
    {
        return Product::create(['name_ar' => $name, 'sku' => 'P-'.uniqid(), 'selling_price' => 100, 'purchase_price' => 0, 'track_inventory' => true, 'is_active' => true]);
    }

    protected function stock(Product $p, float $qty, float $cost, ?Warehouse $w = null): void
    {
        app(StockService::class)->receive(['product_id' => $p->id, 'warehouse_id' => ($w ?? $this->warehouse)->id, 'quantity' => $qty, 'unit_cost' => $cost, 'type' => 'purchase', 'date' => now()]);
    }

    protected function balance(string $role): float
    {
        return round((float) Account::find(app(AccountMap::class)->id($role))->balance, 2);
    }

    protected function bom(): Bom
    {
        $bom = Bom::create(['product_id' => $this->fg->id, 'name' => 'قائمة المنتج', 'output_quantity' => 1, 'is_active' => true, 'is_default' => true]);
        $bom->items()->create(['component_id' => $this->a->id, 'quantity' => 2]);
        $bom->items()->create(['component_id' => $this->b->id, 'quantity' => 4]);

        return $bom;
    }

    protected function order(float $qty = 10, bool $routing = true): ProductionOrder
    {
        $bom = $this->bom();
        if ($routing) {
            $r = Routing::create(['code' => 'R1', 'name' => 'مسار']);
            $r->operations()->create(['seq' => 10, 'name' => 'كبس', 'work_center_id' => $this->press->id, 'setup_minutes' => 0, 'run_minutes' => 6]);
            $bom->update(['routing_id' => $r->id]);
        }
        $svc = app(ProductionService::class);
        $order = $svc->create(['product_id' => $this->fg->id, 'quantity' => $qty, 'warehouse_id' => $this->warehouse->id, 'planned_start' => '2026-06-01']);

        return $svc->release($order);
    }

    // ------------------------------------------------------------ job costing

    public function test_an_order_plans_its_materials_and_operations_from_the_bom_and_routing(): void
    {
        $order = $this->order(10);
        $this->assertSame([20.0, 40.0], $order->materials->map(fn ($m) => (float) $m->planned_quantity)->all());
        $this->assertSame(60.0, (float) $order->operations->first()->planned_minutes); // 6 min x 10
        $this->assertStringStartsWith('MO-', $order->order_number);
    }

    public function test_materials_labour_and_overhead_end_up_in_finished_goods_at_actual_cost(): void
    {
        $svc = app(ProductionService::class);
        $order = $this->order(10);

        $this->assertSame(400.0, $svc->issueRemaining($order)); // 20 x 10 + 40 x 5
        $this->assertSame(400.0, $this->balance('wip'));
        $svc->logTime($order, ['work_center_id' => $this->press->id, 'operation_id' => $order->operations->first()->id, 'minutes' => 60, 'quantity' => 10]);
        $this->assertSame(490.0, $this->balance('wip')); // + 60 labour + 30 overhead

        $svc->receive($order, ['quantity' => 10, 'date' => '2026-06-02']);
        $order->refresh();
        $this->assertSame(0.0, $this->balance('wip'));
        $this->assertSame('completed', $order->status);
        $this->assertSame(490.0, (float) $order->transferred_cost);
        $this->assertSame(49.0, (float) Product::find($this->fg->id)->average_cost);
        $this->assertSame(10.0, (float) InventoryStock::where('product_id', $this->fg->id)->sum('quantity'));
        $this->assertSame(60.0, $this->balance('applied_labour')); // contra-expense credit
        $this->assertSame(30.0, $this->balance('applied_overhead'));

        $svc->close($order);
        $this->assertSame('closed', $order->refresh()->status);
        $this->assertSame(0.0, (float) $order->variance);
        $this->assertLedgerBalanced();
    }

    public function test_partial_receipts_take_their_share_and_the_last_one_the_rest(): void
    {
        $svc = app(ProductionService::class);
        $order = $this->order(10);
        $svc->issueRemaining($order);
        $svc->logTime($order, ['work_center_id' => $this->press->id, 'minutes' => 60]);

        $svc->receive($order, ['quantity' => 4]);
        $this->assertSame(196.0, (float) $order->refresh()->transferred_cost); // 490 x 4/10
        $this->assertSame('in_progress', $order->status);
        $svc->receive($order, ['quantity' => 6]);
        $this->assertSame(490.0, (float) $order->refresh()->transferred_cost);
        $this->assertSame(0.0, $this->balance('wip'));
    }

    public function test_cost_left_in_wip_becomes_a_variance_when_the_order_is_closed_short(): void
    {
        $svc = app(ProductionService::class);
        $order = $this->order(10);
        $svc->issueRemaining($order);
        $svc->logTime($order, ['work_center_id' => $this->press->id, 'minutes' => 60]);
        $svc->receive($order, ['quantity' => 5]); // half the planned output

        $svc->close($order);
        $order->refresh();
        $this->assertSame(245.0, (float) $order->variance);
        $this->assertSame(245.0, $this->balance('production_variance'));
        $this->assertSame(0.0, $this->balance('wip'));
        $this->assertLedgerBalanced();
    }

    public function test_abnormal_scrap_is_written_off_and_returned_materials_come_back_at_cost(): void
    {
        $svc = app(ProductionService::class);
        $order = $this->order(10, false);
        $svc->issueRemaining($order);
        $svc->returnMaterial($order, $order->materials->first(), 5); // 5 of A back: 50
        $this->assertSame(350.0, (float) $order->refresh()->material_cost);

        $svc->receive($order, ['quantity' => 8, 'scrap_quantity' => 2, 'scrap_abnormal' => true]);
        $this->assertSame(280.0, (float) $order->refresh()->transferred_cost - $this->balance('scrap_loss')); // 8/10 of 350 to stock
        $this->assertSame(70.0, $this->balance('scrap_loss'));
        $this->assertLedgerBalanced();
    }

    public function test_an_order_with_movements_cannot_be_cancelled_and_materials_need_a_release(): void
    {
        $svc = app(ProductionService::class);
        $draft = $svc->create(['product_id' => $this->fg->id, 'quantity' => 1, 'warehouse_id' => $this->warehouse->id]);
        $this->assertSame('draft', $draft->status);
        $this->expectException(ValidationException::class);
        $svc->release($draft); // no BOM, no routing: nothing to produce from
    }

    public function test_cancel_is_refused_after_materials_were_issued(): void
    {
        $svc = app(ProductionService::class);
        $order = $this->order(10);
        $svc->issueRemaining($order);
        $this->expectException(ValidationException::class);
        $svc->cancel($order);
    }

    public function test_the_order_takes_the_branch_of_its_warehouse(): void
    {
        $branch = Branch::create(['name_ar' => 'الفرع', 'code' => 'B1', 'is_main' => true, 'is_active' => true]);
        $this->warehouse->update(['branch_id' => $branch->id]);
        $order = $this->order(1, false);
        $this->assertSame($branch->id, $order->branch_id);
    }

    // ------------------------------------------------------------ quality

    public function test_a_quality_plan_holds_the_receipt_until_it_is_inspected(): void
    {
        $svc = app(ProductionService::class);
        QcPlan::create(['name' => 'فحص المنتج التام', 'product_id' => $this->fg->id, 'applies_to' => 'production', 'checks' => [['name' => 'الطول', 'type' => 'numeric', 'min' => 9.9, 'max' => 10.1]], 'is_active' => true]);
        $order = $this->order(10, false);
        $svc->issueRemaining($order);

        $receipt = $svc->receive($order, ['quantity' => 10]);
        $this->assertSame('pending_qc', $receipt->status);
        $this->assertSame(0.0, (float) InventoryStock::where('product_id', $this->fg->id)->sum('quantity'));
        $inspection = QcInspection::firstOrFail();

        $quality = app(QualityService::class);
        $this->assertFalse($quality->evaluate($inspection->plan->checks, [0 => 10.5])[0]['passed']);
        $this->assertTrue($quality->evaluate($inspection->plan->checks, [0 => 10.0])[0]['passed']);

        $quality->complete($inspection, ['accepted' => 8, 'rejected' => 2, 'disposition' => 'scrap']);
        $this->assertSame('partial', $inspection->refresh()->result);
        $this->assertSame(8.0, (float) InventoryStock::where('product_id', $this->fg->id)->sum('quantity'));
        $this->assertSame(80.0, $this->balance('scrap_loss')); // 2 of 10 x 400
        $this->assertSame(0.0, $this->balance('wip'));
        $this->assertLedgerBalanced();
    }

    // ------------------------------------------------------------ process costing

    public function test_weighted_average_equivalent_units(): void
    {
        $oil = $this->product('زيت خام');
        $this->stock($oil, 900, 10);
        $stage = ProcessStage::create(['code' => 'S1', 'name' => 'العجن', 'sequence' => 1, 'product_id' => $this->fg->id, 'warehouse_id' => $this->warehouse->id]);
        $svc = app(ProcessCostingService::class);

        $period = $svc->openPeriod($stage, '2026-06-01', '2026-06-30');
        $svc->issueMaterials($period, [['product_id' => $oil->id, 'quantity' => 900]]); // 9,000
        $svc->addConversion($period, $this->press->id, 4200 / 90 * 60); // 4,200 / 90 per hour = 46.67h -> 4,200
        $period = $svc->close($period->refresh(), ['units_started' => 1000, 'units_completed' => 800, 'units_closing_wip' => 200, 'closing_material_pct' => 100, 'closing_conversion_pct' => 50]);

        $this->assertSame(1000.0, (float) $period->eu_mat);
        $this->assertSame(900.0, (float) $period->eu_conv);
        $this->assertSame(9.0, (float) $period->cpu_mat);
        $this->assertEqualsWithDelta(4.666667, (float) $period->cpu_conv, 0.000001);
        $this->assertSame(10933.33, (float) $period->transferred_out); // 800 x (9 + 4.6667)
        $this->assertSame(1800.0, (float) $period->closing_mat);
        $this->assertSame(466.67, (float) $period->closing_conv);
        $this->assertSame(800.0, (float) InventoryStock::where('product_id', $this->fg->id)->sum('quantity'));
        $this->assertEqualsWithDelta(2266.67, $this->balance('wip'), 0.01); // what stays in process
        $this->assertLedgerBalanced();

        // The next period starts from the closing work in progress.
        $next = $svc->openPeriod($stage, '2026-07-01', '2026-07-31');
        $this->assertSame(200.0, (float) $next->units_opening_wip);
        $this->assertSame(1800.0, (float) $next->opening_mat);
    }

    public function test_a_stage_passes_its_cost_on_to_the_next(): void
    {
        $s1 = ProcessStage::create(['code' => 'S1', 'name' => 'القطع', 'sequence' => 1, 'product_id' => $this->fg->id, 'warehouse_id' => $this->warehouse->id]);
        $s2 = ProcessStage::create(['code' => 'S2', 'name' => 'التعبئة', 'sequence' => 2, 'product_id' => $this->fg->id, 'previous_stage_id' => $s1->id, 'warehouse_id' => $this->warehouse->id]);
        $svc = app(ProcessCostingService::class);

        $p1 = $svc->openPeriod($s1, '2026-06-01', '2026-06-30');
        $svc->issueMaterials($p1, [['product_id' => $this->a->id, 'quantity' => 50]]); // 500
        try {
            $svc->close($p1->refresh(), ['units_started' => 100, 'units_completed' => 100, 'units_closing_wip' => 0, 'closing_material_pct' => 0, 'closing_conversion_pct' => 0]);
            $this->fail('the next stage needs an open period to receive the units');
        } catch (ValidationException) {
        }
        $p2 = $svc->openPeriod($s2, '2026-06-01', '2026-06-30');
        $svc->close($p1->refresh(), ['units_started' => 100, 'units_completed' => 100, 'units_closing_wip' => 0, 'closing_material_pct' => 0, 'closing_conversion_pct' => 0]);
        $this->assertSame(500.0, (float) $p2->refresh()->added_ti);
        $p2 = $svc->close($p2, ['units_started' => 100, 'units_completed' => 100, 'units_closing_wip' => 0, 'closing_material_pct' => 0, 'closing_conversion_pct' => 0]);
        $this->assertSame(500.0, (float) $p2->transferred_out);
        $this->assertSame(0.0, $this->balance('wip'));
        $this->assertSame(100.0, (float) InventoryStock::where('product_id', $this->fg->id)->sum('quantity'));
    }

    // ------------------------------------------------------------ MRP and capacity

    public function test_mrp_does_not_count_draft_production_orders_as_supply(): void
    {
        $this->bom();
        $customer = Customer::create(['name' => 'عميل', 'customer_type' => 'individual', 'status' => 'active']);
        $so = DB::table('sales_orders')->insertGetId(['company_id' => $this->company->id, 'customer_id' => $customer->id, 'order_number' => 'SO-3', 'order_date' => '2026-06-01', 'delivery_date' => '2026-06-10', 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sales_order_items')->insert(['company_id' => $this->company->id, 'sales_order_id' => $so, 'product_id' => $this->fg->id, 'item_name' => 'منتج', 'quantity' => 40, 'delivered_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $draft = ProductionOrder::forceCreate(['company_id' => $this->company->id, 'order_number' => 'PO-D1', 'product_id' => $this->fg->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 40, 'received_quantity' => 0, 'status' => 'draft']);

        $byProduct = app(MrpService::class)->run(30)->suggestions()->get()->keyBy('product_id');
        $this->assertSame(40.0, (float) $byProduct[$this->fg->id]->quantity, 'a draft order is not supply yet');
        $draft->delete();
    }

    public function test_mrp_adds_the_bom_scrap_percentage_to_component_needs(): void
    {
        $bom = $this->bom();
        $bom->update(['scrap_percent' => 10]);
        $customer = Customer::create(['name' => 'عميل', 'customer_type' => 'individual', 'status' => 'active']);
        $so = DB::table('sales_orders')->insertGetId(['company_id' => $this->company->id, 'customer_id' => $customer->id, 'order_number' => 'SO-2', 'order_date' => '2026-06-01', 'delivery_date' => '2026-06-10', 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sales_order_items')->insert(['company_id' => $this->company->id, 'sales_order_id' => $so, 'product_id' => $this->fg->id, 'item_name' => 'منتج', 'quantity' => 40, 'delivered_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
        InventoryStock::where('product_id', $this->a->id)->update(['quantity' => 0]);

        $byProduct = app(MrpService::class)->run(30)->suggestions()->get()->keyBy('product_id');
        $this->assertSame(88.0, (float) $byProduct[$this->a->id]->quantity); // 40 x 2 x 1.10
    }

    public function test_mrp_explodes_a_shortage_through_the_bom(): void
    {
        $this->bom();
        $customer = Customer::create(['name' => 'عميل', 'customer_type' => 'individual', 'status' => 'active']);
        $so = DB::table('sales_orders')->insertGetId(['company_id' => $this->company->id, 'customer_id' => $customer->id, 'order_number' => 'SO-1', 'order_date' => '2026-06-01', 'delivery_date' => '2026-06-10', 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sales_order_items')->insert(['company_id' => $this->company->id, 'sales_order_id' => $so, 'product_id' => $this->fg->id, 'item_name' => 'منتج', 'quantity' => 50, 'delivered_quantity' => 10, 'created_at' => now(), 'updated_at' => now()]);

        $run = app(MrpService::class)->run(30);
        $byProduct = $run->suggestions()->get()->keyBy('product_id');

        $this->assertSame('manufacture', $byProduct[$this->fg->id]->type);
        $this->assertSame(40.0, (float) $byProduct[$this->fg->id]->quantity); // 50 ordered - 10 delivered
        // 40 units need 80 of A (100 in stock: enough) and 160 of B (200 in stock: enough).
        $this->assertArrayNotHasKey($this->a->id, $byProduct->all());
        $this->assertArrayNotHasKey($this->b->id, $byProduct->all());

        // With less stock the shortage turns into purchases.
        InventoryStock::where('product_id', $this->a->id)->update(['quantity' => 30]);
        $second = app(MrpService::class)->run(30)->suggestions()->get()->keyBy('product_id');
        $this->assertSame('purchase', $second[$this->a->id]->type);
        $this->assertSame(50.0, (float) $second[$this->a->id]->quantity); // 80 needed - 30 on hand

        $request = app(MrpService::class)->convertToPurchaseRequest([$second[$this->a->id]->id]);
        $this->assertSame(50.0, (float) $request->items()->first()->quantity);
        $this->assertSame('converted', $second[$this->a->id]->refresh()->status);

        $order = app(MrpService::class)->convertToProductionOrder($second[$this->fg->id], $this->warehouse->id);
        $this->assertSame(40.0, (float) $order->quantity);
    }

    public function test_capacity_load_counts_open_operations_per_week(): void
    {
        $this->order(30); // 6 min x 30 = 180 minutes at the press
        $rows = app(CapacityPlanner::class)->load(4, Carbon::parse('2026-06-01'));
        $press = collect($rows)->firstWhere('code', 'PRS');
        $this->assertSame(2400.0, $press['weekly_capacity']); // 480 min x 5 days
        $this->assertSame(180.0, collect($press['weeks'])->sum('load'));
    }

    // ------------------------------------------------------------ subcontracting

    public function test_subcontracted_goods_cost_materials_plus_service(): void
    {
        $this->bom();
        $vendor = Warehouse::create(['name_ar' => 'عند المقاول', 'code' => 'V1', 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'مصنع خارجي', 'status' => 'active']);
        $svc = app(SubcontractService::class);

        $order = $svc->create(['supplier_id' => $supplier->id, 'product_id' => $this->fg->id, 'quantity' => 10, 'service_price' => 7, 'source_warehouse_id' => $this->warehouse->id,
            'vendor_warehouse_id' => $vendor->id, 'output_warehouse_id' => $this->warehouse->id, 'order_date' => '2026-06-01']);
        $svc->send($order);
        $this->assertSame(20.0, (float) InventoryStock::where('product_id', $this->a->id)->where('warehouse_id', $vendor->id)->sum('quantity'));

        $svc->receive($order->refresh(), 4);
        $order->refresh();
        $this->assertSame('partially_received', $order->status);
        $svc->receive($order, 6);
        $this->assertSame('completed', $order->refresh()->status);

        // 10 units: materials 400 + service 70, FG valued at 47 each, payables carry the service.
        $this->assertSame(47.0, (float) Product::find($this->fg->id)->average_cost);
        $this->assertSame(10.0, (float) InventoryStock::where('product_id', $this->fg->id)->sum('quantity'));
        $this->assertSame(0.0, (float) InventoryStock::where('warehouse_id', $vendor->id)->sum('quantity'));
        $this->assertSame(70.0, $this->balance('payables'));
        $this->assertEquals(70, $supplier->fresh()->current_balance); // the contractor's fee is on his account
        $this->assertLedgerBalanced();
    }

    // ------------------------------------------------------------ review of the module (findings 1-9)

    protected function productionValue(): float
    {
        return round((float) StockMovement::where('product_id', $this->fg->id)->sum('total_cost'), 2);
    }

    public function test_good_units_absorb_normal_scrap_and_the_order_completes_with_it(): void
    {
        $svc = app(ProductionService::class);
        $order = $this->order(10, false);
        $svc->issueRemaining($order); // 400

        $receipt = $svc->receive($order, ['quantity' => 9, 'scrap_quantity' => 1]);

        $this->assertSame(400.0, (float) $receipt->total_cost);          // was 360, with 40 left in WIP for ever
        $this->assertSame(44.4444, (float) $receipt->unit_cost);
        $this->assertSame('completed', $order->refresh()->status);       // was "in progress": 9 of 10 could never complete
        $this->assertSame(0.0, $this->balance('wip'));
        $this->assertSame(0.0, $this->balance('scrap_loss'));
        $this->assertSame(400.0, $this->productionValue());              // the stock value is the entry's, not 9 x 44.4444 = 399.9996
        $this->assertLedgerBalanced();
    }

    public function test_finished_goods_never_enter_stock_at_no_cost(): void
    {
        $svc = app(ProductionService::class);
        $order = $this->order(10, false);
        try {
            $svc->receive($order, ['quantity' => 10]); // nothing issued yet
            $this->fail('A receipt with no cost on the order was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }
        $svc->issueRemaining($order);
        $svc->receive($order, ['quantity' => 10]);

        try {
            $svc->receive($order->refresh(), ['quantity' => 3]); // the order is complete and its cost transferred
            $this->fail('Units were received after the whole cost was transferred.');
        } catch (ValidationException) {
        }
        $this->assertSame(10.0, (float) InventoryStock::where('product_id', $this->fg->id)->sum('quantity'));
        $this->assertSame(40.0, (float) Product::find($this->fg->id)->average_cost); // not diluted by free units
    }

    public function test_every_unit_of_an_order_costs_the_same_whatever_was_posted_first(): void
    {
        $svc = app(ProductionService::class);
        $order = $this->order(10); // planned: materials 400 + one hour at the press 90
        $svc->issueRemaining($order);

        $first = $svc->receive($order, ['quantity' => 4]); // before any time is logged
        $svc->logTime($order, ['work_center_id' => $this->press->id, 'operation_id' => $order->operations->first()->id, 'minutes' => 60, 'quantity' => 10]);
        $last = $svc->receive($order->refresh(), ['quantity' => 6]);

        $this->assertSame(49.0, (float) $first->unit_cost); // was 40, and 55 for the six after it
        $this->assertSame(49.0, (float) $last->unit_cost);
        $this->assertSame(0.0, $this->balance('wip'));
        $this->assertSame(490.0, $this->productionValue());
        $this->assertLedgerBalanced();
    }

    public function test_batch_and_serial_tracked_items_go_through_production(): void
    {
        $stock = app(StockService::class);
        $this->a->update(['tracking' => 'batch']);
        $batched = $this->product('خام بتشغيلة');
        $batched->update(['tracking' => 'batch']);
        $stock->receive(['product_id' => $batched->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 10, 'unit_cost' => 3, 'type' => 'purchase', 'batch_number' => 'L-1']);
        $serial = $this->product('خام بتسلسل');
        $serial->update(['tracking' => 'serial']);
        $stock->receive(['product_id' => $serial->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 3, 'unit_cost' => 20, 'type' => 'purchase', 'serials' => ['S1', 'S2', 'S3']]);
        $this->a->update(['tracking' => 'none']);
        $this->fg->update(['tracking' => 'serial']);

        $bom = Bom::create(['product_id' => $this->fg->id, 'name' => 'قائمة متتبَّعة', 'output_quantity' => 1, 'is_active' => true, 'is_default' => true]);
        $bom->items()->create(['component_id' => $batched->id, 'quantity' => 2]);
        $bom->items()->create(['component_id' => $serial->id, 'quantity' => 1]);
        $svc = app(ProductionService::class);
        $order = $svc->release($svc->create(['product_id' => $this->fg->id, 'quantity' => 2, 'warehouse_id' => $this->warehouse->id]));

        $svc->issueRemaining($order); // used to stop: "choose 2 serial numbers"
        $this->assertSame(1, ProductSerial::where('product_id', $serial->id)->where('status', 'in_stock')->count());
        $this->assertSame(6.0, (float) ProductBatch::where('product_id', $batched->id)->value('quantity'));

        // A returned batch goes back to its batch, a returned serial is one this order took.
        $svc->returnMaterial($order, $order->materials()->where('product_id', $batched->id)->first(), 1);
        $svc->returnMaterial($order, $order->materials()->where('product_id', $serial->id)->first(), 1);
        $this->assertSame(7.0, (float) ProductBatch::where('product_id', $batched->id)->where('batch_number', 'L-1')->value('quantity'));
        $this->assertSame(2, ProductSerial::where('product_id', $serial->id)->where('status', 'in_stock')->count());

        // The serial-tracked product is received with serials named after the order.
        $svc->receive($order->refresh(), ['quantity' => 2]);
        $this->assertSame([$order->order_number.'-0001', $order->order_number.'-0002'],
            ProductSerial::where('product_id', $this->fg->id)->where('status', 'in_stock')->orderBy('id')->pluck('serial_number')->all());
        $this->assertLedgerBalanced();
    }

    public function test_mrp_reaches_the_bottom_of_a_deep_structure(): void
    {
        // Fourteen levels, entered deepest first (the order that defeated a fixed number of passes).
        $chain = [];
        for ($i = 0; $i < 14; $i++) {
            $chain[] = $this->product('مستوى '.$i);
        }
        for ($i = 12; $i >= 0; $i--) {
            Bom::create(['product_id' => $chain[$i]->id, 'name' => 'ق'.$i, 'output_quantity' => 1, 'is_active' => true, 'is_default' => true])
                ->items()->create(['component_id' => $chain[$i + 1]->id, 'quantity' => 2]);
        }
        $chain[0]->update(['reorder_level' => 1]);

        $byProduct = app(MrpService::class)->run(30)->suggestions()->get()->keyBy('product_id');

        foreach ($chain as $i => $product) {
            $this->assertSame((float) 2 ** $i, (float) $byProduct[$product->id]->quantity, "level {$i}");
        }
        $this->assertSame('purchase', $byProduct[$chain[13]->id]->type);
    }

    public function test_mrp_run_again_does_not_ask_twice_for_what_was_already_converted(): void
    {
        $this->bom();
        $this->fg->update(['reorder_level' => 40]);
        InventoryStock::where('product_id', $this->a->id)->update(['quantity' => 30]);
        $mrp = app(MrpService::class);

        $first = $mrp->run(30)->suggestions()->get()->keyBy('product_id');
        $this->assertSame(40.0, (float) $first[$this->fg->id]->quantity);
        $this->assertSame(50.0, (float) $first[$this->a->id]->quantity); // 80 needed, 30 on hand
        $order = $mrp->convertToProductionOrder($first[$this->fg->id], $this->warehouse->id);
        $mrp->convertToPurchaseRequest([$first[$this->a->id]->id]);
        $this->assertSame('draft', $order->status);

        $again = $mrp->run(30)->suggestions()->get()->keyBy('product_id');
        $this->assertArrayNotHasKey($this->fg->id, $again->all()); // was a second order for the same 40
        $this->assertArrayNotHasKey($this->a->id, $again->all());  // and a second request for the same 50

        // A converted suggestion is converted once, and is not "dismissed" away from its document.
        try {
            $mrp->convertToProductionOrder($first[$this->fg->id], $this->warehouse->id);
            $this->fail('The suggestion was converted twice.');
        } catch (ValidationException) {
        }
        $this->post(route('manufacturing.mrp.dismiss', $first[$this->fg->id]->id));
        $this->assertSame('converted', $first[$this->fg->id]->refresh()->status);
        $this->assertSame(1, ProductionOrder::count());
    }

    public function test_a_second_click_does_not_send_or_receive_a_subcontract_order_twice(): void
    {
        $this->bom();
        $vendor = Warehouse::create(['name_ar' => 'عند المقاول', 'code' => 'V1', 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'مصنع خارجي', 'status' => 'active']);
        $svc = app(SubcontractService::class);
        $order = $svc->create(['supplier_id' => $supplier->id, 'product_id' => $this->fg->id, 'quantity' => 10, 'service_price' => 7, 'source_warehouse_id' => $this->warehouse->id,
            'vendor_warehouse_id' => $vendor->id, 'output_warehouse_id' => $this->warehouse->id, 'order_date' => '2026-06-01']);
        $stale = SubcontractOrder::find($order->id); // the same order on a second screen

        $svc->send($order);
        try {
            $svc->send($stale);
            $this->fail('The materials were sent twice.');
        } catch (ValidationException) {
        }
        $this->assertSame(20.0, (float) InventoryStock::where('product_id', $this->a->id)->where('warehouse_id', $vendor->id)->sum('quantity'));

        $one = SubcontractOrder::find($order->id);
        $two = SubcontractOrder::find($order->id);
        $svc->receive($one, 10);
        try {
            $svc->receive($two, 10);
            $this->fail('The whole order was received twice.');
        } catch (ValidationException) {
        }
        $this->assertSame(10.0, (float) InventoryStock::where('product_id', $this->fg->id)->sum('quantity'));
        $this->assertEquals(70, $supplier->fresh()->current_balance);
    }

    public function test_process_costs_posted_from_two_screens_add_up_and_a_period_closes_once(): void
    {
        $stage = ProcessStage::create(['code' => 'S1', 'name' => 'العجن', 'sequence' => 1, 'product_id' => $this->fg->id, 'warehouse_id' => $this->warehouse->id]);
        $svc = app(ProcessCostingService::class);
        $period = $svc->openPeriod($stage, '2026-06-01', '2026-06-30');
        $other = ProcessCostPeriod::find($period->id);

        $svc->issueMaterials($period, [['product_id' => $this->a->id, 'quantity' => 10]]); // 100
        $svc->issueMaterials($other, [['product_id' => $this->a->id, 'quantity' => 20]]);  // 200, from a screen that still shows 0
        $this->assertSame(300.0, (float) $period->fresh()->added_mat);                     // was 200: the first 100 was overwritten
        $this->assertSame(300.0, $this->balance('wip'));

        $in = ['units_started' => 10, 'units_completed' => 10, 'units_closing_wip' => 0, 'closing_material_pct' => 0, 'closing_conversion_pct' => 0];
        $stale = ProcessCostPeriod::find($period->id);
        $svc->close($period, $in);
        try {
            $svc->close($stale, $in);
            $this->fail('The period was closed twice.');
        } catch (ValidationException) {
        }
        $this->assertSame(10.0, (float) InventoryStock::where('product_id', $this->fg->id)->sum('quantity'));
        $this->assertSame(0.0, $this->balance('wip'));
    }

    public function test_a_failed_check_is_not_accepted_whole_and_reported_scrap_keeps_its_kind(): void
    {
        $svc = app(ProductionService::class);
        QcPlan::create(['name' => 'فحص المنتج التام', 'product_id' => $this->fg->id, 'applies_to' => 'production', 'checks' => [['name' => 'الطول', 'type' => 'numeric', 'min' => 9.9, 'max' => 10.1]], 'is_active' => true]);
        $order = $this->order(10, false);
        $svc->issueRemaining($order); // 400
        $svc->receive($order, ['quantity' => 8, 'scrap_quantity' => 2]); // 2 normal scrap: the 8 carry the 400
        $inspection = QcInspection::firstOrFail();
        $quality = app(QualityService::class);

        try {
            $quality->complete($inspection, ['accepted' => 8, 'rejected' => 0, 'results' => $quality->evaluate($inspection->plan->checks, [0 => 10.5])]);
            $this->fail('A lot with a measurement outside its limits was accepted whole.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('accepted', $e->errors());
        }
        $this->assertSame('pending', $inspection->fresh()->result);

        $quality->complete($inspection, ['accepted' => 7, 'rejected' => 1, 'disposition' => 'scrap', 'results' => $quality->evaluate($inspection->plan->checks, [0 => 10.5])]);

        $this->assertSame(50.0, $this->balance('scrap_loss')); // one of the 8 units, at 50; was 3 units written off (the 2 normal ones too)
        $this->assertSame(7.0, (float) InventoryStock::where('product_id', $this->fg->id)->sum('quantity'));
        $this->assertSame(350.0, $this->productionValue());
        $this->assertSame(0.0, $this->balance('wip'));
        $this->assertLedgerBalanced();
        try {
            $quality->complete($inspection, ['accepted' => 7, 'rejected' => 1, 'disposition' => 'scrap']);
            $this->fail('The inspection was completed twice.');
        } catch (ValidationException) {
        }
    }

    // ------------------------------------------------------------ large plants

    public function test_issuing_all_remaining_materials_posts_one_entry(): void
    {
        $order = $this->order();
        $this->assertSame(400.0, app(ProductionService::class)->issueRemaining($order)); // 20 x 10 + 40 x 5
        $entries = JournalEntry::where('source_type', $order->getMorphClass())->where('source_id', $order->id)->get();
        $this->assertCount(1, $entries, 'one entry for the two materials');
        $this->assertSame(400.0, (float) $entries[0]->total_debit);
        $this->assertSame(400.0, $this->balance('wip'));
        $this->assertSame(400.0, (float) $order->fresh()->material_cost);
        $this->assertLedgerBalanced();
        // Nothing left: a second press posts nothing.
        $this->assertSame(0.0, app(ProductionService::class)->issueRemaining($order));
        $this->assertSame(1, JournalEntry::where('source_type', $order->getMorphClass())->where('source_id', $order->id)->count());
    }

    public function test_wip_and_summary_reports_are_worked_out_by_the_database(): void
    {
        $svc = app(ProductionService::class);
        $first = $this->order(10, false);
        $svc->issueRemaining($first); // 400 in WIP
        $second = $svc->release($svc->create(['product_id' => $this->fg->id, 'quantity' => 5, 'warehouse_id' => $this->warehouse->id]));
        $svc->issueRemaining($second); // 200 in WIP
        $svc->release($svc->create(['product_id' => $this->fg->id, 'quantity' => 1, 'warehouse_id' => $this->warehouse->id])); // nothing spent: not listed

        $reports = app(ManufacturingReports::class);
        $this->assertSame([400.0, 200.0], array_column($reports->wip(), 'wip'));
        $this->assertSame([$first->order_number], array_column($reports->wip(1), 'number'));
        $this->assertSame(600.0, $reports->wipTotal());

        $svc->receive($first->fresh(), ['quantity' => 10, 'scrap_quantity' => 0]);
        $svc->close($first->fresh());
        $svc->receive($second->fresh(), ['quantity' => 5, 'scrap_quantity' => 0]);
        DB::enableQueryLog();
        $summary = $reports->summary(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
        $this->assertCount(1, DB::getQueryLog(), 'one grouped query whatever the number of orders');
        DB::disableQueryLog();
        $this->assertSame(2, $summary['orders']);
        $this->assertSame([['product' => 'منتج تام', 'orders' => 2, 'quantity' => 15.0, 'scrap' => 0.0, 'cost' => 600.0, 'variance' => 0.0]], $summary['by_product']);
        $this->assertSame(600.0, $summary['totals']['cost']);
        $this->assertSame(0.0, $reports->wipTotal());
    }

    public function test_utilization_reads_every_work_centre_at_once(): void
    {
        $saw = WorkCenter::create(['code' => 'SAW', 'name' => 'منشار', 'type' => 'machine', 'capacity_hours_per_day' => 8, 'efficiency' => 100, 'labour_rate_per_hour' => 10, 'overhead_rate_per_hour' => 0]);
        $order = $this->order();
        $svc = app(ProductionService::class);
        $svc->logTime($order, ['work_center_id' => $this->press->id, 'minutes' => 120, 'date' => '2026-06-01']);
        $svc->logTime($order->fresh(), ['work_center_id' => $this->press->id, 'minutes' => 120, 'date' => '2026-06-02']);
        $svc->logTime($order->fresh(), ['work_center_id' => $saw->id, 'minutes' => 48, 'date' => '2026-06-02']);

        DB::enableQueryLog();
        $rows = collect(app(ManufacturingReports::class)->utilization(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-01')))->keyBy('code');
        $this->assertCount(2, DB::getQueryLog(), 'the centres and one sum for all of them');
        DB::disableQueryLog();
        $this->assertSame(120.0, $rows['PRS']['minutes']);
        $this->assertSame(25.0, $rows['PRS']['pct']); // 120 of 480
        // The last day of the period counts, whatever the database keeps in a date column.
        $both = collect(app(ManufacturingReports::class)->utilization(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-02')))->keyBy('code');
        $this->assertSame(240.0, $both['PRS']['minutes']);
        $this->assertSame(48.0, $both['SAW']['minutes']);
        $this->assertSame(0.0, $rows['SAW']['minutes']);
    }

    public function test_mrp_reads_only_the_items_it_plans_and_writes_suggestions_in_batches(): void
    {
        $low = collect(range(1, 12))->map(fn ($i) => tap($this->product("خام {$i}"))->update(['reorder_level' => 5, 'purchase_price' => 1]));
        collect(range(1, 12))->each(fn ($i) => $this->product("راكد {$i}")); // never demanded: not planned
        $this->bom();
        $this->fg->update(['reorder_level' => 3]);

        DB::enableQueryLog();
        $run = app(MrpService::class)->run(30);
        $log = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();
        $this->assertSame(1, $log->filter(fn ($q) => str_starts_with($q, 'insert into "mrp_suggestions"'))->count());
        $this->assertLessThan(30, $log->count());

        $rows = $run->suggestions()->get();
        $this->assertCount(13, $rows); // the 12 below their reorder level and the product to make; its materials are in stock
        $this->assertSame(['manufacture'], $rows->where('product_id', $this->fg->id)->pluck('type')->all());
        $this->assertSame(3.0, (float) $rows->firstWhere('product_id', $this->fg->id)->quantity);
        $this->assertSame($low->pluck('id')->sort()->values()->all(), $rows->where('type', 'purchase')->pluck('product_id')->sort()->values()->all());
        $this->assertSame($this->company->id, (int) $rows->first()->company_id);
        $this->assertSame('new', $rows->first()->status);
    }

    public function test_lists_come_a_page_at_a_time(): void
    {
        $bom = $this->bom();
        foreach (range(2, 4) as $v) {
            Bom::create(['product_id' => $this->fg->id, 'name' => "نسخة {$v}", 'version' => (string) $v, 'output_quantity' => 1, 'is_active' => true, 'is_default' => false])
                ->items()->create(['component_id' => $this->a->id, 'quantity' => 1]);
        }
        // 2 x 10 + 4 x 5 = 40 a unit, from one grouped query for the page
        $this->get(route('manufacturing.boms.index', ['per_page' => 2]))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Manufacturing/Boms/Index')
            ->where('boms.total', 4)->has('boms.data', 2)->where('boms.data.0.id', $bom->id)->where('boms.data.0.items_count', 2)->where('boms.data.0.unit_cost', 40));
        $this->get(route('manufacturing.boms.index', ['search' => 'نسخة 3']))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('boms.total', 1));

        $order = $this->order(10); // one operation at the press
        $this->get(route('manufacturing.shop-floor.index'))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Manufacturing/ShopFloor/Index')
            ->where('operations.total', 1)->where('operations.data.0.order_number', $order->order_number)->where('operations.data.0.product', 'منتج تام'));
        $this->get(route('manufacturing.shop-floor.index', ['search' => 'no-such-order']))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('operations.total', 0));

        $this->fg->update(['reorder_level' => 500]);
        $run = app(MrpService::class)->run(30);
        $this->get(route('manufacturing.mrp.index', ['run' => $run->id, 'per_page' => 1]))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Manufacturing/Mrp/Index')
            ->where('manufacture.total', 1)->where('purchases.total', 2)->has('purchases.data', 1));
        $this->get(route('manufacturing.routings.index'))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('routings.total', 1));
        $this->get(route('manufacturing.plans.index'))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('plans.total', 0));
        $this->get(route('manufacturing.dashboard'))->assertOk();
    }

    public function test_a_long_bill_of_materials_is_saved_in_batches_and_checked_at_once(): void
    {
        $parts = collect(range(1, 250))->map(fn ($i) => $this->product("جزء {$i}"));
        $payload = ['product_id' => $this->fg->id, 'name' => 'قائمة طويلة', 'version' => '1', 'is_default' => true, 'output_quantity' => 1, 'scrap_percent' => 0,
            'items' => $parts->map(fn ($p) => ['component_id' => $p->id, 'quantity' => 1, 'scrap_percent' => 0])->all()];
        DB::enableQueryLog();
        $this->post(route('manufacturing.boms.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThan(80, $queries, '250 lines used to cost more than 500 statements');
        $bom = Bom::where('name', 'قائمة طويلة')->firstOrFail();
        $this->assertSame(250, $bom->items()->count());
        $this->assertSame($this->company->id, (int) DB::table('bom_items')->where('bom_id', $bom->id)->value('company_id'));

        // An item of another company, or none at all, is refused.
        $other = Company::factory()->create();
        $foreign = DB::table('products')->insertGetId(['company_id' => $other->id, 'name_ar' => 'غريب', 'sku' => 'X-1', 'selling_price' => 1, 'purchase_price' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->post(route('manufacturing.boms.store'), ['items' => [['component_id' => $foreign, 'quantity' => 1]]] + $payload)->assertSessionHasErrors('items');
        // A loop two levels down is still refused.
        $sub = Bom::create(['product_id' => $parts[0]->id, 'name' => 'فرعية', 'output_quantity' => 1, 'is_active' => true, 'is_default' => true]);
        $sub->items()->create(['component_id' => $parts[1]->id, 'quantity' => 1]);
        Bom::create(['product_id' => $parts[1]->id, 'name' => 'أعمق', 'output_quantity' => 1, 'is_active' => true, 'is_default' => true])->items()->create(['component_id' => $this->a->id, 'quantity' => 1]);
        $this->put(route('manufacturing.boms.update', Bom::where('name', 'أعمق')->firstOrFail()), ['product_id' => $parts[1]->id, 'name' => 'أعمق', 'version' => '1', 'output_quantity' => 1, 'scrap_percent' => 0,
            'items' => [['component_id' => $this->fg->id, 'quantity' => 1]]])->assertSessionHasErrors('items');
    }

    public function test_planning_runs_in_the_background_and_the_page_follows_it(): void
    {
        $this->bom();
        $this->fg->update(['reorder_level' => 3]);

        // A queue worker is there: the page returns at once with a waiting run.
        Queue::fake();
        $this->post(route('manufacturing.mrp.run'), ['horizon_days' => 30])->assertRedirect();
        $run = MrpRun::firstOrFail();
        $this->assertSame('queued', $run->status);
        Queue::assertPushed(RunMrp::class, fn ($job) => $job->runId === $run->id && $job->companyId === $this->company->id);
        $this->get(route('manufacturing.mrp.index'))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('run.status', 'queued')->where('manufacture.total', 0));
        // A second press joins the run under way.
        $this->post(route('manufacturing.mrp.run'), ['horizon_days' => 60])->assertRedirect(route('manufacturing.mrp.index', ['run' => $run->id]));
        $this->assertSame(1, MrpRun::count());
        $this->getJson(route('manufacturing.mrp.status', $run))->assertOk()->assertJson(['status' => 'queued']);

        // The worker does it: once, even when the job is delivered twice.
        (new RunMrp($run->id, $this->company->id))->handle(app(TenantManager::class), app(MrpService::class));
        (new RunMrp($run->id, $this->company->id))->handle(app(TenantManager::class), app(MrpService::class));
        $this->assertSame('done', $run->fresh()->status);
        $this->assertNotNull($run->fresh()->finished_at);
        $this->assertSame(1, $run->suggestions()->count());
        $this->getJson(route('manufacturing.mrp.status', $run))->assertOk()->assertJson(['status' => 'done', 'suggestions' => 1]);
        $this->assertSame($this->company->id, (int) app(TenantManager::class)->getTenantId());

        // No worker at all (a small install): after a while the page works the run out itself.
        $this->post(route('manufacturing.mrp.run'), ['horizon_days' => 30])->assertRedirect();
        $second = MrpRun::latest('id')->firstOrFail();
        $this->assertSame('queued', $second->status);
        Carbon::setTestNow(now()->addSeconds(80));
        $this->getJson(route('manufacturing.mrp.status', $second))->assertOk()->assertJson(['status' => 'done']);

        // A run a dead worker left half way is closed, so that planning can be asked for again.
        $stuck = MrpRun::create(['run_date' => now()->toDateString(), 'horizon_days' => 30, 'status' => 'running', 'started_at' => now()->subHour()]);
        $this->getJson(route('manufacturing.mrp.status', $stuck))->assertOk()->assertJson(['status' => 'failed']);
        $this->assertNull(app(MrpService::class)->active());
    }

    public function test_list_search_finds_what_starts_with_the_text_first_and_anything_holding_it_otherwise(): void
    {
        $order = $this->order(); // of «منتج تام»
        $other = $this->product('باب خشب');
        $bom = Bom::create(['product_id' => $other->id, 'name' => 'قائمة الباب', 'output_quantity' => 1, 'is_active' => true, 'is_default' => true]);
        $bom->items()->create(['component_id' => $this->a->id, 'quantity' => 1]);
        $door = app(ProductionService::class)->create(['product_id' => $other->id, 'quantity' => 1, 'warehouse_id' => $this->warehouse->id]);
        $find = fn (string $text) => $this->get(route('manufacturing.orders.index', ['search' => $text]));

        // The start of the number or of the product's name.
        $find(substr($order->order_number, 0, -1))->assertInertia(fn (AssertableInertia $p) => $p->where('orders.total', 2));
        $find('باب')->assertInertia(fn (AssertableInertia $p) => $p->where('orders.total', 1)->where('orders.data.0.id', $door->id));
        // Nothing starts with it: the text is looked for inside the values, as before.
        $find(substr($order->order_number, -3))->assertInertia(fn (AssertableInertia $p) => $p->where('orders.total', 1)->where('orders.data.0.id', $order->id));
        $find('خشب')->assertInertia(fn (AssertableInertia $p) => $p->where('orders.total', 1)->where('orders.data.0.id', $door->id));
        $find('لا يوجد')->assertInertia(fn (AssertableInertia $p) => $p->where('orders.total', 0));
        $this->get(route('manufacturing.boms.index', ['search' => 'خشب']))->assertInertia(fn (AssertableInertia $p) => $p->where('boms.total', 1)->where('boms.data.0.id', $bom->id));
        $this->get(route('manufacturing.shop-floor.index', ['search' => substr($order->order_number, -3)]))->assertInertia(fn (AssertableInertia $p) => $p->where('operations.total', 1));
    }

    // ------------------------------------------------------------ time-phased planning (today is Monday 2026-06-01)

    protected function sale(Product $product, float $qty, string $date): void
    {
        $customer = Customer::firstOrCreate(['name' => 'عميل التخطيط'], ['customer_type' => 'individual', 'status' => 'active']);
        $so = DB::table('sales_orders')->insertGetId(['company_id' => $this->company->id, 'customer_id' => $customer->id, 'order_number' => 'SO-'.uniqid(), 'order_date' => '2026-06-01', 'delivery_date' => $date, 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sales_order_items')->insert(['company_id' => $this->company->id, 'sales_order_id' => $so, 'product_id' => $product->id, 'item_name' => 'بند', 'quantity' => $qty, 'delivered_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<int, array{0: float, 1: string, 2: string, 3: bool}> quantity, order/start day, due day, late */
    protected function planned(MrpRun $run, Product $product, string $action = 'new'): array
    {
        return $run->suggestions()->where('product_id', $product->id)->where('action', $action)->orderBy('due_date')->orderBy('id')->get()
            ->map(fn ($s) => [(float) $s->quantity, $s->need_date->toDateString(), $s->due_date->toDateString(), $s->is_late])->all();
    }

    public function test_needs_are_planned_period_by_period_with_their_lead_time(): void
    {
        $x = tap($this->product('مادة مشتراة'))->update(['lead_time_days' => 5]);
        $this->sale($x, 10, '2026-06-10');
        $this->sale($x, 20, '2026-06-12'); // the same week
        $this->sale($x, 15, '2026-06-24'); // two weeks later
        $mrp = app(MrpService::class);

        // By week: one order per week, due on the week's first need and placed five days before it.
        $this->assertSame([[30.0, '2026-06-05', '2026-06-10', false], [15.0, '2026-06-19', '2026-06-24', false]], $this->planned($mrp->run(30), $x));
        // By day: each day of need on its own.
        $this->assertSame([[10.0, '2026-06-05', '2026-06-10', false], [20.0, '2026-06-07', '2026-06-12', false], [15.0, '2026-06-19', '2026-06-24', false]], $this->planned($mrp->run(30, null, 'day'), $x));

        // Needed sooner than the lead time allows: ordered today and flagged late.
        $y = tap($this->product('مادة مستعجلة'))->update(['lead_time_days' => 5]);
        $this->sale($y, 5, '2026-06-03');
        $this->assertSame([[5.0, '2026-06-01', '2026-06-03', true]], $this->planned($mrp->run(30), $y));
    }

    public function test_stock_covers_the_early_need_and_only_the_later_shortage_is_ordered(): void
    {
        $z = $this->product('مادة متوفرة');
        $this->stock($z, 12, 1);
        $this->sale($z, 10, '2026-06-10');
        $this->sale($z, 10, '2026-06-24');
        $run = app(MrpService::class)->run(30);
        $this->assertSame([[8.0, '2026-06-24', '2026-06-24', false]], $this->planned($run, $z));
        $row = $run->suggestions()->where('product_id', $z->id)->first();
        $this->assertSame([10.0, 2.0], [(float) $row->gross_demand, (float) $row->on_hand], 'the week\'s need against what the earlier week left');

        // A reorder quantity is the least that is ordered.
        $lot = tap($this->product('مادة بحد طلب'))->update(['reorder_level' => 5, 'reorder_quantity' => 50]);
        $this->assertSame([[50.0, '2026-06-01', '2026-06-01', false]], $this->planned(app(MrpService::class)->run(30), $lot));
    }

    public function test_supply_arriving_after_it_is_needed_is_brought_forward_not_ordered_again(): void
    {
        $w = $this->product('مادة في الطريق');
        $this->sale($w, 10, '2026-06-10');
        $supplier = Supplier::create(['name' => 'مورد']);
        $po = DB::table('purchase_orders')->insertGetId(['company_id' => $this->company->id, 'supplier_id' => $supplier->id, 'order_number' => 'PO-77', 'order_date' => '2026-06-01', 'expected_delivery_date' => '2026-06-25', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $line = DB::table('purchase_order_items')->insertGetId(['company_id' => $this->company->id, 'purchase_order_id' => $po, 'product_id' => $w->id, 'item_name' => 'بند', 'quantity' => 10, 'received_quantity' => 0, 'unit_price' => 1, 'total' => 10, 'created_at' => now(), 'updated_at' => now()]);

        $run = app(MrpService::class)->run(30);
        $this->assertSame([], $this->planned($run, $w), 'nothing more is bought');
        $this->assertSame([[10.0, '2026-06-25', '2026-06-10', false]], $this->planned($run, $w, 'expedite'));
        $this->assertSame('PO-77', $run->suggestions()->where('action', 'expedite')->value('reference'));

        // The order on its way covers part of the need only: that part is brought forward, the rest bought.
        DB::table('purchase_order_items')->where('id', $line)->update(['quantity' => 6]);
        $run = app(MrpService::class)->run(30);
        $this->assertSame([[6.0, '2026-06-25', '2026-06-10', false]], $this->planned($run, $w, 'expedite'));
        $this->assertSame([[4.0, '2026-06-10', '2026-06-10', false]], $this->planned($run, $w));
        // Arriving in time, it is simply counted.
        DB::table('purchase_orders')->where('id', $po)->update(['expected_delivery_date' => '2026-06-08']);
        $run = app(MrpService::class)->run(30);
        $this->assertSame([], $this->planned($run, $w, 'expedite'));
        $this->assertSame([[4.0, '2026-06-10', '2026-06-10', false]], $this->planned($run, $w));

        // A line to bring forward is not turned into a document; the page lists it apart.
        $expedite = app(MrpService::class)->run(30);
        DB::table('purchase_orders')->where('id', $po)->update(['expected_delivery_date' => '2026-06-25']);
        $run = app(MrpService::class)->run(30);
        $id = $run->suggestions()->where('action', 'expedite')->value('id');
        try {
            app(MrpService::class)->convertToPurchaseRequest([$id]);
            $this->fail('a line to bring forward was converted');
        } catch (ValidationException) {
        }
        $this->get(route('manufacturing.mrp.index', ['run' => $run->id]))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('expedite.total', 1)->where('purchases.total', 1)->where('expedite.data.0.reference', 'PO-77'));
    }

    public function test_components_are_needed_the_day_their_parent_starts(): void
    {
        $this->bom(); // 2 of A and 4 of B a unit
        $this->fg->update(['lead_time_days' => 4]);
        $this->a->update(['lead_time_days' => 3]);
        InventoryStock::where('product_id', $this->a->id)->update(['quantity' => 0]);
        $this->sale($this->fg, 10, '2026-06-20');

        $mrp = app(MrpService::class);
        $run = $mrp->run(30);
        $this->assertSame([[10.0, '2026-06-16', '2026-06-20', false]], $this->planned($run, $this->fg)); // started four days before delivery
        $this->assertSame([[20.0, '2026-06-13', '2026-06-16', false]], $this->planned($run, $this->a)); // in stock the day production starts
        $this->assertSame([], $this->planned($run, $this->b)); // 40 of 200 in stock

        $order = $mrp->convertToProductionOrder($run->suggestions()->where('product_id', $this->fg->id)->first(), $this->warehouse->id);
        $this->assertSame(['2026-06-16', '2026-06-20'], [$order->planned_start->toDateString(), $order->planned_end->toDateString()]);
        $request = $mrp->convertToPurchaseRequest([$run->suggestions()->where('product_id', $this->a->id)->value('id')]);
        $this->assertSame('2026-06-16', Carbon::parse($request->required_date)->toDateString());
        // Planned again, what was converted is on its way for those same days: nothing is asked twice.
        $this->assertSame(0, $mrp->run(30)->suggestions()->count());

        // The page takes the grouping and keeps it on the run.
        Queue::fake();
        $this->post(route('manufacturing.mrp.run'), ['horizon_days' => 30, 'bucket' => 'day'])->assertRedirect();
        $this->assertSame('day', MrpRun::latest('id')->first()->bucket);
    }

    // ------------------------------------------------------------ standard costing

    /** The product kept at standard: 2 of A at 10, 4 of B at 5 and six minutes at the press (60 + 30 an hour) = 40 + 6 + 3. */
    protected function standardProduct(): Bom
    {
        $bom = $this->bom();
        $routing = Routing::create(['code' => 'R-STD', 'name' => 'مسار']);
        $routing->operations()->create(['seq' => 10, 'name' => 'كبس', 'work_center_id' => $this->press->id, 'setup_minutes' => 0, 'run_minutes' => 6]);
        $bom->update(['routing_id' => $routing->id]);
        $this->fg->update(['costing_method' => 'standard']);

        return $bom;
    }

    public function test_the_standard_cost_is_rolled_up_from_the_bill_of_materials_and_routing_level_by_level(): void
    {
        $this->standardProduct();
        $set = tap($this->product('طقم'))->update(['costing_method' => 'standard']);
        Bom::create(['product_id' => $set->id, 'name' => 'قائمة الطقم', 'output_quantity' => 1, 'is_active' => true, 'is_default' => true])->items()->create(['component_id' => $this->fg->id, 'quantity' => 2]);
        $actual = $this->product('منتج بالفعلي');
        Bom::create(['product_id' => $actual->id, 'name' => 'قائمة', 'output_quantity' => 1, 'is_active' => true, 'is_default' => true])->items()->create(['component_id' => $this->a->id, 'quantity' => 1]);

        $this->assertSame(2, app(StandardCostService::class)->rollUp());
        $fg = $this->fg->fresh();
        $this->assertSame([40.0, 6.0, 3.0, 49.0], [(float) $fg->standard_material_cost, (float) $fg->standard_labour_cost, (float) $fg->standard_overhead_cost, (float) $fg->standard_cost]);
        $this->assertSame(98.0, (float) $set->fresh()->standard_cost, 'two of the product at its new standard');
        $this->assertSame(0.0, (float) $actual->fresh()->standard_cost, 'an item at actual cost has no standard');

        $this->post(route('manufacturing.boms.standard-costs'))->assertRedirect()->assertSessionHas('success');
    }

    public function test_an_order_at_standard_puts_goods_in_stock_at_standard_and_splits_its_variance_by_cause(): void
    {
        $this->standardProduct();
        $svc = app(ProductionService::class);
        // No standard yet: the order is not released.
        $draft = $svc->create(['product_id' => $this->fg->id, 'quantity' => 10, 'warehouse_id' => $this->warehouse->id]);
        try {
            $svc->release($draft);
            $this->fail('released without a standard');
        } catch (ValidationException) {
        }
        app(StandardCostService::class)->rollUp(); // 49 a unit
        $order = $svc->release($draft->fresh());
        $this->assertSame(49.0, (float) $order->standard_unit_cost);
        $this->assertSame([10.0, 5.0], $order->materials()->orderBy('id')->get()->map(fn ($m) => (float) $m->standard_unit_cost)->all());

        // B now costs 6 on average (price), two more of A are drawn (usage), and the press takes 70 minutes for 60 (conversion).
        $this->stock($this->b, 200, 7);
        $this->assertSame(440.0, $svc->issueRemaining($order)); // 20 x 10 + 40 x 6
        $svc->issueMaterial($order->fresh(), $order->materials()->where('product_id', $this->a->id)->first(), 2); // + 20
        $svc->logTime($order->fresh(), ['work_center_id' => $this->press->id, 'minutes' => 70, 'date' => '2026-06-01']); // 70 + 35
        $receipt = $svc->receive($order->fresh(), ['quantity' => 10, 'scrap_quantity' => 0]);

        $this->assertSame([49.0, 490.0], [(float) $receipt->unit_cost, (float) $receipt->total_cost]);
        $this->assertSame(49.0, round((float) $this->fg->fresh()->average_cost, 4), 'finished goods are valued at standard, not at what the order cost');
        $this->assertSame(75.0, $order->fresh()->wipBalance()); // 460 + 105 spent, 490 transferred

        $closed = $svc->close($order->fresh())->fresh();
        $this->assertSame(75.0, (float) $closed->variance);
        $this->assertSame([40.0, 20.0, 15.0, 0.0], [(float) $closed->variance_material_price, (float) $closed->variance_material_usage, (float) $closed->variance_conversion, (float) $closed->variance_other]);
        $this->assertSame(0.0, $this->balance('wip'));
        $this->assertLedgerBalanced();

        // Cheaper than standard: the goods still go in at 49 and the variance is favourable (negative).
        $second = $svc->release($svc->create(['product_id' => $this->fg->id, 'quantity' => 10, 'warehouse_id' => $this->warehouse->id]));
        $issued = $svc->issueRemaining($second);
        $svc->receive($second->fresh(), ['quantity' => 10, 'scrap_quantity' => 0]);
        $closedSecond = $svc->close($second->fresh())->fresh();
        $this->assertSame(round($issued - 490, 2), (float) $closedSecond->variance);
        $this->assertLessThan(0, (float) $closedSecond->variance_conversion, 'no time was logged: 90 of standard labour and overhead were not spent');
        $this->assertSame(0.0, $this->balance('wip'));
        $this->assertLedgerBalanced();

        // The report adds the closed orders up by product and cause; the order's page shows its own.
        $rows = app(ManufacturingReports::class)->variances(Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));
        $this->assertCount(1, $rows);
        $this->assertSame([2, 20.0, 980.0], [$rows[0]['orders'], $rows[0]['quantity'], $rows[0]['standard']]);
        $this->assertSame(round(75 + (float) $closedSecond->variance, 2), $rows[0]['variance']);
        $this->assertSame($rows[0]['variance'], round($rows[0]['material_price'] + $rows[0]['material_usage'] + $rows[0]['conversion'] + $rows[0]['other'], 2));
        $this->get(route('manufacturing.reports.index', ['report' => 'variances', 'from' => '2026-06-01', 'to' => '2026-06-30']))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('data', 1));
        $this->get(route('manufacturing.orders.show', $closed))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('sheet.standard.unit_cost', 49)->where('sheet.standard.material_usage', 20));
    }

    public function test_an_item_at_actual_cost_is_costed_as_before(): void
    {
        $order = $this->order();
        $this->assertNull($order->standard_unit_cost);
        $svc = app(ProductionService::class);
        $svc->issueRemaining($order);
        $receipt = $svc->receive($order->fresh(), ['quantity' => 10, 'scrap_quantity' => 0]);
        $this->assertGreaterThanOrEqual(400.0, (float) $receipt->total_cost, 'what the order cost, not a standard');
        $closed = $svc->close($order->fresh())->fresh();
        $this->assertSame([0.0, 0.0, 0.0, 0.0], [(float) $closed->variance_material_price, (float) $closed->variance_material_usage, (float) $closed->variance_conversion, (float) $closed->variance_other]);
        $this->assertNull(app(ManufacturingReports::class)->costSheet($closed)['standard']);
    }

    // ------------------------------------------------------------ traceability

    public function test_a_lot_is_traced_back_to_its_materials_and_forward_to_its_customers(): void
    {
        $stock = app(StockService::class);
        $resin = tap($this->product('راتنج'))->update(['tracking' => 'batch']);
        $stock->receive(['product_id' => $resin->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 10, 'unit_cost' => 3, 'type' => 'purchase', 'batch_number' => 'L-1', 'reference' => 'PINV-1']);
        $chip = tap($this->product('شريحة'))->update(['tracking' => 'serial']);
        $stock->receive(['product_id' => $chip->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 3, 'unit_cost' => 20, 'type' => 'purchase', 'serials' => ['S1', 'S2', 'S3'], 'reference' => 'PINV-2']);
        $this->fg->update(['tracking' => 'batch']);
        $bom = Bom::create(['product_id' => $this->fg->id, 'name' => 'قائمة متتبَّعة', 'output_quantity' => 1, 'is_active' => true, 'is_default' => true]);
        $bom->items()->create(['component_id' => $resin->id, 'quantity' => 2]);
        $bom->items()->create(['component_id' => $chip->id, 'quantity' => 1]);
        $bom->items()->create(['component_id' => $this->b->id, 'quantity' => 1]); // not tracked
        $svc = app(ProductionService::class);
        $order = $svc->release($svc->create(['product_id' => $this->fg->id, 'quantity' => 2, 'warehouse_id' => $this->warehouse->id]));
        $svc->issueRemaining($order); // 4 of L-1, S1 and S2, 2 of B
        $svc->returnMaterial($order->fresh(), $order->materials()->where('product_id', $resin->id)->first(), 1); // 3 of L-1 used
        $svc->receive($order->fresh(), ['quantity' => 2, 'batch_number' => 'FG-B1']);
        $stock->issue(['product_id' => $this->fg->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 1, 'type' => 'sale', 'reference' => 'INV-9']);

        $trace = app(TraceabilityService::class);
        $find = fn (string $number) => collect($trace->search($number))->firstOrFail();

        // Backwards from the finished batch: the order that made it, what it consumed, and where that was bought.
        $made = $trace->trace('batch', $find('FG-B1')['id']);
        $this->assertSame(['FG-B1', 1.0], [$made['lot']['number'], $made['lot']['on_hand']]);
        $this->assertCount(1, $made['origin']);
        $from = $made['origin'][0];
        $this->assertSame(['production_in', $order->order_number, 2.0], [$from['type'], $from['reference'], $from['quantity']]);
        $this->assertSame(route('manufacturing.orders.show', $order->id), $from['url']);
        $inputs = collect($from['children'])->keyBy(fn ($c) => $c['lot']['number'] ?? $c['product']);
        $this->assertEqualsCanonicalizing(['L-1', 'S1', 'S2', 'خام ب'], $inputs->keys()->all());
        $this->assertSame(3.0, $inputs['L-1']['quantity'], 'what was issued less what was returned');
        $this->assertNull($inputs['خام ب']['lot'], 'an item without tracking is named, not traced');
        $this->assertSame(['purchase', 'PINV-1'], [$inputs['L-1']['children'][0]['type'], $inputs['L-1']['children'][0]['reference']]);
        $this->assertSame('PINV-2', $inputs['S1']['children'][0]['reference']);

        // Forwards from the raw batch: the order that used it, the batch it became, and the sale of that.
        $used = $trace->trace('batch', $find('L-1')['id']);
        $this->assertCount(1, $used['usage']);
        $this->assertSame(['production_out', 3.0], [$used['usage'][0]['type'], $used['usage'][0]['quantity']]);
        $output = $used['usage'][0]['children'][0];
        $this->assertSame(['FG-B1', 2.0], [$output['lot']['number'], $output['quantity']]);
        $this->assertSame(['sale', 'INV-9', 1.0], [$output['children'][0]['type'], $output['children'][0]['reference'], $output['children'][0]['quantity']]);
        // A serial component the same way.
        $serial = $trace->trace('serial', $find('S2')['id']);
        $this->assertSame('FG-B1', $serial['usage'][0]['children'][0]['lot']['number']);
        $this->assertSame([], $trace->trace('serial', $find('S3')['id'])['usage'], 'S3 never left the warehouse');

        // The page: the lot found is traced at once; an unknown number finds nothing.
        $this->get(route('manufacturing.trace.index', ['q' => 'FG-B1']))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Manufacturing/Trace/Index')
            ->where('trace.lot.number', 'FG-B1')->has('trace.origin', 1)->has('trace.usage', 1));
        $this->get(route('manufacturing.trace.index', ['q' => 'S']))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('matches', 3)->where('trace', null));
        $this->get(route('manufacturing.trace.index', ['q' => 'none']))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('matches', 0)->where('trace', null));
    }

    public function test_a_sold_serial_still_knows_the_order_that_made_it(): void
    {
        $stock = app(StockService::class);
        $this->fg->update(['tracking' => 'serial']);
        $this->bom();
        $svc = app(ProductionService::class);
        $order = $svc->release($svc->create(['product_id' => $this->fg->id, 'quantity' => 2, 'warehouse_id' => $this->warehouse->id]));
        $svc->issueRemaining($order);
        $svc->receive($order->fresh(), ['quantity' => 2, 'serials' => 'U-1 U-2']);
        // Sold: the serial itself now remembers the sale only.
        $stock->issue(['product_id' => $this->fg->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 1, 'type' => 'sale', 'reference' => 'INV-5', 'serials' => ['U-1']]);

        $unit = ProductSerial::where('serial_number', 'U-1')->firstOrFail();
        $story = app(TraceabilityService::class)->trace('serial', $unit->id);
        $this->assertSame(['production_in', $order->order_number], [$story['origin'][0]['type'], $story['origin'][0]['reference']]);
        $this->assertEqualsCanonicalizing(['خام أ', 'خام ب'], array_column($story['origin'][0]['children'], 'product'));
        $this->assertSame(['sale', 'INV-5'], [$story['usage'][0]['type'], $story['usage'][0]['reference']]);
        $this->assertSame(2, DB::table('product_serial_events')->where('product_serial_id', $unit->id)->count());
    }

    // ------------------------------------------------------------ projected balance

    public function test_a_run_keeps_the_projected_balance_of_every_item_period_by_period(): void
    {
        $this->bom();
        $this->fg->update(['lead_time_days' => 7]);
        $this->sale($this->fg, 30, '2026-06-17');
        // Twenty units of the first material are on order for the week after it is needed.
        $purchases = app(PurchaseCycleService::class);
        $supplier = Supplier::create(['name' => 'مورد', 'status' => 'active']);
        $purchases->createOrder(['supplier_id' => $supplier->id, 'warehouse_id' => $this->warehouse->id, 'order_date' => '2026-06-01', 'expected_delivery_date' => '2026-06-22', 'submit' => true],
            [['product_id' => $this->a->id, 'item_name' => 'خام أ', 'quantity' => 20, 'unit_price' => 10, 'tax_rate' => 15]]);

        $run = app(MrpService::class)->run(30, null, 'week');
        $cells = fn (Product $p) => DB::table('mrp_periods')->where('mrp_run_id', $run->id)->where('product_id', $p->id)->orderBy('period')->get()
            ->mapWithKeys(fn ($r) => [substr($r->period, 0, 10) => [(float) $r->demand, (float) $r->receipts, (float) $r->planned, (float) $r->planned_release, (float) $r->balance]])->all();

        // The product: 30 needed in the week of 13 June and made for it, started a week earlier.
        $this->assertSame(['2026-06-06' => [0.0, 0.0, 0.0, 30.0, 0.0], '2026-06-13' => [30.0, 0.0, 30.0, 0.0, 0.0]], $cells($this->fg));
        // Material A (100 in stock): 60 are drawn when the product starts; the purchase order arrives two weeks later.
        $this->assertSame(['2026-06-06' => [60.0, 0.0, 0.0, 0.0, 40.0], '2026-06-20' => [0.0, 20.0, 0.0, 0.0, 60.0]], $cells($this->a));
        // Material B (200 in stock): 120 drawn, nothing ordered.
        $this->assertSame(['2026-06-06' => [120.0, 0.0, 0.0, 0.0, 80.0]], $cells($this->b));

        $this->get(route('manufacturing.mrp.projection', $run))->assertOk()->assertInertia(fn ($page) => $page->component('Manufacturing/Mrp/Projection')
            ->where('hasGrid', true)->where('columns', ['2026-06-06', '2026-06-13', '2026-06-20'])->has('items.data', 3));
        $this->get(route('manufacturing.mrp.projection', ['run' => $run->id, 'only' => 'planned']))->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 1)->where('items.data.0.id', $this->fg->id)->where('items.data.0.opening', 0)->where('items.data.0.periods.2026-06-13.planned', 30));
        $this->get(route('manufacturing.mrp.projection', ['run' => $run->id, 'search' => 'خام']))->assertOk()->assertInertia(fn ($page) => $page->has('items.data', 2));
    }

    // ------------------------------------------------------------ quality dispositions

    public function test_reworked_units_stay_in_wip_and_the_order_gets_a_rework_operation(): void
    {
        $svc = app(ProductionService::class);
        QcPlan::create(['name' => 'فحص المنتج التام', 'product_id' => $this->fg->id, 'applies_to' => 'production', 'checks' => [['name' => 'الشكل', 'type' => 'passfail']], 'is_active' => true]);
        $order = $this->order(10, false);
        $svc->issueRemaining($order);
        $svc->receive($order, ['quantity' => 10]);
        $inspection = QcInspection::firstOrFail();
        $quality = app(QualityService::class);

        try {
            $quality->complete($inspection, ['accepted' => 8, 'rejected' => 2, 'disposition' => 'return']);
            $this->fail('production rejects do not go back to a supplier');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('disposition', $e->errors());
        }

        $done = $quality->complete($inspection, ['accepted' => 7, 'rejected' => 1, 'rework' => 2, 'disposition' => 'rework', 'rework_work_center_id' => $this->press->id, 'rework_minutes' => 45]);
        $this->assertSame(['partial', 'rework'], [$done->result, $done->disposition]);
        $this->assertSame(7.0, (float) InventoryStock::where('product_id', $this->fg->id)->sum('quantity'));
        $this->assertSame(7.0, (float) $order->fresh()->received_quantity);
        $this->assertSame('in_progress', $order->fresh()->status);
        $operation = $order->operations()->findOrFail($done->rework_operation_id);
        $this->assertStringContainsString($inspection->inspection_number, $operation->name);
        $this->assertSame([$this->press->id, 45.0, 'pending'], [$operation->work_center_id, (float) $operation->planned_minutes, $operation->status]);
        $this->assertSame(120.0, $this->balance('wip')); // 3 of 10 x 40 still on the order
        $this->assertSame(0.0, $this->balance('scrap_loss'));

        // The three units come back once fixed, through an inspection of their own.
        $svc->receive($order->fresh(), ['quantity' => 3]);
        $this->assertSame(2, QcInspection::count());
        $this->assertLedgerBalanced();
    }

    public function test_goods_received_under_a_purchase_plan_are_inspected_and_rejects_go_back_to_the_supplier(): void
    {
        $purchases = app(PurchaseCycleService::class);
        $supplier = Supplier::create(['name' => 'مورد الخام', 'status' => 'active']);
        QcPlan::create(['name' => 'فحص الخام', 'product_id' => $this->a->id, 'applies_to' => 'purchase', 'checks' => [['name' => 'المظهر', 'type' => 'passfail']], 'is_active' => true]);
        $order = $purchases->createOrder(
            ['supplier_id' => $supplier->id, 'warehouse_id' => $this->warehouse->id, 'order_date' => '2026-06-01', 'submit' => true],
            [['product_id' => $this->a->id, 'item_name' => 'خام أ', 'quantity' => 10, 'unit_price' => 50, 'tax_rate' => 15], ['product_id' => $this->b->id, 'item_name' => 'خام ب', 'quantity' => 5, 'unit_price' => 5, 'tax_rate' => 15]],
        );
        $lines = $order->items->map(fn ($i) => ['purchase_order_item_id' => $i->id, 'quantity' => (float) $i->quantity])->all();
        $receipt = $purchases->receive($order, ['receipt_date' => '2026-06-01'], $lines);

        // Only the item under a plan is inspected; the goods are in stock meanwhile.
        $this->assertSame(1, QcInspection::count());
        $inspection = QcInspection::firstOrFail();
        $item = $receipt->items()->where('product_id', $this->a->id)->firstOrFail();
        $quality = app(QualityService::class);
        $this->assertSame(['purchase', $item->id, 10.0, 'pending'], [$quality->kind($inspection), $inspection->source_id, (float) $inspection->inspected_quantity, $inspection->result]);
        $this->assertSame(110.0, (float) InventoryStock::where('product_id', $this->a->id)->sum('quantity'));
        $received = abs($this->balance('grni'));
        $this->assertSame(525.0, $received);

        try {
            $quality->complete($inspection, ['accepted' => 6, 'rejected' => 4, 'disposition' => 'scrap']);
            $this->fail('purchase rejects are returned, not scrapped here');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('disposition', $e->errors());
        }

        $done = $quality->complete($inspection, ['accepted' => 6, 'rejected' => 4]);
        $this->assertSame(['partial', 'return', 200.0], [$done->result, $done->disposition, (float) $done->return_value]);
        $this->assertSame(106.0, (float) InventoryStock::where('product_id', $this->a->id)->sum('quantity'));
        $this->assertSame(325.0, abs($this->balance('grni')));
        $this->assertSame(4.0, (float) $item->fresh()->returned_quantity);
        $this->assertSame(1, StockMovement::where('type', 'purchase_return')->where('reference', $inspection->inspection_number)->count());
        // The order line is open again for the replacement.
        $poItem = $order->items()->where('product_id', $this->a->id)->firstOrFail();
        $this->assertSame([6.0, 'partially_received'], [(float) $poItem->received_quantity, $order->fresh()->status]);
        $this->assertLedgerBalanced();

        // What went back is neither invoiced nor taken out a second time.
        try {
            $purchases->invoiceReceipts(['supplier_id' => $supplier->id, 'invoice_date' => '2026-06-01'], [['goods_receipt_item_id' => $item->id, 'quantity' => 7, 'unit_price' => 50]]);
            $this->fail('only six units are left to invoice');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }
        try {
            app(DocumentCancellation::class)->goodsReceipt($receipt, 'خطأ');
            $this->fail('a receipt partly returned is not cancelled');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('receipt', $e->errors());
        }

        $this->get(route('manufacturing.inspections.show', $inspection))->assertOk()->assertInertia(fn ($page) => $page->where('kind', 'purchase')->where('from.number', $receipt->receipt_number));
        $this->get(route('purchases.receipts.show', $receipt))->assertOk()->assertInertia(fn ($page) => $page->has('inspections', 1));
        $this->get(route('manufacturing.inspections.index', ['source' => 'purchase']))->assertOk()->assertInertia(fn ($page) => $page->has('inspections.data', 1));
    }

    // ------------------------------------------------------------ finite scheduling

    /** A released order of the pressed product: 6 minutes a unit at the press (480 minutes a day). */
    protected function pressOrder(float $qty, int $priority, ?string $due): ProductionOrder
    {
        $bom = Bom::where('product_id', $this->fg->id)->first();
        if (! $bom) {
            $bom = $this->bom();
            $r = Routing::create(['code' => 'R1', 'name' => 'مسار']);
            $r->operations()->create(['seq' => 10, 'name' => 'كبس', 'work_center_id' => $this->press->id, 'setup_minutes' => 0, 'run_minutes' => 6]);
            $bom->update(['routing_id' => $r->id]);
        }
        $svc = app(ProductionService::class);

        return $svc->release($svc->create(['product_id' => $this->fg->id, 'quantity' => $qty, 'warehouse_id' => $this->warehouse->id, 'planned_start' => '2026-06-01', 'planned_end' => $due, 'priority' => $priority]));
    }

    public function test_orders_share_a_work_centre_within_its_daily_capacity_the_most_urgent_first(): void
    {
        $normal = $this->pressOrder(100, 3, '2026-06-02');   // 600 minutes, entered first
        $urgent = $this->pressOrder(100, 1, '2026-06-03');   // 600 minutes, more urgent
        $done = app(FiniteScheduler::class)->run();
        $this->assertSame(['orders' => 2, 'operations' => 2, 'late' => 1, 'unscheduled' => 0], $done);

        // The urgent order takes Monday and part of Tuesday; the other waits for what is left.
        $this->assertSame(['2026-06-01', '2026-06-02'], [$urgent->fresh()->scheduled_start->toDateString(), $urgent->fresh()->scheduled_end->toDateString()]);
        $this->assertSame(['2026-06-02', '2026-06-03'], [$normal->fresh()->scheduled_start->toDateString(), $normal->fresh()->scheduled_end->toDateString()]);
        $perDay = DB::table('production_schedule_slots')->groupBy('date')->selectRaw('date, SUM(minutes) as m')->pluck('m', 'date')->mapWithKeys(fn ($m, $d) => [substr($d, 0, 10) => (float) $m])->all();
        $this->assertSame(['2026-06-01' => 480.0, '2026-06-02' => 480.0, '2026-06-03' => 240.0], $perDay);
        $op = $normal->operations()->first();
        $this->assertSame(['2026-06-02', '2026-06-03'], [$op->planned_date->toDateString(), $op->planned_end_date->toDateString()]);

        $late = app(FiniteScheduler::class)->late();
        $this->assertCount(1, $late);
        $this->assertSame([$normal->order_number, 1], [$late[0]['number'], $late[0]['days_late']]);

        // Scheduling again starts from scratch: nothing is counted twice.
        app(FiniteScheduler::class)->run();
        $this->assertSame(1200.0, (float) DB::table('production_schedule_slots')->sum('minutes'));
    }

    public function test_the_schedule_skips_the_weekend_and_the_capacity_screen_reads_it(): void
    {
        $order = $this->pressOrder(600, 3, null); // 3600 minutes: seven and a half days at the press
        app(FiniteScheduler::class)->run();
        $this->assertSame(0, DB::table('production_schedule_slots')->where(fn ($q) => $q->where('date', 'like', '2026-06-05%')->orWhere('date', 'like', '2026-06-06%'))->count());
        $this->assertSame('2026-06-10', $order->fresh()->scheduled_end->toDateString()); // Mon-Thu, Sun-Tue, half of Wednesday
        $this->assertSame([], app(FiniteScheduler::class)->late());               // no due date, never late

        // Before, the whole load sat on the planned day; now each week shows what is worked in it.
        $press = collect(app(CapacityPlanner::class)->load(4, Carbon::parse('2026-06-01')))->firstWhere('code', 'PRS');
        $this->assertSame([1920.0, 1680.0], [(float) $press['weeks'][0]['load'], (float) $press['weeks'][1]['load']]);
    }

    public function test_time_already_logged_is_not_scheduled_again_and_a_centre_without_capacity_is_reported(): void
    {
        $order = $this->pressOrder(100, 3, null);
        $order->operations()->first()->update(['actual_minutes' => 400]);
        $this->assertSame(['orders' => 1, 'operations' => 1, 'late' => 0, 'unscheduled' => 0], app(FiniteScheduler::class)->run());
        $this->assertSame(200.0, (float) DB::table('production_schedule_slots')->sum('minutes'));

        $this->press->update(['capacity_hours_per_day' => 0]);
        $this->assertSame(['orders' => 0, 'operations' => 0, 'late' => 0, 'unscheduled' => 1], app(FiniteScheduler::class)->run());
        $this->assertNull($order->fresh()->scheduled_end);
    }

    public function test_the_capacity_page_schedules_and_lists_the_late_orders(): void
    {
        $this->pressOrder(100, 3, '2026-06-01');
        $this->post(route('manufacturing.capacity.schedule'))->assertRedirect()->assertSessionHas('success');
        $this->get(route('manufacturing.capacity.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Manufacturing/Capacity/Index')->has('late', 1)->where('late.0.days_late', 1)->whereNot('scheduledAt', null));
    }

    protected function assertLedgerBalanced(): void
    {
        $totals = DB::table('account_balances')->where('company_id', $this->company->id)->selectRaw('SUM(debit) d, SUM(credit) c')->first();
        $this->assertEqualsWithDelta((float) $totals->d, (float) $totals->c, 0.001, 'Ledger is not balanced');
    }
}
