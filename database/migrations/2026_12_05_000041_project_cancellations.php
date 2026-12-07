<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contracting: every posted document can be cancelled (its entry reversed, its counters put back).
 *  - progress billings and client advances: cancelled with a credit note on their tax invoice;
 *  - subcontractor certificates and direct costs: the day the reversal was booked (the VAT return takes them out then);
 *  - project_finance_events: retention releases and subcontractor advances, which had no record of their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('progress_billings', function (Blueprint $table) {
            $table->foreignId('credit_note_id')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable();
            $table->string('cancel_reason', 500)->nullable();
        });
        Schema::table('project_advances', function (Blueprint $table) {
            $table->string('status', 20)->default('posted'); // posted, cancelled
            $table->foreignId('credit_note_id')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
        });
        foreach (['subcontract_certificates', 'project_costs'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->date('cancelled_on')->nullable();
                $table->string('cancel_reason', 500)->nullable();
            });
        }

        Schema::create('project_finance_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subcontract_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 30); // retention_release, sub_retention_release, sub_advance
            $table->date('date');
            $table->decimal('amount', 18, 2);
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->string('status', 20)->default('posted'); // posted, cancelled
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['project_id', 'kind', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_finance_events');
        foreach (['subcontract_certificates', 'project_costs'] as $name) {
            Schema::table($name, fn (Blueprint $t) => $t->dropColumn(['cancelled_on', 'cancel_reason']));
        }
        Schema::table('project_advances', fn (Blueprint $t) => $t->dropColumn(['status', 'credit_note_id', 'cancelled_at', 'cancel_reason']));
        Schema::table('progress_billings', fn (Blueprint $t) => $t->dropColumn(['credit_note_id', 'cancelled_at', 'cancelled_by', 'cancel_reason']));
    }
};
