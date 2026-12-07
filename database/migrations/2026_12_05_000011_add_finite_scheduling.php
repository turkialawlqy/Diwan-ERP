<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finite scheduling: when each open operation is worked, day by day, inside what its work centre can do; and,
 * from that, when each order really starts and ends (against the date it is due).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('production_schedule_slots')) {
            Schema::create('production_schedule_slots', function (Blueprint $t) {
                $t->id();
                $t->foreignId('company_id')->constrained()->cascadeOnDelete();
                $t->foreignId('production_order_operation_id')->constrained('production_order_operations')->cascadeOnDelete();
                $t->foreignId('work_center_id')->constrained('work_centers')->cascadeOnDelete();
                $t->date('date');
                $t->decimal('minutes', 12, 2);
                $t->timestamps();
                $t->index(['company_id', 'date', 'work_center_id'], 'pss_company_date_center_idx');
            });
        }
        if (! Schema::hasColumn('production_orders', 'scheduled_end')) {
            Schema::table('production_orders', function (Blueprint $t) {
                $t->date('scheduled_start')->nullable();
                $t->date('scheduled_end')->nullable();
            });
        }
        if (! Schema::hasColumn('production_order_operations', 'planned_end_date')) {
            Schema::table('production_order_operations', fn (Blueprint $t) => $t->date('planned_end_date')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('production_order_operations', 'planned_end_date')) {
            Schema::table('production_order_operations', fn (Blueprint $t) => $t->dropColumn('planned_end_date'));
        }
        if (Schema::hasColumn('production_orders', 'scheduled_end')) {
            Schema::table('production_orders', fn (Blueprint $t) => $t->dropColumn(['scheduled_start', 'scheduled_end']));
        }
        Schema::dropIfExists('production_schedule_slots');
    }
};
