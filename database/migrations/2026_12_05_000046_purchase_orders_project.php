<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A purchase order can be raised for a project: what is ordered and not yet billed is the project's commitment. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('purchase_orders', 'project_id')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->foreignId('project_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::table('purchase_orders', fn (Blueprint $table) => $table->dropColumn('project_id'));
    }
};
