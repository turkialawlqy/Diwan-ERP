<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The projected balance of a planning run: for every item and period, what is needed, what arrives from
 * documents already issued, what the run plans to receive and to start, and the stock left at the period's end.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mrp_periods', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('mrp_run_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->date('period');
            $t->decimal('demand', 18, 4)->default(0);
            $t->decimal('receipts', 18, 4)->default(0);        // on documents already issued
            $t->decimal('planned', 18, 4)->default(0);         // the run's suggestions due in the period
            $t->decimal('planned_release', 18, 4)->default(0); // the run's suggestions to order or start in the period
            $t->decimal('balance', 18, 4)->default(0);         // stock left at the end of the period
            $t->index(['mrp_run_id', 'product_id', 'period'], 'mrp_periods_run_product_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mrp_periods');
    }
};
