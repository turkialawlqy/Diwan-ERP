<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Financial audit trail: the branch the action happened in, why it was done, and one id shared by every row of the same operation. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('branch_id')->nullable()->after('company_id');
            $table->string('reason', 500)->nullable()->after('new_values');
            $table->string('operation_id', 36)->nullable()->after('reason');
            $table->index('operation_id');
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['operation_id']);
            $table->dropColumn(['branch_id', 'reason', 'operation_id']);
        });
    }
};
