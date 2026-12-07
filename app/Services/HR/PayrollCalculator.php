<?php

namespace App\Services\HR;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeAdjustment;
use App\Models\EmployeeLoan;
use App\Models\EmployeePayItem;
use App\Models\EmployeeSalaryChange;
use App\Models\LeaveRequest;
use App\Services\Settings\CompanyPolicy;
use App\Services\Tax\CountryFeatures;
use App\Services\Tax\TaxProfile;
use Illuminate\Support\Carbon;

/**
 * One employee's pay for one month under the Saudi Labour Law:
 *  - 30-day salary month; joiners / leavers prorated by days in service;
 *  - absence and unpaid leave deducted at the daily wage;
 *  - sick leave paid in tiers (full / 75% / unpaid) across the year;
 *  - overtime = hours x (hourly wage + 50% of hourly basic, or + a sum per hour), or hours x a fixed hourly rate (company policy);
 *  - GOSI on basic + housing (+ flagged allowances), within the legal bounds;
 *  - loan / penalty deductions capped at half of the wage.
 */
class PayrollCalculator
{
    /** What the month's calculation reads, loaded once for many employees: [period => 'Y-m', employee id => rows]. */
    protected array $loaded = ['period' => null, 'rows' => []];

    /** Saudi insurance applies or not, per branch. */
    protected array $gosiBranches = [];

    public function __construct(protected LeaveService $leaves) {}

