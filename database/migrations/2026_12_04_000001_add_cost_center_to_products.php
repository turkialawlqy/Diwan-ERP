<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Optional cost centre on the item card. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'cost_center_id')) {
            Schema::table('products', function (Blueprint $t) {
                $t->unsignedBigInteger('cost_center_id')->nullable()->after('category_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'cost_center_id')) {
            Schema::table('products', function (Blueprint $t) {
                $t->dropColumn('cost_center_id');
            });
        }
    }
};
