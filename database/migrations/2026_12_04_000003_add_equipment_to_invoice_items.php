<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An invoice line for a piece of equipment over a period (rental revenue), chosen from the equipment already added. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('invoice_items', 'equipment_id')) {
            Schema::table('invoice_items', function (Blueprint $t) {
                $t->unsignedBigInteger('equipment_id')->nullable()->after('product_id');
                $t->date('period_from')->nullable()->after('equipment_id');
                $t->date('period_to')->nullable()->after('period_from');
                $t->string('billing_basis', 10)->nullable()->after('period_to');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoice_items', 'equipment_id')) {
            Schema::table('invoice_items', function (Blueprint $t) {
                $t->dropColumn(['equipment_id', 'period_from', 'period_to', 'billing_basis']);
            });
        }
    }
};
