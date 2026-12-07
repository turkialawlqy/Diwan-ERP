<?php

namespace App\Services\HR;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeAdjustment;
use App\Models\EmployeeLoan;
use App\Models\EndOfServiceSettlement;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Services\Accounting\DocumentPoster;
use App\Services\Accounting\PostingService;
use App\Services\Documents\DocumentNumberService;
use App\Services\Projects\ProjectTimesheets;
use App\Services\Settings\CompanyPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Monthly payroll: draft (recalculable) → approved (accrued in the ledger,
 * loans and adjustments consumed) → paid (salaries settled from the bank).
 *
 *   Approve   Dr Salaries expense (by cost centre)   Dr GOSI expense (employer)
 *             Cr Salaries payable (net)   Cr GOSI payable (both shares)   Cr Employee advances (loans)
 *   Pay       Dr Salaries payable   Cr Bank
 */
class PayrollService
{
    public function __construct(
        protected PayrollCalculator $calculator,
        protected DocumentNumberService $numbers,
        protected PostingService $posting,
        protected DocumentPoster $poster,
    ) {}

    /**
     * A run for the month: of every employee of the company, or ($branchId) of the employees of one branch.
     * A month is paid one way or the other, never both.
     */
    public function generate(int $year, int $month, ?string $notes = null, ?int $branchId = null): Payroll
    {
        return DB::transaction(function () use ($year, $month, $notes, $branchId) {
            $scope = (int) $branchId;
            $existing = Payroll::withoutGlobalScope('branch')->where('year', $year)->where('month', $month)->lockForUpdate()->pluck('scope_branch_id')->map(fn ($s) => (int) $s);
            if ($existing->contains($scope)) {
                throw ValidationException::withMessages(['month' => 'يوجد مسير رواتب لهذا الشهر. أعد احتسابه بدلاً من إنشاء مسير جديد.']);
            }
            if ($scope === 0 && $existing->isNotEmpty()) {
                throw ValidationException::withMessages(['month' => 'لهذا الشهر مسيرات فروع؛ أعدّ مسير كل فرع باقٍ على حدة.']);
            }
            if ($scope !== 0 && $existing->contains(0)) {
                throw ValidationException::withMessages(['month' => 'لهذا الشهر مسير للمنشأة كلها؛ لا يُعدّ معه مسير فرع.']);
            }

            $payroll = Payroll::create([
                'scope_branch_id' => $scope,
            ] + ($scope ? ['branch_id' => $scope] : []) + ['payroll_number' => $this->numbers->next('payroll', Carbon::create($year, $month, 1)),
                'year' => $year,
                'month' => $month,
                'status' => 'draft',
                'payment_date' => Carbon::create($year, $month, 1)->endOfMonth()->toDateString(),
                'notes' => $notes ?? "مسير رواتب {$month}/{$year}",
                'created_by' => auth()->id(),
            ]);

            $this->fill($payroll);

            return $payroll;
        });
    }

    /**
     * Employees in the payroll with no attendance record at all in a month where the company recorded attendance
     * for others: an absentee missing from the device file is otherwise paid in full. A warning, not a deduction
     * (leave, holidays and shifts decide what an absence is).
     *
     * @return array<int,array{id:int,name:string}>
     */
    public function attendanceGaps(Payroll $payroll): array
    {
        $from = Carbon::create($payroll->year, $payroll->month, 1);
        $to = $from->copy()->endOfMonth();
        $recorded = AttendanceRecord::whereBetween('date', [$from->toDateString(), $to->toDateString().' 23:59:59'])->distinct()->pluck('employee_id');
        if ($recorded->isEmpty()) {
            return []; // the company does not track attendance this month
        }
        $onLeave = LeaveRequest::where('status', 'approved')->whereDate('start_date', '<=', $from)->whereDate('end_date', '>=', $to)->pluck('employee_id'); // the whole month away

        return Employee::whereIn('id', $payroll->items()->pluck('employee_id'))->whereNotIn('id', $recorded)->whereNotIn('id', $onLeave)
            ->orderBy('name')->get(['id', 'name'])->map(fn ($e) => ['id' => $e->id, 'name' => $e->name])->all();
    }

