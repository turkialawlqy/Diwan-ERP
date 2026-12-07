<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Time-phased planning: a suggestion says when the quantity must be in stock (due), when to order or start
 * it (need_date, the due date less the lead time) and whether that is already too late; a supply on its way
 * that arrives after it is needed is asked to be brought forward instead of being ordered again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mrp_suggestions', 'due_date')) {
            Schema::table('mrp_suggestions', function (Blueprint $t) {
                $t->string('action', 10)->default('new')->after('type'); // new, expedite
                $t->date('due_date')->nullable()->after('need_date');
                $t->boolean('is_late')->default(false)->after('due_date');
                $t->string('reference', 60)->nullable()->after('is_late'); // the document to bring forward
            });
        }
        if (! Schema::hasColumn('mrp_runs', 'bucket')) {
            Schema::table('mrp_runs', fn (Blueprint $t) => $t->string('bucket', 5)->default('week')->after('horizon_days')); // day, week
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mrp_suggestions', 'due_date')) {
            Schema::table('mrp_suggestions', fn (Blueprint $t) => $t->dropColumn(['action', 'due_date', 'is_late', 'reference']));
        }
        if (Schema::hasColumn('mrp_runs', 'bucket')) {
            Schema::table('mrp_runs', fn (Blueprint $t) => $t->dropColumn('bucket'));
        }
    }
};
