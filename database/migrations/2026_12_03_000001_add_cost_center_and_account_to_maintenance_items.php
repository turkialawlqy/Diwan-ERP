<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where a maintenance issue was charged: the cost centre and the expense account the storekeeper picked (blank = the equipment's centre and the maintenance expense account). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('maintenance_order_items', 'cost_center_id')) {
            Schema::table('maintenance_order_items', function (Blueprint $t) {
                $t->unsignedBigInteger('cost_center_id')->nullable()->after('schedule_id');
                $t->unsignedBigInteger('account_id')->nullable()->after('cost_center_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('maintenance_order_items', 'cost_center_id')) {
            Schema::table('maintenance_order_items', function (Blueprint $t) {
                $t->dropColumn(['cost_center_id', 'account_id']);
            });
        }
    }
};