    /** Work the draft out again; refuse, keeping the new figures, when they differ from what was shown. */
    public function assertFresh(Payroll $payroll): void
    {
        $before = $this->fingerprint($payroll);
        $this->recalculate($payroll);
        if ($before !== $this->fingerprint($payroll)) {
            throw ValidationException::withMessages(['payroll' => 'تغيّرت بيانات منذ آخر احتساب للمسير (مخالصة أو سلفة أو حضور أو تسوية)، فأُعيد احتسابه. راجع الأرقام الجديدة ثم اعتمده.']);
        }
    }

    /** The figures of a run, to tell whether working it out again changed anything. */
    protected function fingerprint(Payroll $payroll): string
    {
        return md5(PayrollItem::where('payroll_id', $payroll->id)->orderBy('employee_id')
            ->get(['employee_id', 'gross_salary', 'net_salary', 'loan_deduction', 'other_deductions', 'gosi_employee', 'gosi_employer'])
            ->map(fn ($i) => implode('|', [$i->employee_id, (float) $i->gross_salary, (float) $i->net_salary, (float) $i->loan_deduction, (float) $i->other_deductions, (float) $i->gosi_employee, (float) $i->gosi_employer]))->implode(';'));
    }

    /** Recalculate a draft (after attendance / adjustments changed). */
    public function recalculate(Payroll $payroll): void
    {
        DB::transaction(function () use ($payroll) {
            $payroll = Payroll::whereKey($payroll->id)->lockForUpdate()->firstOrFail();
            if ($payroll->status !== 'draft') {
                throw ValidationException::withMessages(['payroll' => 'لا يمكن إعادة احتساب مسير معتمد.']);
            }
            PayrollItem::where('payroll_id', $payroll->id)->delete();
            $this->fill($payroll);
        });
    }

    /** Employees paid in the month of a run: in service during it, and not already paid its days by a final settlement. */
    protected function payable(Payroll $payroll)
    {
        $from = Carbon::create($payroll->year, $payroll->month, 1);
        $to = $from->copy()->endOfMonth();

        // Leavers whose final settlement already pays this month's days are left out,
        // so the last days are never paid twice.
        $settled = EndOfServiceSettlement::whereIn('status', ['approved', 'paid'])->where('salary_due', '>', 0)
            ->whereDate('termination_date', '>=', $from)->whereDate('termination_date', '<=', $to)->pluck('employee_id');

        return Employee::with('departmentRef:id,cost_center_id')
            ->when((int) $payroll->scope_branch_id, fn ($q, $branch) => $q->where('branch_id', $branch))
            ->where(fn ($q) => $q->whereNull('hire_date')->orWhereDate('hire_date', '<=', $to))
            ->where(fn ($q) => $q->where('status', '!=', 'terminated')->orWhereDate('termination_date', '>=', $from))
            ->whereNotIn('id', $settled);
    }

    protected function fill(Payroll $payroll): void
    {
        $found = false;
        $now = now();
        // A thousand employees at a time: what they need is read in a few queries and their lines written in one.
        $this->payable($payroll)->orderBy('id')->chunkById(1000, function ($employees) use ($payroll, &$found, $now) {
            $found = true;
            $this->calculator->preload($employees, $payroll->year, $payroll->month);
            $rows = [];
            foreach ($employees as $employee) {
                $row = $this->calculator->calculate($employee, $payroll->year, $payroll->month);
                $rows[] = ['breakdown' => json_encode($row['breakdown'], JSON_UNESCAPED_UNICODE)] + $row
                    + ['payroll_id' => $payroll->id, 'company_id' => $payroll->company_id, 'created_at' => $now, 'updated_at' => $now];
            }
            foreach (array_chunk($rows, 200) as $part) {
                PayrollItem::insert($part);
            }
            $this->calculator->forget();
        });

        if (! $found) {
            throw ValidationException::withMessages(['employees' => 'لا يوجد موظفون في الخدمة خلال هذا الشهر.']);
        }

        $this->refreshTotals($payroll);
    }

