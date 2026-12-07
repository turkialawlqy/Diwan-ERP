<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Overtime paid at a fixed hourly rate (the company's, or the employee's own), and overtime read from attendance
 * that waits for approval before it is paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('employees', 'overtime_hourly_rate')) {
            Schema::table('employees', fn (Blueprint $t) => $t->decimal('overtime_hourly_rate', 10, 2)->nullable());
        }
        if (! Schema::hasColumn('attendance_records', 'overtime_approved_minutes')) {
            Schema::table('attendance_records', function (Blueprint $t) {
                $t->unsignedInteger('overtime_approved_minutes')->nullable();
                $t->unsignedBigInteger('overtime_decided_by')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('attendance_records', 'overtime_approved_minutes')) {
            Schema::table('attendance_records', fn (Blueprint $t) => $t->dropColumn(['overtime_approved_minutes', 'overtime_decided_by']));
        }
        if (Schema::hasColumn('employees', 'overtime_hourly_rate')) {
            Schema::table('employees', fn (Blueprint $t) => $t->dropColumn('overtime_hourly_rate'));
        }
    }
};
