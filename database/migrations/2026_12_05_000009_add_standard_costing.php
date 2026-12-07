<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Standard costing of manufactured items: the item's standard (rolled up from its bill of materials and
 * routing), the standard an order was released with, and the order's variance split by cause when it closes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'costing_method')) {
            Schema::table('products', function (Blueprint $t) {
                $t->string('costing_method', 10)->default('actual'); // actual, standard
                $t->decimal('standard_cost', 18, 4)->default(0);
                $t->decimal('standard_material_cost', 18, 4)->default(0);
                $t->decimal('standard_labour_cost', 18, 4)->default(0);
                $t->decimal('standard_overhead_cost', 18, 4)->default(0);
                $t->timestamp('standard_cost_at')->nullable();
            });
        }
        if (! Schema::hasColumn('production_orders', 'standard_unit_cost')) {
            Schema::table('production_orders', function (Blueprint $t) {
                $t->decimal('standard_unit_cost', 18, 4)->nullable();            // null: an order costed at actual
                $t->decimal('standard_conversion_unit_cost', 18, 4)->default(0); // the labour and overhead part of it
                $t->decimal('variance_material_price', 18, 2)->default(0);
                $t->decimal('variance_material_usage', 18, 2)->default(0);
                $t->decimal('variance_conversion', 18, 2)->default(0);
                $t->decimal('variance_other', 18, 2)->default(0);
            });
        }
        if (! Schema::hasColumn('production_order_materials', 'standard_unit_cost')) {
            Schema::table('production_order_materials', fn (Blueprint $t) => $t->decimal('standard_unit_cost', 18, 4)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('production_order_materials', 'standard_unit_cost')) {
            Schema::table('production_order_materials', fn (Blueprint $t) => $t->dropColumn('standard_unit_cost'));
        }
        if (Schema::hasColumn('production_orders', 'standard_unit_cost')) {
            Schema::table('production_orders', fn (Blueprint $t) => $t->dropColumn(['standard_unit_cost', 'standard_conversion_unit_cost', 'variance_material_price', 'variance_material_usage', 'variance_conversion', 'variance_other']));
        }
        if (Schema::hasColumn('products', 'costing_method')) {
            Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['costing_method', 'standard_cost', 'standard_material_cost', 'standard_labour_cost', 'standard_overhead_cost', 'standard_cost_at']));
        }
    }
};