    /**
     * One employee's line worked out again (an adjustment of his was added or removed): the rest of the run is
     * not recalculated for it. Approval works the whole run out again anyway.
     */
    public function recalculateEmployee(Payroll $payroll, int $employeeId): void
    {
        DB::transaction(function () use ($payroll, $employeeId) {
            $payroll = Payroll::whereKey($payroll->id)->lockForUpdate()->firstOrFail();
            if ($payroll->status !== 'draft') {
                throw ValidationException::withMessages(['payroll' => 'لا يمكن إعادة احتساب مسير معتمد.']);
            }
            PayrollItem::where('payroll_id', $payroll->id)->where('employee_id', $employeeId)->delete();
            if ($employee = $this->payable($payroll)->whereKey($employeeId)->first()) {
                $payroll->items()->create($this->calculator->calculate($employee, $payroll->year, $payroll->month));
            }
            $this->refreshTotals($payroll);
        });
    }

    /** A draft made by mistake (wrong month) is dropped: it has posted nothing and consumed nothing. */
    public function deleteDraft(Payroll $payroll): void
    {
        DB::transaction(function () use ($payroll) {
            $payroll = Payroll::whereKey($payroll->id)->lockForUpdate()->firstOrFail();
            if ($payroll->status !== 'draft') {
                throw ValidationException::withMessages(['payroll' => 'تُحذف مسودة المسير فقط؛ ألغِ اعتماد المسير أولاً.']);
            }
            PayrollItem::where('payroll_id', $payroll->id)->delete();
            $payroll->delete();
        });
    }

