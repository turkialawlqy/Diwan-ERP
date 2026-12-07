<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contracting, hardening:
 *  - project_advances: each client advance with its tax invoice, so the invoice is known to belong to a project
 *    (it can no longer be edited, deleted or credited behind the project's back);
 *  - project_progress_logs: the executed quantity of a BOQ line as entered on a date, so revenue by progress can be
 *    worked out as of a period end and not only as of today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->decimal('amount', 18, 2);        // before VAT, what the billings recover
            $table->decimal('tax_amount', 18, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['project_id', 'date']);
        });

        Schema::create('project_progress_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('boq_item_id')->constrained('project_boq_items')->cascadeOnDelete();
            $table->date('date');
            $table->decimal('executed_quantity', 18, 4);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['boq_item_id', 'date']);
            $table->index(['project_id', 'date']);
        });

        // Advances received before this table existed: the invoice ProjectService::receiveAdvance issued for them.
        foreach (DB::table('projects')->get(['id', 'company_id', 'customer_id', 'code']) as $project) {
            $invoices = DB::table('invoices')->where('company_id', $project->company_id)->where('customer_id', $project->customer_id)
                ->where('reference_number', $project->code)->where('notes', 'like', 'دفعة مقدمة - %')
                ->get(['id', 'invoice_date', 'subtotal', 'tax_amount', 'user_id']);
            foreach ($invoices as $invoice) {
                DB::table('project_advances')->insert([
                    'company_id' => $project->company_id, 'project_id' => $project->id, 'invoice_id' => $invoice->id,
                    'date' => substr((string) $invoice->invoice_date, 0, 10), 'amount' => $invoice->subtotal, 'tax_amount' => $invoice->tax_amount,
                    'created_by' => $invoice->user_id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if (Schema::hasColumn('invoices', 'project_id')) {
                    DB::table('invoices')->where('id', $invoice->id)->whereNull('project_id')->update(['project_id' => $project->id]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_progress_logs');
        Schema::dropIfExists('project_advances');
    }
};
