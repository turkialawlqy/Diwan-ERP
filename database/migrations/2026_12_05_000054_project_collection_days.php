<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('projects', 'collection_days')) {
            // Days the client takes to pay a billing (cash-flow forecast); empty = the customer's payment terms.
            Schema::table('projects', fn (Blueprint $t) => $t->unsignedInteger('collection_days')->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('collection_days'));
    }
};
