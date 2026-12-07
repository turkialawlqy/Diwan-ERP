<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quality dispositions: what an inspection sends back to the supplier is kept on the receipt line (so it is
 * neither invoiced nor returned twice), and the inspection remembers the rework operation it opened on the
 * production order and the value it sent back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipt_items', function (Blueprint $t) {
            $t->decimal('returned_quantity', 18, 4)->default(0)->after('invoiced_quantity');
        });
        Schema::table('qc_inspections', function (Blueprint $t) {
            $t->unsignedBigInteger('rework_operation_id')->nullable()->after('disposition');
            $t->decimal('return_value', 18, 2)->nullable()->after('rework_operation_id');
        });
    }

    public function down(): void
    {
        Schema::table('qc_inspections', fn (Blueprint $t) => $t->dropColumn(['rework_operation_id', 'return_value']));
        Schema::table('goods_receipt_items', fn (Blueprint $t) => $t->dropColumn('returned_quantity'));
    }
};
