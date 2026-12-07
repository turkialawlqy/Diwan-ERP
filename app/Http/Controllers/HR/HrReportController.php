<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeeLoan;
use App\Models\JournalEntry;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Services\Accounting\AccountMap;
use App\Services\HR\LeaveService;
use App\Services\Settings\CompanyPolicy;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Payroll compliance reports: the monthly GOSI contribution schedule
 * (reconciled to the GOSI payable account) and an indicative Saudization
 * (Nitaqat) ratio by branch and department.
 */
class HrReportController extends Controller
{
    public function gosi(Request $request)
    {
        $month = $this->month($request);
        $report = $this->gosiReport($month);

        if ($request->query('export') === 'csv') {
            abort_unless($request->user()->can('hr.reports.export'), 403);

            return $this->csv("GOSI-{$month->format('Y-m')}.csv",
                ['GOSI No', 'ID', 'Name', 'Nationality', 'Contributory Wage', 'Employee Share', 'Employer Share', 'Total'],
                array_map(fn ($r) => [$r['gosi_number'], $r['national_id'], $r['name'], $r['nationality'], $r['base'], $r['employee'], $r['employer'], $r['total']], $report['rows']));
        }

        return Inertia::render('HR/Reports/Gosi', $report + [
            'filters' => ['month' => $month->format('Y-m')],
            'establishment' => CompanyPolicy::get('hr.wps.gosi_establishment_id', ''),
        ]);
    }

    public function saudization(Request $request)
    {
        $date = Carbon::parse($request->input('date') ?: today())->endOfDay();
        $report = $this->saudizationReport($date);

        if ($request->query('export') === 'csv') {
            abort_unless($request->user()->can('hr.reports.export'), 403);

            return $this->csv("saudization-{$date->format('Y-m-d')}.csv",
                ['Branch', 'Department', 'Headcount', 'Saudis', 'Saudis Counted', 'Non-Saudis', 'Saudization %'],
                array_map(fn ($g) => [$g['branch'], $g['department'], $g['headcount'], $g['saudis'], $g['counted'], $g['non_saudis'], $g['ratio']], $report['groups']));
        }

        return Inertia::render('HR/Reports/Saudization', $report + ['filters' => ['date' => $date->toDateString()]]);
    }