    public function refreshTotals(Payroll $payroll): void
    {
        // Summed by the database: a run of thousands of lines is not loaded to add it up.
        $t = PayrollItem::where('payroll_id', $payroll->id)->selectRaw('COALESCE(SUM(basic_salary), 0) as basic, COALESCE(SUM(allowances), 0) as allowances,
            COALESCE(SUM(bonuses), 0) as bonuses, COALESCE(SUM(absence_deduction), 0) as absence, COALESCE(SUM(overtime), 0) as overtime, COALESCE(SUM(deductions), 0) as deductions,
            COALESCE(SUM(gosi_employee), 0) as gosi_employee, COALESCE(SUM(gosi_employer), 0) as gosi_employer, COALESCE(SUM(loan_deduction), 0) as loans, COALESCE(SUM(net_salary), 0) as net')->first();
        $payroll->update([
            'total_basic' => round((float) $t->basic, 2),
            'total_allowances' => round((float) $t->allowances + (float) $t->bonuses - (float) $t->absence, 2),
            'total_overtime' => round((float) $t->overtime, 2),
            'total_deductions' => round((float) $t->deductions, 2),
            'total_gosi_employee' => round((float) $t->gosi_employee, 2),
            'total_gosi_employer' => round((float) $t->gosi_employer, 2),
            'total_loans' => round((float) $t->loans, 2),
            'net_total' => round((float) $t->net, 2),
        ]);
    }

    public function approve(Payroll $payroll): void
    {
        // What is approved is what is true today: the draft is worked out again first. A settlement approved,
        // a loan repaid, a leaver or an adjustment since the last calculation would otherwise be posted as it
        // was then (an instalment of a loan already settled deducted again, a full month paid to a leaver).
        // When that changes anything the new figures are kept and shown, not approved unseen.
        $this->assertFresh($payroll);

        DB::transaction(function () use ($payroll) {
            $payroll = Payroll::with('items')->whereKey($payroll->id)->lockForUpdate()->firstOrFail();
            if ($payroll->status !== 'draft') {
                throw ValidationException::withMessages(['payroll' => 'المسير معتمد مسبقاً.']);
            }

            $this->postAccrual($payroll);

            // Loans repaid and adjustments consumed.
            foreach ($payroll->items->where('loan_deduction', '>', 0) as $item) {
                $this->repayLoans($payroll, $item);
            }
            EmployeeAdjustment::where('year', $payroll->year)->where('month', $payroll->month)->whereNull('payroll_id')
                ->whereIn('employee_id', PayrollItem::where('payroll_id', $payroll->id)->select('employee_id'))->update(['payroll_id' => $payroll->id]);

            // Penalties above the legal deduction cap are not lost: they are taken from the next month's salary.
            [$nextYear, $nextMonth] = $payroll->month === 12 ? [$payroll->year + 1, 1] : [$payroll->year, $payroll->month + 1];
            foreach ($payroll->items as $item) {
                $excess = (float) ($item->breakdown['penalty_excess'] ?? 0);
                if ($excess > 0.004) {
                    EmployeeAdjustment::create(['employee_id' => $item->employee_id, 'year' => $nextYear, 'month' => $nextMonth, 'type' => 'deduction', 'amount' => $excess,
                        'description' => "مرحَّل من مسير {$payroll->month}/{$payroll->year} (تجاوز سقف الخصم) [carry:{$payroll->id}]", 'created_by' => auth()->id()]);
                }
            }

            $payroll->update(['status' => 'approved', 'approved_by' => auth()->id(), 'approved_at' => now()]);
        });
    }

    /**
     * The month's deduction goes to the loans it was calculated from: each due loan up to its instalment, oldest
     * first. Anything left (an instalment changed after the payroll was calculated) still comes off the employee's
     * loans, so they keep agreeing with the ledger. What each loan received is kept for unapprove().
     */
    protected function repayLoans(Payroll $payroll, PayrollItem $item): void
    {
        $periodEnd = Carbon::create($payroll->year, $payroll->month, 1)->endOfMonth();
        $loans = EmployeeLoan::where('employee_id', $item->employee_id)->where('status', 'active')->orderBy('date')->orderBy('id')->lockForUpdate()->get();
        // Salary paid in advance is recovered before the instalments of ordinary loans.
        $due = $loans->filter(fn ($loan) => $loan->first_deduction_month?->lte($periodEnd))->sortBy(fn ($loan) => $loan->kind === 'salary_advance' ? 0 : 1)->values();
        $remaining = (float) $item->loan_deduction;
        $repayments = [];

        foreach ([[$due, true], [$due->concat($loans->diff($due)), false]] as [$pool, $instalmentOnly]) {
            foreach ($pool as $loan) {
                $open = (float) $loan->amount - (float) $loan->repaid - ($repayments[$loan->id] ?? 0);
                $take = round(min($remaining, $open, $instalmentOnly ? (float) $loan->monthly_installment : $open), 2);
                if ($take > 0) {
                    $repayments[$loan->id] = round(($repayments[$loan->id] ?? 0) + $take, 2);
                    $remaining = round($remaining - $take, 2);
                }
            }
        }

        foreach ($loans->whereIn('id', array_keys($repayments)) as $loan) {
            $repaid = round((float) $loan->repaid + $repayments[$loan->id], 2);
            $loan->update(['repaid' => $repaid, 'status' => $repaid >= (float) $loan->amount - 0.005 ? 'settled' : 'active']);
        }
        $item->update(['breakdown' => array_merge($item->breakdown ?? [], ['loan_repayments' => $repayments])]);
    }

    /**
     * Back to draft before the salaries are paid (e.g. an error found after
     * approval): the accrual is reversed, the loan instalments it recovered
     * are restored and the month's adjustments released for recalculation.
     */
    public function unapprove(Payroll $payroll): void
    {
        DB::transaction(function () use ($payroll) {
            $payroll = Payroll::with('items')->whereKey($payroll->id)->lockForUpdate()->firstOrFail();
            if ($payroll->status !== 'approved' || (float) $payroll->paid_amount > 0.004) {
                throw ValidationException::withMessages(['payroll' => $payroll->status !== 'draft'
                    ? 'المسير مصروف؛ ألغِ صرفه أولاً ثم ألغِ اعتماده.'
                    : 'المسير غير معتمد.']);
            }
            $later = Payroll::whereIn('status', ['approved', 'paid'])
                ->where(fn ($q) => $q->where('year', '>', $payroll->year)->orWhere(fn ($q) => $q->where('year', $payroll->year)->where('month', '>', $payroll->month)))->exists();
            if ($later) {
                throw ValidationException::withMessages(['payroll' => 'يوجد مسير معتمد لشهر لاحق؛ ألغِ اعتماده أولاً.']);
            }

            $this->posting->reverseSource($payroll, 'إلغاء اعتماد مسير '.$payroll->payroll_number);
            app(ProjectTimesheets::class)->forgetCosts($payroll);

            foreach ($payroll->items->where('loan_deduction', '>', 0) as $item) {
                $repayments = $item->breakdown['loan_repayments'] ?? null;
                if ($repayments !== null) {
                    foreach (EmployeeLoan::whereIn('id', array_keys($repayments))->lockForUpdate()->get() as $loan) {
                        $loan->update(['repaid' => max(0, round((float) $loan->repaid - (float) $repayments[$loan->id], 2)), 'status' => 'active']);
                    }

                    continue;
                }

                // Approved before repayments were recorded per loan: back off the most recent loans first.
                $remaining = (float) $item->loan_deduction;
                foreach (EmployeeLoan::where('employee_id', $item->employee_id)->whereIn('status', ['active', 'settled'])->where('repaid', '>', 0)
                    ->orderByDesc('date')->orderByDesc('id')->lockForUpdate()->get() as $loan) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $back = min($remaining, (float) $loan->repaid);
                    $loan->update(['repaid' => round((float) $loan->repaid - $back, 2), 'status' => 'active']);
                    $remaining = round($remaining - $back, 2);
                }
            }
            EmployeeAdjustment::where('payroll_id', $payroll->id)->update(['payroll_id' => null]);
            EmployeeAdjustment::where('description', 'like', '%[carry:'.$payroll->id.']')->whereNull('payroll_id')->delete();

            $payroll->update(['status' => 'draft', 'approved_by' => null, 'approved_at' => null]);
        });
    }

