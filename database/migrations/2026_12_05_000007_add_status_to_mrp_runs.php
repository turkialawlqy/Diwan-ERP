<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A planning run works in the background: where it stands, and why it stopped if it did. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mrp_runs', 'status')) {
            Schema::table('mrp_runs', function (Blueprint $t) {
                // Runs made before this were complete when they were saved.
                $t->string('status', 15)->default('done')->after('horizon_days'); // queued, running, done, failed
                $t->string('error', 500)->nullable()->after('status');
                $t->timestamp('started_at')->nullable();
                $t->timestamp('finished_at')->nullable();
                $t->index(['company_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mrp_runs', 'status')) {
            Schema::table('mrp_runs', function (Blueprint $t) {
                $t->dropIndex(['company_id', 'status']);
                $t->dropColumn(['status', 'error', 'started_at', 'finished_at']);
            });
        }
    }
};
