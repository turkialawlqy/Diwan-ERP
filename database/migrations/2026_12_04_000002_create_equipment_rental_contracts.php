<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One contract for a group of equipment: the contract holds the party, site and dates;
 * every equipment on it is a rental line (equipment_rentals) with its own price and basis.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('equipment_rental_contracts')) {
            Schema::create('equipment_rental_contracts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->string('number', 30);
                $table->string('type', 10); // customer, project
                $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
                $table->date('start_date');
                $table->date('end_date')->nullable();
                $table->string('site', 191)->nullable();
                $table->string('status', 10)->default('active'); // active, closed
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['company_id', 'number'], 'eq_contracts_company_number_unique');
                $table->index(['company_id', 'status'], 'eq_contracts_company_status_idx');
            });
        }

        if (! Schema::hasColumn('equipment_rentals', 'contract_id')) {
            Schema::table('equipment_rentals', function (Blueprint $table) {
                $table->foreignId('contract_id')->nullable()->after('company_id')->constrained('equipment_rental_contracts')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('equipment_rentals', 'contract_id')) {
            Schema::table('equipment_rentals', function (Blueprint $table) {
                $table->dropConstrainedForeignId('contract_id');
            });
        }
        Schema::dropIfExists('equipment_rental_contracts');
    }
};
