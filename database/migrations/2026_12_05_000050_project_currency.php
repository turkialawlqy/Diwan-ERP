<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The contract's currency (null: the company's base currency) and the rate it was signed at. Everything on the
        // client's side (BOQ prices, billings, advance, retention) is in it; the cost side stays in the base currency.
        if (! Schema::hasColumn('projects', 'currency_code')) {
            Schema::table('projects', function (Blueprint $t) {
                $t->string('currency_code', 3)->nullable();
                $t->decimal('exchange_rate', 18, 8)->default(1);
            });
        }
        if (! Schema::hasColumn('progress_billings', 'exchange_rate')) {
            Schema::table('progress_billings', fn (Blueprint $t) => $t->decimal('exchange_rate', 18, 8)->nullable());
        }
        if (! Schema::hasColumn('project_advances', 'exchange_rate')) {
            Schema::table('project_advances', fn (Blueprint $t) => $t->decimal('exchange_rate', 18, 8)->default(1));
        }
    }

    public function down(): void
    {
        Schema::table('project_advances', fn (Blueprint $t) => $t->dropColumn('exchange_rate'));
        Schema::table('progress_billings', fn (Blueprint $t) => $t->dropColumn('exchange_rate'));
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn(['currency_code', 'exchange_rate']));
    }
};
