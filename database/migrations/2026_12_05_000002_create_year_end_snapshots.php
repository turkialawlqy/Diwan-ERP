<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a year-end closing leaves behind to be checked against later: every account's closing balance per closed
 * branch, the stock quantities and values per warehouse and product, the branch's net result, and which periods
 * the closing itself closed (so that reopening the year reopens those and no other).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_year_balance_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('account_id');
            $table->decimal('balance', 18, 2); // debit - credit, everything up to the year's last day
            $table->timestamps();

            $table->index(['fiscal_year_id', 'branch_id'], 'fybs_year_branch_idx');
        });

        Schema::create('fiscal_year_stock_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_id');
            $table->decimal('quantity', 18, 4);
            $table->decimal('value', 18, 2);
            $table->timestamps();

            $table->index(['fiscal_year_id', 'warehouse_id'], 'fyss_year_warehouse_idx');
        });

        Schema::table('fiscal_year_closings', function (Blueprint $table) {
            $table->decimal('net_result', 18, 2)->nullable()->after('closing_entry_id'); // profit positive, loss negative
        });

        Schema::table('fiscal_years', function (Blueprint $table) {
            $table->json('closed_period_ids')->nullable()->after('closed_by');
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_years', fn (Blueprint $table) => $table->dropColumn('closed_period_ids'));
        Schema::table('fiscal_year_closings', fn (Blueprint $table) => $table->dropColumn('net_result'));
        Schema::dropIfExists('fiscal_year_stock_snapshots');
        Schema::dropIfExists('fiscal_year_balance_snapshots');
    }
};
