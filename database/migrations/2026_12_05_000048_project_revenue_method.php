<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('projects', 'revenue_method')) {
            // output: executed quantities × selling rates; cost: cost to date over the cost expected at completion.
            Schema::table('projects', fn (Blueprint $t) => $t->string('revenue_method', 10)->default('output'));
        }
        if (! Schema::hasColumn('project_wip_entries', 'method')) {
            Schema::table('project_wip_entries', function (Blueprint $t) {
                $t->string('method', 10)->default('output');
                $t->decimal('percent', 7, 2)->default(0);
                $t->decimal('loss_provision', 15, 2)->default(0);   // change of the provision posted with this run (+ raised, - released)
            });
        }
    }

    public function down(): void
    {
        Schema::table('project_wip_entries', fn (Blueprint $t) => $t->dropColumn(['method', 'percent', 'loss_provision']));
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('revenue_method'));
    }
};