    /**
     * Accrual entry of a payroll: salary expense per cost centre, GOSI, loan
     * repayments, fines held for the workers' fund and the net payable.
     */
    public function postAccrual(Payroll $payroll): JournalEntry
    {
        $payroll->loadMissing('items');
        $date = Carbon::create($payroll->year, $payroll->month, 1)->endOfMonth()->toDateString();
        $lines = [];

        // Salary expense per cost centre (gross less recoveries); disciplinary fines go to the workers' fund.
        $fines = round($payroll->items->sum(fn ($i) => (float) ($i->breakdown['penalties'] ?? 0)), 2);
        // Employees with hours logged on projects in the month: their pay goes to those projects by the hours.
        $timesheets = app(ProjectTimesheets::class);
        $shares = $timesheets->shares($payroll);
        $charges = [];
        if ($shares) {
            // [cost centre | project] => what it carries of the pay and of the employer's GOSI share
            $buckets = [];
            $put = function (?int $cc, ?int $projectId, float $salary, float $gosi) use (&$buckets) {
                $key = ($cc ?? 0).'|'.($projectId ?? 0);
                $buckets[$key] ??= ['cc' => $cc, 'project' => $projectId, 'salary' => 0.0, 'gosi' => 0.0];
                $buckets[$key]['salary'] += $salary;
                $buckets[$key]['gosi'] += $gosi;
            };
            foreach ($payroll->items as $item) {
                $expense = round((float) $item->gross_salary - (float) $item->other_deductions + (float) ($item->breakdown['penalties'] ?? 0), 2);
                $employer = round((float) $item->gosi_employer, 2);
                $leftSalary = $expense;
                $leftGosi = $employer;
                foreach ($expense > 0 ? ($shares[$item->id] ?? []) : [] as $share) {
                    $salary = min(round($expense * $share['ratio'], 2), $leftSalary);
                    $gosi = min(round($employer * $share['ratio'], 2), $leftGosi);
                    $leftSalary = round($leftSalary - $salary, 2);
                    $leftGosi = round($leftGosi - $gosi, 2);
                    $put($share['cost_center_id'], $share['project_id'], $salary, $gosi);
                    $key = $share['project_id'].'|'.($share['boq_item_id'] ?? 0);
                    $charges[$key] ??= ['project_id' => $share['project_id'], 'boq_item_id' => $share['boq_item_id'], 'hours' => 0.0, 'amount' => 0.0];
                    $charges[$key]['hours'] = round($charges[$key]['hours'] + $share['hours'], 2);
                    $charges[$key]['amount'] = round($charges[$key]['amount'] + $salary + $gosi, 2);
                }
                $put($item->cost_center_id ? (int) $item->cost_center_id : null, null, $leftSalary, $leftGosi);
            }
            foreach ($buckets as $bucket) {
                $tag = ['cost_center_id' => $bucket['cc'], 'project_id' => $bucket['project']];
                if (round($bucket['salary'], 2) != 0.0) {
                    $lines[] = ['role' => 'salaries_expense', 'debit' => round($bucket['salary'], 2), 'description' => $bucket['project'] ? 'رواتب وبدلات الشهر (ساعات المشروع)' : 'رواتب وبدلات الشهر'] + $tag;
                }
                if (round($bucket['gosi'], 2) > 0) {
                    $lines[] = ['role' => 'gosi_expense', 'debit' => round($bucket['gosi'], 2), 'description' => 'حصة المنشأة في التأمينات'] + $tag;
                }
            }
        }
        $timesheets->registerCosts($payroll, $date, $charges);
        foreach ($shares ? [] : $payroll->items->groupBy(fn ($i) => $i->cost_center_id ?? 0) as $cc => $items) {
            $expense = round($items->sum('gross_salary') - $items->sum('other_deductions') + $items->sum(fn ($i) => (float) ($i->breakdown['penalties'] ?? 0)), 2);
            if ($expense != 0.0) {
                $lines[] = ['role' => 'salaries_expense', 'debit' => $expense, 'cost_center_id' => $cc ?: null, 'description' => 'رواتب وبدلات الشهر'];
            }
            $employer = round($items->sum('gosi_employer'), 2);
            if ($employer > 0) {
                $lines[] = ['role' => 'gosi_expense', 'debit' => $employer, 'cost_center_id' => $cc ?: null, 'description' => 'حصة المنشأة في التأمينات'];
            }
        }

        $gosi = round((float) $payroll->total_gosi_employee + (float) $payroll->total_gosi_employer, 2);
        if ($gosi > 0) {
            $lines[] = ['role' => 'gosi_payable', 'credit' => $gosi, 'description' => 'اشتراكات التأمينات المستحقة'];
        }
        foreach ($payroll->items->where('loan_deduction', '>', 0) as $item) {
            $lines[] = ['role' => 'employee_advances', 'credit' => (float) $item->loan_deduction, 'party_type' => 'employee', 'party_id' => $item->employee_id, 'description' => 'استقطاع سلفة'];
        }
        if ($fines > 0) {
            $lines[] = ['role' => 'workers_fund', 'credit' => $fines, 'description' => 'جزاءات محسومة لصندوق العمال'];
        }
        $lines[] = ['role' => 'salaries_payable', 'credit' => (float) $payroll->net_total, 'description' => 'صافي الرواتب المستحقة'];

        return $this->posting->post([
            'date' => $date,
            'reference' => $payroll->payroll_number,
            'description' => "استحقاق رواتب شهر {$payroll->month}/{$payroll->year}",
            'source' => $payroll,
            'lines' => array_values(array_filter($lines, fn ($l) => ($l['debit'] ?? 0) > 0 || ($l['credit'] ?? 0) > 0)),
        ]);
    }

