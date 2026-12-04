<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The hours the equipment worked that day, written with its daily preparation (and into the day's reading). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('equipment_preparations', 'worked_hours')) {
            Schema::table('equipment_preparations', function (Blueprint $t) {
                $t->decimal('worked_hours', 5, 2)->nullable()->after('km_reading');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('equipment_preparations', 'worked_hours')) {
            Schema::table('equipment_preparations', function (Blueprint $t) {
                $t->dropColumn('worked_hours');
            });
        }
    }
};