    /**
     * Contributions of the month's approved / paid payrolls, per employee,
     * with the GOSI payable those payrolls credited in the ledger.
     */
    public function gosiReport(Carbon $month): array
    {
        $payrolls = Payroll::where('year', $month->year)->where('month', $month->month)->whereIn('status', ['approved', 'paid'])->pluck('id');
        $items = PayrollItem::with('employee:id,name,national_id,nationality,gosi_number')->whereIn('payroll_id', $payrolls)->get();

        $rows = $items->filter(fn ($i) => (float) $i->gosi_employee + (float) $i->gosi_employer > 0)->map(fn ($i) => [
            'employee_id' => $i->employee_id,
            'gosi_number' => (string) $i->employee?->gosi_number,
            'national_id' => (string) $i->employee?->national_id,
            'name' => (string) $i->employee?->name,
            'nationality' => strtoupper((string) $i->employee?->nationality) === 'SA' ? 'سعودي' : 'غير سعودي',
            'base' => round((float) ($i->breakdown['gosi_base'] ?? ((float) $i->basic_salary + (float) $i->housing_allowance)), 2),
            'employee' => round((float) $i->gosi_employee, 2),
            'employer' => round((float) $i->gosi_employer, 2),
            'total' => round((float) $i->gosi_employee + (float) $i->gosi_employer, 2),
        ])->sortBy('name')->values()->all();

        $totals = [
            'base' => round(array_sum(array_column($rows, 'base')), 2),
            'employee' => round(array_sum(array_column($rows, 'employee')), 2),
            'employer' => round(array_sum(array_column($rows, 'employer')), 2),
            'total' => round(array_sum(array_column($rows, 'total')), 2),
        ];

        $payableId = app(AccountMap::class)->find('gosi_payable');
        $ledger = $payableId ? round((float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.company_id', $this->companyId())
            ->where('e.source_type', (new Payroll)->getMorphClass())->whereIn('e.source_id', $payrolls)
            ->whereNull('e.reversal_of_id')->where('e.status', JournalEntry::STATUS_POSTED)
            ->where('l.account_id', $payableId)->sum('l.credit'), 2) : 0.0;

        return [
            'rows' => $rows,
            'totals' => $totals,
            'ledger' => $ledger,
            'difference' => round($totals['total'] - $ledger, 2),
            'missing_numbers' => count(array_filter($rows, fn ($r) => $r['gosi_number'] === '')),
        ];
    }

    /**
     * Active employees at the date by branch and department. A Saudi counts
     * fully at or above the full wage, half from the half wage, and not at
     * all below (basic + housing, see config hr.saudization).
     */
    public function saudizationReport(Carbon $date): array
    {
        $full = (float) CompanyPolicy::get('hr.saudization.full_wage', 4000);
        $half = (float) CompanyPolicy::get('hr.saudization.half_wage', 3000);

        $employees = Employee::with(['branch:id,name_ar', 'departmentRef:id,name'])
            ->where(fn ($q) => $q->whereNull('hire_date')->orWhereDate('hire_date', '<=', $date))
            ->where(fn ($q) => $q->whereNull('termination_date')->orWhereDate('termination_date', '>', $date))
            ->where(fn ($q) => $q->where('status', '!=', 'terminated')->orWhereNotNull('termination_date'))
            ->get();

        $weight = function (Employee $e) use ($full, $half) {
            if (! $e->isSaudi()) {
                return 0.0;
            }
            $wage = (float) $e->basic_salary + (float) $e->housing_allowance;

            return $wage >= $full ? 1.0 : ($wage >= $half ? 0.5 : 0.0);
        };

        $summarise = function ($group) use ($weight) {
            $saudis = $group->filter->isSaudi();
            $counted = round($saudis->sum($weight), 1);
            $headcount = $group->count();

            return [
                'headcount' => $headcount,
                'saudis' => $saudis->count(),
                'counted' => $counted,
                'non_saudis' => $headcount - $saudis->count(),
                'ratio' => $headcount ? round($counted / $headcount * 100, 1) : 0.0,
                'below_half' => $saudis->filter(fn ($e) => $weight($e) === 0.0)->count(),
            ];
        };

        $groups = $employees->groupBy(fn ($e) => ($e->branch?->name_ar ?? 'المنشأة').'|'.($e->departmentRef?->name ?? $e->department ?? 'بدون قسم'))
            ->map(function ($group, $key) use ($summarise) {
                [$branch, $department] = explode('|', $key, 2);

                return ['branch' => $branch, 'department' => $department] + $summarise($group);
            })->sortBy(['branch', 'department'])->values()->all();

        return [
            'groups' => $groups,
            'total' => $summarise($employees),
            'thresholds' => ['full' => $full, 'half' => $half],
        ];
    }

    /** Documents, visas, insurance, residence permits and passports ending within so many days (or already ended). */
    public function documents(Request $request)
    {
        $days = max(0, min(730, (int) $request->input('days', 60)));
        $type = in_array($request->input('type'), [...EmployeeDocument::TYPES, 'id_expiry', 'passport_expiry'], true) ? $request->input('type') : '';
        $until = today()->addDays($days)->toDateString();
        $rows = collect();
        if (! in_array($type, ['id_expiry', 'passport_expiry'], true)) {
            $rows = EmployeeDocument::with('employee:id,name,employee_number,status')->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', $until)
                ->when($type, fn ($q) => $q->where('type', $type))->whereHas('employee', fn ($q) => $q->where('status', '!=', 'terminated'))
                ->orderBy('expiry_date')->limit(2000)->get()
                ->map(fn ($d) => ['employee_number' => $d->employee->employee_number, 'employee' => $d->employee->name, 'type' => $d->type, 'number' => $d->number, 'expiry_date' => $d->expiry_date->toDateString()]);
        }
        foreach (['id_expiry', 'passport_expiry'] as $field) {
            if ($type && $type !== $field) {
                continue;
            }
            $rows = $rows->concat(Employee::where('status', '!=', 'terminated')->whereNotNull($field)->whereDate($field, '<=', $until)->limit(2000)
                ->get(['id', 'name', 'employee_number', 'national_id', 'passport_number', $field])
                ->map(fn ($e) => ['employee_number' => $e->employee_number, 'employee' => $e->name, 'type' => $field, 'number' => $field === 'id_expiry' ? $e->national_id : $e->passport_number, 'expiry_date' => Carbon::parse($e->{$field})->toDateString()]));
        }
        $rows = $rows->map(fn ($r) => $r + ['days_left' => (int) today()->diffInDays(Carbon::parse($r['expiry_date']), false)])->sortBy('expiry_date')->values()->all();

        return $this->table($request, 'documents', ['employee_number', 'employee', 'type', 'number', 'expiry_date', 'days_left'], $rows, ['days' => $days, 'type' => $type]);
    }

    /** Approved and paid payrolls of a year by month and department. */
    public function payrollSummary(Request $request)
    {
        $year = (int) $request->input('year', today()->year);
        $rows = PayrollItem::query()->join('payrolls', 'payrolls.id', '=', 'payroll_items.payroll_id')
            ->join('employees', 'employees.id', '=', 'payroll_items.employee_id')->leftJoin('departments', 'departments.id', '=', 'employees.department_id')
            ->where('payrolls.year', $year)->whereIn('payrolls.status', ['approved', 'paid'])
            ->groupBy('payrolls.month', 'departments.id', 'departments.name')->orderBy('payrolls.month')->orderBy('departments.name')
            ->get([
                'payrolls.month as month', 'departments.name as department', DB::raw('COUNT(*) as employees'), DB::raw('SUM(payroll_items.gross_salary) as gross'),
                DB::raw('SUM(payroll_items.overtime) as overtime'), DB::raw('SUM(payroll_items.deductions) as deductions'), DB::raw('SUM(payroll_items.gosi_employer) as gosi_employer'), DB::raw('SUM(payroll_items.net_salary) as net'),
            ])
            ->map(fn ($r) => ['month' => sprintf('%d-%02d', $year, $r->month), 'department' => $r->department ?: '—', 'employees' => (int) $r->employees, 'gross' => round((float) $r->gross, 2),
                'overtime' => round((float) $r->overtime, 2), 'deductions' => round((float) $r->deductions, 2), 'gosi_employer' => round((float) $r->gosi_employer, 2), 'net' => round((float) $r->net, 2)])->all();

        return $this->table($request, 'payroll-summary', ['month', 'department', 'employees', 'gross', 'overtime', 'deductions', 'gosi_employer', 'net'], $rows, ['year' => $year]);
    }

    /** Annual leave of the employees at work: accrued, used, forfeited and what remains today. */
    public function leaveBalances(Request $request, LeaveService $leaves)
    {
        $search = trim((string) $request->input('search', ''));
        $rows = Employee::with('departmentRef:id,name')->where('status', 'active')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('employee_number', 'like', "%{$search}%")))
            ->orderBy('name')->limit(500)->get()
            ->map(function ($e) use ($leaves) {
                $b = $leaves->balance($e);

                return ['employee_number' => $e->employee_number, 'employee' => $e->name, 'department' => $e->departmentRef?->name ?: '—', 'hire_date' => $e->hire_date ? Carbon::parse($e->hire_date)->toDateString() : null,
                    'accrued' => round((float) $b['accrued'] + (float) ($b['opening'] ?? 0), 2), 'used' => round((float) $b['used'], 2), 'forfeited' => round((float) ($b['forfeited'] ?? 0), 2), 'balance' => round((float) $b['balance'], 2)];
            })->all();