    /**
     * Read in a few queries everything calculate() needs for these employees (pay items, salary changes, leave,
     * attendance, adjustments, loans), instead of some fifteen queries for each of them.
     *
     * @param  iterable<Employee>  $employees
     */
    public function preload(iterable $employees, int $year, int $month): void
    {
        $from = Carbon::create($year, $month, 1)->startOfDay();
        $to = $from->copy()->endOfMonth()->startOfDay();
        $period = $from->format('Y-m');
        if ($this->loaded['period'] !== $period) {
            $this->loaded = ['period' => $period, 'rows' => []];
        }
        $range = [$from->toDateString(), $to->toDateString().' 23:59:59'];

        foreach (collect($employees)->pluck('id')->chunk(1000) as $ids) {
            $ids = $ids->all();
            $rows = array_fill_keys($ids, null);
            $by = fn ($query) => $query->get()->groupBy('employee_id');

            $payItems = $by(EmployeePayItem::whereIn('employee_id', $ids)
                ->where(fn ($q) => $q->whereNull('start_date')->orWhereDate('start_date', '<=', $to))
                ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from)));
            $changes = $by(EmployeeSalaryChange::whereIn('employee_id', $ids)->whereDate('effective_date', '>', $from)->orderBy('effective_date')->orderBy('id'));
            // Approved leave from the start of the year (the sick tiers run across the year) to the end of the month.
            $leaves = $by(LeaveRequest::with('type:id,pay_rule')->whereIn('employee_id', $ids)->where('status', 'approved')
                ->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from->copy()->startOfYear()));
            $absent = AttendanceRecord::whereIn('employee_id', $ids)->where('status', 'absent')->whereBetween('date', $range)->get(['employee_id', 'date'])->groupBy('employee_id');
            $minutes = AttendanceRecord::whereIn('employee_id', $ids)->whereBetween('date', $range)
                ->selectRaw('employee_id, SUM(late_minutes) as late, SUM(overtime_minutes) as overtime, SUM(COALESCE(overtime_approved_minutes, 0)) as approved')
                ->groupBy('employee_id')->get()->keyBy('employee_id');
            $adjustments = $by(EmployeeAdjustment::whereIn('employee_id', $ids)->where('year', $year)->where('month', $month));
            $loans = $by(EmployeeLoan::whereIn('employee_id', $ids)->where('status', 'active')->whereDate('first_deduction_month', '<=', $to));

            foreach ($ids as $id) {
                $this->loaded['rows'][$id] = [
                    'payItems' => $payItems[$id] ?? collect(),
                    'changes' => $changes[$id] ?? collect(),
                    'leaves' => $leaves[$id] ?? collect(),
                    'absent' => ($absent[$id] ?? collect())->pluck('date'),
                    'late' => (int) ($minutes[$id]->late ?? 0),
                    'overtime' => (int) ($minutes[$id]->overtime ?? 0),
                    'overtime_approved' => (int) ($minutes[$id]->approved ?? 0),
                    'adjustments' => $adjustments[$id] ?? collect(),
                    'loans' => $loans[$id] ?? collect(),
                ];
            }
        }
    }

    /** Drop what preload() read (the figures may change before the next calculation). */
    public function forget(): void
    {
        $this->loaded = ['period' => null, 'rows' => []];
    }

    public function calculate(Employee $employee, int $year, int $month): array
    {
        $from = Carbon::create($year, $month, 1)->startOfDay();
        $to = $from->copy()->endOfMonth()->startOfDay();
        // One employee asked on his own (a preview, a single recalculation): read fresh.
        $alone = $this->loaded['period'] !== $from->format('Y-m') || ! isset($this->loaded['rows'][$employee->id]);
        if ($alone) {
            $this->preload([$employee], $year, $month);
        }
        $data = $this->loaded['rows'][$employee->id];
        if ($alone) {
            unset($this->loaded['rows'][$employee->id]);
        }
        $monthDays = (int) CompanyPolicy::get('hr.month_days', 30);
        $calendarDays = $from->daysInMonth;

        // Days in service this month, scaled to the 30-day salary month.
        $serviceStart = $employee->hire_date && $employee->hire_date->gt($from) ? $employee->hire_date->copy() : $from->copy();
        $serviceEnd = $employee->termination_date && $employee->termination_date->lt($to) ? $employee->termination_date->copy() : $to->copy();
        $inService = $serviceEnd->lt($serviceStart) ? 0 : (int) round($serviceStart->diffInDays($serviceEnd)) + 1;
        $daysWorked = $inService >= $calendarDays ? $monthDays : (int) round($inService * $monthDays / $calendarDays);
        $ratio = $daysWorked / $monthDays;

        $payItems = $data['payItems'];
        $extraAllowances = (float) $payItems->where('kind', 'allowance')->sum('amount');
        $fixedDeductions = (float) $payItems->where('kind', 'deduction')->sum('amount');

        // Pay in effect on each day of the month (salary changes take effect on their date).
        $changes = $data['changes'];
        $payOn = function (Carbon $day) use ($employee, $changes) {
            $next = $changes->first(fn ($c) => $c->effective_date->gt($day));
            $source = $next ? $next->previous : $employee->only(EmployeeSalaryChange::FIELDS);

            return array_map(fn ($f) => (float) ($source[$f] ?? 0), array_combine(EmployeeSalaryChange::FIELDS, EmployeeSalaryChange::FIELDS));
        };

        $current = $payOn($to);
        $basic = $current['basic_salary'];
        $housing = $current['housing_allowance'];
        $transport = $current['transport_allowance'];
        $other = $current['other_allowances'] + $extraAllowances;
        $monthlyWage = $basic + $housing + $transport + $other;
        $dailyWage = $monthlyWage / $monthDays;

        // Absence (attendance) and unpaid leave. A day marked absent inside
        // approved leave is already settled by the leave's pay rule.
        $leaveRanges = $data['leaves'];
        $absentDays = $data['absent']
            ->reject(fn ($date) => $leaveRanges->contains(fn ($l) => Carbon::parse($date)->betweenIncluded($l->start_date->copy()->startOfDay(), $l->end_date->copy()->startOfDay())))
            ->count();
        $unpaidLeave = $this->leaves->daysOf($leaveRanges, 'unpaid', $from, $to);
        $sickDeductionDays = $this->sickDeductionDays($leaveRanges, $from, $to);
        // Away without pay for every day in service this month: the whole month's wage, whatever the month's length
        // (28 days of February are a full month, not 28 thirtieths of one).
        $unpaidForWage = $inService > 0 && $unpaidLeave >= $inService ? max($unpaidLeave, $daysWorked) : $unpaidLeave;
        $absence = round($dailyWage * ($absentDays + $unpaidForWage + $sickDeductionDays), 2);

        // Lateness, when the company's work regulation deducts it: minutes beyond the monthly allowance at the minute wage.
        $lateMinutes = $data['late'];
        $lateDeducted = 0;
        if (CompanyPolicy::get('hr.late_deduction.enabled', false)) {
            $lateDeducted = max(0, $lateMinutes - (int) CompanyPolicy::get('hr.late_deduction.monthly_grace_minutes', 0));
            $absence = round($absence + $lateDeducted * $monthlyWage / ($monthDays * (float) CompanyPolicy::get('hr.hours_per_day', 8) * 60), 2);
        }

        // Overtime: the hours entered on the payroll, plus the minutes read from attendance (only the approved ones
        // when the company approves overtime before paying it).
        $adjustments = $data['adjustments'];
        $overtimeRule = (array) CompanyPolicy::get('hr.overtime', []);
        $needsApproval = (bool) ($overtimeRule['requires_approval'] ?? false);
        $overtimeHours = (float) $adjustments->where('type', 'overtime_hours')->sum('amount') + ($needsApproval ? $data['overtime_approved'] : $data['overtime']) / 60;
        $hoursPerMonth = $monthDays * (int) CompanyPolicy::get('hr.hours_per_day', 8);
        // An hour is priced from the wage (hourly wage + the premium on the basic hourly wage), or at a fixed amount:
        // the employee's own rate when his file has one, else the company's.
        $overtimeMode = in_array($overtimeRule['mode'] ?? null, ['fixed', 'premium_amount'], true) ? $overtimeRule['mode'] : 'premium';
        // The premium on top of the hourly wage: a share of the basic hourly wage, or a sum of money per hour.
        $overtimeRate = match ($overtimeMode) {
            'fixed' => (float) ($employee->overtime_hourly_rate ?? $overtimeRule['fixed_rate'] ?? 0),
            'premium_amount' => $monthlyWage / $hoursPerMonth + (float) ($overtimeRule['premium_amount'] ?? 0),
            default => $monthlyWage / $hoursPerMonth + CompanyPolicy::get('hr.overtime_premium', 0.5) * $basic / $hoursPerMonth,
        };
        $overtime = round($overtimeHours * $overtimeRate, 2);

        $bonuses = round((float) $adjustments->whereIn('type', ['bonus', 'commission'])->sum('amount'), 2);
        $penalties = round((float) $adjustments->whereIn('type', ['penalty', 'deduction'])->sum('amount') + $fixedDeductions, 2);
        $disciplinary = round((float) $adjustments->where('type', 'penalty')->sum('amount'), 2);

        $earned = ['basic_salary' => $basic * $ratio, 'housing_allowance' => $housing * $ratio, 'transport_allowance' => $transport * $ratio, 'other_allowances' => $other * $ratio];
        $midMonth = $changes->filter(fn ($c) => $c->effective_date->lte($to));
        if ($midMonth->isNotEmpty() && $inService > 0) {
            // Each stretch of the month at the pay then in effect, by calendar days in service.
            $earned = array_fill_keys(EmployeeSalaryChange::FIELDS, 0.0);
            $bounds = $midMonth->map(fn ($c) => $c->effective_date->copy()->startOfDay())->unique(fn ($d) => $d->toDateString())->values()->prepend($from->copy())->push($to->copy()->addDay());
            for ($i = 0; $i < $bounds->count() - 1; $i++) {
                $start = $bounds[$i]->max($serviceStart);
                $end = $bounds[$i + 1]->copy()->subDay()->min($serviceEnd);
                if ($end->lt($start)) {
                    continue;
                }
                $days = (int) round($start->diffInDays($end)) + 1;
                foreach ($payOn($start) as $field => $amount) {
                    $earned[$field] += $amount * $days / $calendarDays;
                }
            }
            $earned['other_allowances'] += $extraAllowances * $ratio;
        }
        $earnedBasic = round($earned['basic_salary'], 2);
        $earnedHousing = round($earned['housing_allowance'], 2);
        $earnedTransport = round($earned['transport_allowance'], 2);
        $earnedOther = round($earned['other_allowances'], 2);
        // Absence can take the month's wage to nil, never below.
        $absence = min($absence, round($earnedBasic + $earnedHousing + $earnedTransport + $earnedOther, 2));
        $gross = round($earnedBasic + $earnedHousing + $earnedTransport + $earnedOther + $overtime + $bonuses - $absence, 2);

        [$gosiEmployee, $gosiEmployer, $gosiBase] = $this->gosi($employee, $basic + $housing + (float) $payItems->where('kind', 'allowance')->where('gosi_applicable', true)->sum('amount'), $ratio, $to);

        // Loans and penalties within half the wage (Art. 92).
        $cap = max(0, round($gross * CompanyPolicy::get('hr.max_deduction_ratio', 0.5), 2));
        // What the cap leaves unapplied (from this month's adjustments, not recurring pay items) moves to next month.
        $penaltyExcess = round(max(0, min($penalties - $cap, $penalties - $fixedDeductions)), 2);
        $penalties = min($penalties, $cap);
        // Disciplinary fines are not the employer's income (Art. 72): they are held for the workers' fund.
        $disciplinary = min($disciplinary, $penalties);
        $loanDue = round($data['loans']->where('kind', '!=', 'salary_advance')->sum(fn ($loan) => min((float) $loan->monthly_installment, (float) $loan->amount - (float) $loan->repaid)), 2);
        $loanDeduction = round(min($loanDue, max(0, $cap - $penalties)), 2);
        // Salary paid in advance (before a leave) is the employee's own pay received early: it comes back whole,
        // outside the cap on deductions, up to what the month pays; ordinary loans then take what is left.
        $advanceDue = round($data['loans']->where('kind', 'salary_advance')->sum(fn ($loan) => (float) $loan->amount - (float) $loan->repaid), 2);
        $salaryAdvance = round(min($advanceDue, max(0, $gross - $penalties - $gosiEmployee)), 2);
        if ($salaryAdvance > 0) {
            $loanDeduction = round(min($loanDeduction, max(0, $gross - $penalties - $gosiEmployee - $salaryAdvance)) + $salaryAdvance, 2);
        }
        $loanDue = round($loanDue + $advanceDue, 2);

        // The contribution is due on the registered wage even in a month with little or no pay (unpaid leave):
        // what the month's pay cannot bear is carried by the employer, so that nobody's net pay is negative.
        $gosiShortfall = round(max(0, $gosiEmployee - max(0, $gross - $loanDeduction - $penalties)), 2);
        $gosiEmployee = round($gosiEmployee - $gosiShortfall, 2);
        $gosiEmployer = round($gosiEmployer + $gosiShortfall, 2);

        $net = round($gross - $gosiEmployee - $loanDeduction - $penalties, 2);

        return [
            'employee_id' => $employee->id,
            'days_worked' => $daysWorked,
            'basic_salary' => $earnedBasic,
            'housing_allowance' => $earnedHousing,
            'transport_allowance' => $earnedTransport,
            'other_allowances' => $earnedOther,
            'allowances' => round($earnedHousing + $earnedTransport + $earnedOther, 2),
            'overtime' => $overtime,
            'bonuses' => $bonuses,
            'absence_deduction' => $absence,
            'loan_deduction' => $loanDeduction,
            'other_deductions' => $penalties,
            'gosi_employee' => $gosiEmployee,
            'gosi_employer' => $gosiEmployer,
            'gross_salary' => $gross,
            'deductions' => round($gosiEmployee + $loanDeduction + $penalties, 2),
            'net_salary' => $net,
            'cost_center_id' => $employee->cost_center_id ?? $employee->departmentRef?->cost_center_id,
            'breakdown' => [
                'absent_days' => $absentDays,
                'unpaid_leave_days' => $unpaidLeave,
                'sick_deduction_days' => $sickDeductionDays,
                'late_minutes' => $lateMinutes,
                'late_deducted_minutes' => $lateDeducted,
                'overtime_hours' => round($overtimeHours, 2),
                'overtime_rate' => round($overtimeRate, 4),
                'overtime_mode' => $overtimeMode,
                'overtime_unapproved_minutes' => $needsApproval ? max(0, $data['overtime'] - $data['overtime_approved']) : 0,
                'gosi_base' => $gosiBase,
                'gosi_shortfall' => $gosiShortfall,
                'loan_due' => $loanDue,
                'salary_advance' => $salaryAdvance,
                'deduction_cap' => $cap,
                'penalty_excess' => $penaltyExcess,
                'penalties' => $disciplinary,
            ],
        ];
    }

    /**
     * GOSI contributions on the contribution wage (bounded), prorated for partial months.
     *
     * @return array{0: float, 1: float, 2: float} [employee, employer, base]
     */
    public function gosi(Employee $employee, float $wage, float $ratio, Carbon $periodEnd): array
    {
        // GOSI exists only in Saudi Arabia: an employee of a branch in another country pays none.
        if (! $employee->gosi_registered || ! ($this->gosiBranches[(int) $employee->branch_id] ??= CountryFeatures::has('gosi', TaxProfile::forBranch($employee->branch_id ?: null)))) {
            return [0.0, 0.0, 0.0];
        }

        $cfg = CompanyPolicy::get('hr.gosi');
        $base = min(max($wage, $employee->isSaudi() ? $cfg['min_wage'] : 0), $cfg['max_wage']) * $ratio;

        if (! $employee->isSaudi()) {
            return [round($base * $cfg['non_saudi_employee_rate'], 2), round($base * $cfg['non_saudi_employer_rate'], 2), round($base, 2)];
        }

        $employeeRate = $cfg['saudi_employee_rate'];
        $employerRate = $cfg['saudi_employer_rate'];

        // New entrants under the 2024 law: higher annuity share, phased in each July.
        if ($employee->gosi_join_date && $employee->gosi_join_date->gte(Carbon::parse($cfg['new_law_start']))) {
            $baseAnnuity = (float) ($cfg['base_annuity_rate'] ?? 0.09);
            $annuity = $baseAnnuity;
            foreach ($cfg['new_entrant_annuity'] as $from => $rate) {
                if ($periodEnd->gte(Carbon::parse($from))) {
                    $annuity = $rate;
                }
            }
            $employeeRate += $annuity - $baseAnnuity;
            $employerRate += $annuity - $baseAnnuity;
        }

        return [round($base * $employeeRate, 2), round($base * $employerRate, 2), round($base, 2)];
    }

    /**
     * Sick days in this month paid at a reduced rate, expressed as days of
     * deduction (the 75% tier counts as a quarter day each).
     */
    protected function sickDeductionDays($leaves, Carbon $from, Carbon $to): float
    {
        $yearStart = $from->copy()->startOfYear();
        $before = $this->leaves->daysOf($leaves, 'sick_tiers', $yearStart, $from->copy()->subDay());
        $now = $this->leaves->daysOf($leaves, 'sick_tiers', $from, $to);
        if ($now <= 0) {
            return 0.0;
        }

        $deduction = 0.0;
        $cursor = $before;
        $remaining = $now;
        $tierEnd = 0;
        foreach (CompanyPolicy::get('hr.sick_tiers') as [$length, $pay]) {
            $tierEnd += $length;
            $inTier = max(0, min($remaining, $tierEnd - $cursor));
            $deduction += $inTier * (1 - $pay);
            $cursor += $inTier;
            $remaining -= $inTier;
        }

        return $deduction + $remaining; // beyond the last tier: unpaid
    }
}
