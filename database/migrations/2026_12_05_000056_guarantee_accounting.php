<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.8.10: letters of guarantee are posted — the cash margin held by the bank, the commission, extensions, release and
 * liquidation — and keep the history of those steps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('letters_of_guarantee', function (Blueprint $table) {
            if (! Schema::hasColumn('letters_of_guarantee', 'bank_account_id')) {
                $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
                $table->decimal('margin_held', 15, 2)->default(0);
                $table->decimal('commission_total', 15, 2)->default(0);
                $table->date('original_expiry_date')->nullable();
                $table->date('closed_on')->nullable();
            }
        });

        if (! Schema::hasTable('guarantee_events')) {
            Schema::create('guarantee_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('letter_of_guarantee_id')->constrained('letters_of_guarantee')->cascadeOnDelete();
                $table->string('kind', 20);   // issue, extension, release, liquidation
                $table->date('date');
                $table->decimal('amount', 15, 2)->default(0);
                $table->decimal('commission', 15, 2)->default(0);
                $table->date('expiry_date')->nullable();
                $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('guarantee_events');
        Schema::table('letters_of_guarantee', function (Blueprint $table) {
            if (Schema::hasColumn('letters_of_guarantee', 'bank_account_id')) {
                $table->dropConstrainedForeignId('bank_account_id');
                $table->dropColumn(['margin_held', 'commission_total', 'original_expiry_date', 'closed_on']);
            }
        });
    }
};
