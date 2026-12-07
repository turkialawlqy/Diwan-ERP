<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use App\Traits\BranchScoped;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payroll extends Model
{
    use Auditable, BelongsToCompany, BranchScoped, HasFactory;

    protected $fillable = [
        'branch_id',
        'bank_account_id',
        'company_id',
        'payroll_number',
        'month',
        'year',
        'total_basic',
        'total_allowances',
        'total_deductions',
        'net_total',
        'status',
        'payment_date',
        'notes',
        'created_by',
        'total_overtime', 'total_gosi_employee', 'total_gosi_employer', 'total_loans', 'approved_by', 'approved_at', 'paid_at', 'scope_branch_id', 'paid_amount',
    ];

    protected $casts = [
        'payment_date' => 'date',
        'total_basic' => 'decimal:2',
        'total_allowances' => 'decimal:2',
        'total_deductions' => 'decimal:2',
        'net_total' => 'decimal:2',
    ];

    /**
     * One payroll a month pays every employee of the company, whichever branch the user who made it was working
     * in. It is therefore read from every branch: a run hidden by the branch filter would let attendance, leave
     * and salaries of a month already approved be changed from another branch, and show that branch no payroll.
     * (A new run still records the branch it was made in, for its ledger entry.)
     */
    protected static function restrictedBranchIds(): ?array
    {
        return null;
    }

    /**
     * Is the pay of this month settled (a run approved or paid)? For one employee: a run of the whole company, of
     * his branch, or one that pays him. Without an employee: any run of the month.
     */
    public static function closedFor(int $year, int $month, ?int $employeeId = null): bool
    {
        $runs = static::where('year', $year)->where('month', $month)->where('status', '!=', 'draft');
        if ($employeeId === null) {
            return $runs->exists();
        }
        $branch = (int) Employee::withTrashed()->whereKey($employeeId)->value('branch_id');

        return $runs->where(fn ($q) => $q->where('scope_branch_id', 0)->orWhere('scope_branch_id', $branch ?: -1)
            ->orWhereHas('items', fn ($i) => $i->where('employee_id', $employeeId)))->exists();
    }

    public function branchScope(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'scope_branch_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PayrollItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
