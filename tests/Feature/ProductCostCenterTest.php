<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CostCenter;
use App\Models\Product;
use App\Services\Accounting\AccountingSetupService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The item card carries an optional cost centre. */
class ProductCostCenterTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->company = Company::factory()->create();
        app(AccountingSetupService::class)->provision($this->company);
        app(TenantManager::class)->setTenant($this->company);
        $this->actingAs($this->userWithRole($this->company));
    }

    protected function tearDown(): void
    {
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    public function test_cost_center_is_optional_saved_and_editable(): void
    {
        $center = CostCenter::create(['code' => 'CC-1', 'name_ar' => 'الورشة', 'is_active' => true]);

        $this->post(route('inventory.products.store'), ['name_ar' => 'بدون', 'selling_price' => 1])->assertSessionHasNoErrors();
        $this->assertNull(Product::where('name_ar', 'بدون')->firstOrFail()->cost_center_id);

        $this->post(route('inventory.products.store'), ['name_ar' => 'مع مركز', 'selling_price' => 1, 'cost_center_id' => $center->id])->assertSessionHasNoErrors();
        $product = Product::where('name_ar', 'مع مركز')->firstOrFail();
        $this->assertSame($center->id, (int) $product->cost_center_id);

        $this->get(route('inventory.products.edit', $product))->assertOk()->assertSee('costCenters', false);
        $this->get(route('inventory.products.show', $product))->assertOk()->assertSee('CC-1', false);

        $this->put(route('inventory.products.update', $product), ['name_ar' => 'مع مركز', 'selling_price' => 1, 'purchase_price' => 0, 'type' => 'product', 'cost_center_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($product->fresh()->cost_center_id);
    }

    public function test_another_companys_cost_center_is_refused(): void
    {
        $other = Company::factory()->create();
        app(TenantManager::class)->setTenant($other);
        $foreign = CostCenter::create(['code' => 'X', 'name_ar' => 'غريب', 'is_active' => true]);
        app(TenantManager::class)->setTenant($this->company);

        $this->post(route('inventory.products.store'), ['name_ar' => 'س', 'selling_price' => 1, 'cost_center_id' => $foreign->id])->assertSessionHasErrors('cost_center_id');
    }
}
