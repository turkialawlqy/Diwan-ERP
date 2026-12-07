<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contracting: what is owed has a document to pay and age.
 *  - a subcontractor certificate and a direct cost bought on credit carry a supplier bill (purchase invoice);
 *  - retention released goes back onto the bills / tax invoices it was held from (retention_released per document),
 *    and the release remembers where it went so it can be cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subcontract_certificates', function (Blueprint $table) {
            $table->foreignId('purchase_invoice_id')->nullable();
            $table->decimal('retention_released', 18, 2)->default(0);
        });
        Schema::table('project_costs', function (Blueprint $table) {
            $table->foreignId('purchase_invoice_id')->nullable();
        });
        Schema::table('progress_billings', function (Blueprint $table) {
            $table->decimal('retention_released', 18, 2)->default(0);
        });
        Schema::table('project_finance_events', function (Blueprint $table) {
            $table->json('allocations')->nullable(); // [[document id, amount], ...]: billings or certificates a release was put on
        });
    }

    public function down(): void
    {
        Schema::table('project_finance_events', fn (Blueprint $t) => $t->dropColumn('allocations'));
        Schema::table('progress_billings', fn (Blueprint $t) => $t->dropColumn('retention_released'));
        Schema::table('project_costs', fn (Blueprint $t) => $t->dropColumn('purchase_invoice_id'));
        Schema::table('subcontract_certificates', fn (Blueprint $t) => $t->dropColumn(['purchase_invoice_id', 'retention_released']));
    }
};