        return $this->table($request, 'leave-balances', ['employee_number', 'employee', 'department', 'hire_date', 'accrued', 'used', 'forfeited', 'balance'], $rows, ['search' => $search]);
    }

    /** Advances and salaries paid early that are still owed. */
    public function loans(Request $request)
    {
        $rows = EmployeeLoan::with('employee:id,name,employee_number')->where('status', 'active')->orderBy('date')->limit(2000)->get()
            ->map(fn ($l) => ['employee_number' => $l->employee?->employee_number, 'employee' => $l->employee?->name, 'kind' => $l->kind ?: 'loan', 'date' => $l->date?->toDateString(), 'amount' => round((float) $l->amount, 2),
                'repaid' => round((float) $l->repaid, 2), 'remaining' => round((float) $l->amount - (float) $l->repaid, 2), 'installment' => round((float) $l->monthly_installment, 2)])->all();

        return $this->table($request, 'loans', ['employee_number', 'employee', 'kind', 'date', 'amount', 'repaid', 'remaining', 'installment'], $rows, []);
    }

    /** A month of attendance per employee: days present and absent, hours worked, lateness and overtime. */
    public function attendance(Request $request)
    {
        $month = $this->month($request);
        $rows = AttendanceRecord::query()->join('employees', 'employees.id', '=', 'attendance_records.employee_id')
            ->whereBetween('attendance_records.date', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()])
            ->groupBy('employees.id', 'employees.employee_number', 'employees.name')->orderBy('employees.name')->limit(5000)
            ->get([
                'employees.employee_number as employee_number', 'employees.name as employee',
                DB::raw("SUM(CASE WHEN attendance_records.status = 'absent' THEN 0 ELSE 1 END) as present"), DB::raw("SUM(CASE WHEN attendance_records.status = 'absent' THEN 1 ELSE 0 END) as absent"),
                DB::raw('SUM(attendance_records.worked_minutes) as worked'), DB::raw('SUM(attendance_records.late_minutes) as late'), DB::raw('SUM(attendance_records.overtime_minutes) as overtime'),
            ])
            ->map(fn ($r) => ['employee_number' => $r->employee_number, 'employee' => $r->employee, 'present' => (int) $r->present, 'absent' => (int) $r->absent,
                'worked_hours' => round((int) $r->worked / 60, 2), 'late_minutes' => (int) $r->late, 'overtime_hours' => round((int) $r->overtime / 60, 2)])->all();

        return $this->table($request, 'attendance', ['employee_number', 'employee', 'present', 'absent', 'worked_hours', 'late_minutes', 'overtime_hours'], $rows, ['month' => $month->format('Y-m')]);
    }

    /** One page for the plain tabular reports, and their CSV. */
    protected function table(Request $request, string $report, array $columns, array $rows, array $filters)
    {
        if ($request->query('export') === 'csv') {
            abort_unless($request->user()->can('hr.reports.export'), 403);

            return $this->csv("hr-{$report}-".today()->toDateString().'.csv', $columns, array_map(fn ($r) => array_map(fn ($c) => $r[$c] ?? '', $columns), $rows));
        }

        return Inertia::render('HR/Reports/Table', ['report' => $report, 'columns' => $columns, 'rows' => $rows, 'filters' => (object) $filters]);
    }

    protected function month(Request $request): Carbon
    {
        $value = (string) $request->input('month', '');

        return preg_match('/^\d{4}-\d{2}$/', $value) ? Carbon::createFromFormat('Y-m-d', $value.'-01')->startOfDay() : today()->startOfMonth();
    }

    protected function companyId(): ?int
    {
        return app(TenantManager::class)->getTenantId();
    }

    protected function csv(string $name, array $header, array $rows)
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header);
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r|]/', $v) ? "'".$v : $v, $row));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