    /** Pay the run: all that is left of it, or a part ($amount); it is paid once nothing is left. */
    public function pay(Payroll $payroll, ?int $bankAccountId, string $date, ?float $amount = null): void
    {
        DB::transaction(function () use ($payroll, $bankAccountId, $date, $amount) {
            $payroll = Payroll::whereKey($payroll->id)->lockForUpdate()->firstOrFail();
            if ($payroll->status !== 'approved') {
                throw ValidationException::withMessages(['payroll' => 'يجب اعتماد المسير قبل الصرف.']);
            }
            $remaining = round((float) $payroll->net_total - (float) $payroll->paid_amount, 2);
            $amount = $amount === null ? $remaining : round($amount, 2);
            if ($amount <= 0 || $amount > $remaining + 0.005) {
                throw ValidationException::withMessages(['amount' => 'مبلغ الدفعة يتجاوز المتبقي من صافي المسير.']);
            }
            $part = $amount < $remaining - 0.005 || (float) $payroll->paid_amount > 0.004;

            $this->posting->post([
                'date' => $date,
                'reference' => $payroll->payroll_number,
                'description' => ($part ? 'دفعة من رواتب شهر ' : 'صرف رواتب شهر ')."{$payroll->month}/{$payroll->year}",
                'source' => $payroll,
                'lines' => [
                    ['role' => 'salaries_payable', 'debit' => $amount],
                    ['account_id' => $this->poster->cashAccount($bankAccountId, 'bank_transfer'), 'credit' => $amount],
                ],
            ]);

            $paid = round((float) $payroll->paid_amount + $amount, 2);
            $full = $paid >= (float) $payroll->net_total - 0.005;
            $payroll->update(['status' => $full ? 'paid' : 'approved', 'paid_amount' => $paid, 'bank_account_id' => $bankAccountId, 'payment_date' => $date, 'paid_at' => $full ? now() : null]);
        });
    }

