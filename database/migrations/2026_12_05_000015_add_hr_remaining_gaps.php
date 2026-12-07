<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll per branch and paid in parts, salary paid in advance, a settlement whose approval can be undone,
 * shifts by date (rotation), and leave approved by the manager first.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payrolls', 'scope_branch_id')) {
            Schema::table('payrolls', function (Blueprint $t) {
                // 0 = every employee of the company; otherwise the branch whose employees the run pays.
                $t->unsignedBigInteger('scope_branch_id')->default(0);
                $t->decimal('paid_amount', 15, 2)->default(0);
            });
            DB::table('payrolls')->where('status', 'paid')->update(['paid_amount' => DB::raw('net_total')]);
            Schema::table('payrolls', function (Blueprint $t) {
                $t->unique(['company_id', 'year', 'month', 'scope_branch_id'], 'payrolls_company_period_scope_unique');
            });
            Schema::table('payrolls', function (Blueprint $t) {
                $t->dropUnique('payrolls_company_period_unique');
            });
        }
        if (! Schema::hasColumn('employee_loans', 'kind')) {
            // loan: recovered by instalments within the legal cap; salary_advance: salary paid early, recovered in full.
            Schema::table('employee_loans', fn (Blueprint $t) => $t->string('kind', 20)->default('loan'));
        }
        if (! Schema::hasColumn('end_of_service_settlements', 'loan_snapshot')) {
            Schema::table('end_of_service_settlements', fn (Blueprint $t) => $t->json('loan_snapshot')->nullable());
        }
        if (! Schema::hasColumn('leave_requests', 'manager_approved_at')) {
            Schema::table('leave_requests', function (Blueprint $t) {
                $t->timestamp('manager_approved_at')->nullable();
                $t->unsignedBigInteger('manager_approved_by')->nullable();
            });
        }
        if (! Schema::hasTable('employee_shift_assignments')) {
            Schema::create('employee_shift_assignments', function (Blueprint $t) {
                $t->id();
                $t->foreignId('company_id')->constrained()->cascadeOnDelete();
                $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
                $t->foreignId('shift_id')->constrained('work_shifts')->cascadeOnDelete();
                $t->date('start_date');
                $t->date('end_date');
                $t->timestamps();
                $t->index(['employee_id', 'start_date', 'end_date']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_shift_assignments');
        if (Schema::hasColumn('leave_requests', 'manager_approved_at')) {
            Schema::table('leave_requests', fn (Blueprint $t) => $t->dropColumn(['manager_approved_at', 'manager_approved_by']));
        }
        if (Schema::hasColumn('end_of_service_settlements', 'loan_snapshot')) {
            Schema::table('end_of_service_settlements', fn (Blueprint $t) => $t->dropColumn('loan_snapshot'));
        }
        if (Schema::hasColumn('employee_loans', 'kind')) {
            Schema::table('employee_loans', fn (Blueprint $t) => $t->dropColumn('kind'));
        }
        if (Schema::hasColumn('payrolls', 'scope_branch_id')) {
            Schema::table('payrolls', function (Blueprint $t) {
                $t->dropUnique('payrolls_company_period_scope_unique');
            });
            Schema::table('payrolls', fn (Blueprint $t) => $t->dropColumn(['scope_branch_id', 'paid_amount']));
        }
    }
};
