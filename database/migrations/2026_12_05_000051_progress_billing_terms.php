<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('projects', 'overrun_percent')) {
            Schema::table('projects', function (Blueprint $t) {
                $t->decimal('overrun_percent', 5, 2)->default(0);              // how far a BOQ line may pass its contract quantity
                $t->decimal('retention_first_percent', 5, 2)->nullable();      // share of the retention due at handover (null: no stages)
                $t->unsignedInteger('retention_period_days')->nullable();      // defects liability period before the rest is due
                $t->date('handover_date')->nullable();
            });
        }
        if (! Schema::hasColumn('progress_billings', 'deductions')) {
            Schema::table('progress_billings', function (Blueprint $t) {
                $t->decimal('deductions', 15, 2)->default(0);
                $t->decimal('materials_on_site', 15, 2)->default(0);           // value certified for materials on site, as of this billing
                $t->decimal('materials_previous', 15, 2)->default(0);
                $t->boolean('is_final')->default(false);
            });
        }
        Schema::dropIfExists('progress_billing_deductions');
        Schema::create('progress_billing_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('progress_billing_id')->constrained('progress_billings', 'id', 'billing_deductions_billing_fk')->cascadeOnDelete();
            $table->string('kind', 20)->default('penalty');
            $table->string('description', 255);
            $table->decimal('amount', 15, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('progress_billing_deductions');
        Schema::table('progress_billings', fn (Blueprint $t) => $t->dropColumn(['deductions', 'materials_on_site', 'materials_previous', 'is_final']));
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn(['overrun_percent', 'retention_first_percent', 'retention_period_days', 'handover_date']));
    }
};