    /**
     * The payment was recorded by mistake (wrong date or bank, or the transfer never went out): its entry is
     * reversed and the run is approved again, waiting to be paid.
     */
    public function unpay(Payroll $payroll): void
    {
        DB::transaction(function () use ($payroll) {
            $payroll = Payroll::whereKey($payroll->id)->lockForUpdate()->firstOrFail();
            if ($payroll->status !== 'paid' && (float) $payroll->paid_amount < 0.005) {
                throw ValidationException::withMessages(['payroll' => 'المسير غير مصروف.']);
            }
            // The accrual came first; every entry standing after it is a payment (one, or several parts).
            $this->posting->entriesFor($payroll)->where('status', JournalEntry::STATUS_POSTED)->whereNull('reversal_of_id')->values()->skip(1)
                ->each(fn (JournalEntry $payment) => $this->posting->reverse($payment, null, 'إلغاء صرف مسير '.$payroll->payroll_number));
            $payroll->update(['status' => 'approved', 'paid_amount' => 0, 'bank_account_id' => null, 'paid_at' => null]);
        });
    }

    /**
     * One row per employee paid in the payroll, in the units the Mudad and
     * bank files use: deductions are whatever separates the earnings from
     * the net pay, so every row satisfies basic + housing + other - deductions = net.
     */
    public function wpsRows(Payroll $payroll): array
    {
        $payroll->loadMissing('items.employee');

        return $payroll->items->filter(fn ($item) => (float) $item->net_salary > 0)->map(function ($item) {
            $e = $item->employee;
            $iban = strtoupper(str_replace(' ', '', (string) $e?->iban));
            $basic = round((float) $item->basic_salary, 2);
            $housing = round((float) $item->housing_allowance, 2);
            $other = round((float) $item->transport_allowance + (float) $item->other_allowances + (float) $item->overtime + (float) $item->bonuses, 2);
            $net = round((float) $item->net_salary, 2);

            return [
                'employee_id' => $e?->id,
                'employee_number' => (string) $e?->employee_number,
                'national_id' => trim((string) $e?->national_id),
                'name' => (string) $e?->name,
                'iban' => $iban,
                'bank_code' => (string) ($e?->bank_code ?: BankSalaryFormats::bankCode($iban)),
                'basic' => $basic,
                'housing' => $housing,
                'other' => $other,
                'deductions' => round($basic + $housing + $other - $net, 2),
                'net' => $net,
            ];
        })->values()->all();
    }

