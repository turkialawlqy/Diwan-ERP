<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contracting controls:
 *  - who raised a variation order (the one who raised it does not approve it);
 *  - who last changed a daily site report;
 *  - a subcontract can be ended, and its value changes only through addenda that keep their own record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_variations', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable();
        });
        Schema::table('project_daily_reports', function (Blueprint $table) {
            $table->foreignId('updated_by')->nullable();
        });
        Schema::table('subcontracts', function (Blueprint $table) {
            $table->decimal('original_value', 15, 2)->nullable();
            $table->date('terminated_on')->nullable();
            $table->string('termination_reason', 500)->nullable();
        });

        Schema::create('subcontract_addenda', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subcontract_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->date('date');
            $table->string('description', 1000);
            $table->decimal('amount', 15, 2); // added to (or, negative, taken from) the contract value
            $table->date('new_end_date')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();

            $table->unique(['subcontract_id', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subcontract_addenda');
        Schema::table('subcontracts', fn (Blueprint $table) => $table->dropColumn(['original_value', 'terminated_on', 'termination_reason']));
        Schema::table('project_daily_reports', fn (Blueprint $table) => $table->dropColumn('updated_by'));
        Schema::table('project_variations', fn (Blueprint $table) => $table->dropColumn('created_by'));
    }
};