    /** Problems that would make Mudad or the bank reject the salary file. */
    public function wpsIssues(Payroll $payroll): array
    {
        $issues = [];
        $rows = $this->wpsRows($payroll);
        foreach ($rows as $row) {
            $who = $row['name'] ?: '#'.$row['employee_id'];
            if (! preg_match('/^[12]\d{9}$/', $row['national_id'])) {
                $issues[] = "{$who}: رقم الهوية/الإقامة يجب أن يكون 10 أرقام يبدأ بـ 1 أو 2.";
            }
            if (! BankSalaryFormats::validIban($row['iban'])) {
                $issues[] = "{$who}: رقم الآيبان ".($row['iban'] ?: '(فارغ)').' غير صحيح.';
            }
            if ($row['deductions'] < 0) {
                $issues[] = "{$who}: صافي الراتب يتجاوز مجموع الأجر والبدلات.";
            }
        }
        $total = round(array_sum(array_column($rows, 'net')), 2);
        if (abs($total - round((float) $payroll->net_total, 2)) > 0.01) {
            $issues[] = 'مجموع صافي الملف '.number_format($total, 2).' لا يطابق صافي المسير '.number_format((float) $payroll->net_total, 2).'؛ أعد احتساب المسير.';
        }

        return $issues;
    }

    /**
     * Wage Protection salary file in the Mudad upload template.
     */
    public function wpsFile(Payroll $payroll): string
    {
        $establishment = (string) CompanyPolicy::get('hr.wps.mol_establishment_id', '');
        $period = sprintf('%04d-%02d', $payroll->year, $payroll->month);
        $rows = [['Employee ID', 'Employee Name', 'Bank Code', 'IBAN', 'Basic Salary', 'Housing Allowance', 'Other Earnings', 'Deductions', 'Net Salary', 'Payment Period', 'Establishment ID']];
        foreach ($this->wpsRows($payroll) as $r) {
            $rows[] = [$r['national_id'], $r['name'], $r['bank_code'], $r['iban'],
                ...array_map(fn ($v) => number_format($v, 2, '.', ''), [$r['basic'], $r['housing'], $r['other'], $r['deductions'], $r['net']]),
                $period, $establishment];
        }

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            // Neutralise spreadsheet formulas in text cells.
            fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r|]/', $v) ? "'".$v : $v, $row));
        }
        rewind($out);

        return stream_get_contents($out);
    }

    /** Salary upload file in the layout of the company's bank (hr.wps.bank_format). */
    public function bankFile(Payroll $payroll): string
    {
        return app(BankSalaryFormats::class)->render((string) CompanyPolicy::get('hr.wps.bank_format', 'alrajhi'), [
            'mol' => (string) CompanyPolicy::get('hr.wps.mol_establishment_id', ''),
            'gosi' => (string) CompanyPolicy::get('hr.wps.gosi_establishment_id', ''),
            'company_iban' => (string) CompanyPolicy::get('hr.wps.company_iban', ''),
            'value_date' => $payroll->payment_date ? Carbon::parse($payroll->payment_date) : now(),
            'reference' => (string) $payroll->payroll_number,
        ], $this->wpsRows($payroll));
    }
}
