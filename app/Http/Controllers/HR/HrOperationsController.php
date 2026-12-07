<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\BankAccount;
use App\Models\CostCenter;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeShiftAssignment;
use App\Models\EndOfServiceSettlement;
use App\Models\JobPosition;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\WorkShift;
use App\Rules\BranchBox;
use App\Services\HR\AttendanceService;
use App\Services\HR\EmployeeFinanceService;
use App\Services\HR\LeaveService;
use App\Services\Settings\CompanyPolicy;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Organisation, attendance, leave, loans and end-of-service settlements.
 */
class HrOperationsController extends Controller
{
    // ----- Organisation -----

    public function organization()
    {
        return Inertia::render('HR/Organization', [
            'departments' => Department::with(['parent:id,name', 'costCenter:id,code,name_ar', 'manager:id,name'])->withCount('employees')->orderBy('name')->get(),
            'employees' => Employee::where('status', '!=', 'terminated')->orderBy('name')->limit(1000)->get(['id', 'name']),
            'positions' => JobPosition::orderBy('title')->get(),
            'shifts' => WorkShift::orderBy('name')->get(),
            'assignments' => EmployeeShiftAssignment::with(['employee:id,name', 'shift:id,name'])->whereDate('end_date', '>=', today()->toDateString())
                ->orderBy('start_date')->orderBy('employee_id')->limit(300)->get(['id', 'employee_id', 'shift_id', 'start_date', 'end_date']),
            'costCenters' => CostCenter::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name_ar']),
        ]);
    }

    public function storeDepartment(Request $request)
    {
        $department = Department::create($this->departmentData($request));

        if ($json = $this->createdResponse($request, $department, $department->name)) {
            return $json;
        }

        return back()->with('success', 'تمت إضافة الإدارة');
    }

    public function updateDepartment(Request $request, Department $department)
    {
        $data = $this->departmentData($request);
        // A department is not placed under itself or under one of its own sections.
        for ($parent = $data['parent_id'] ?? null, $guard = 0; $parent && $guard < 50; $guard++) {
            if ((int) $parent === (int) $department->id) {
                throw ValidationException::withMessages(['parent_id' => 'لا توضع الإدارة تحت نفسها أو تحت أحد أقسامها.']);
            }
            $parent = Department::whereKey($parent)->value('parent_id');
        }
        $department->update($data);

        return back()->with('success', 'تم تحديث الإدارة');
    }

    /** The manager handles the administrative requests of the department's employees. */
    protected function departmentData(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'parent_id' => 'nullable|tenant_exists:departments,id',
            'cost_center_id' => 'nullable|tenant_exists:cost_centers,id',
            'manager_employee_id' => 'nullable|tenant_exists:employees,id',
        ]);
    }

    public function destroyDepartment(Department $department)
    {
        if (Employee::withTrashed()->where('department_id', $department->id)->exists() || Department::where('parent_id', $department->id)->exists()) {
            throw ValidationException::withMessages(['department' => 'لا تُحذف إدارة لها موظفون أو أقسام تابعة؛ انقلهم أولاً.']);
        }
        $department->delete();

        return back()->with('success', 'تم حذف الإدارة');
    }

    public function updatePosition(Request $request, JobPosition $position)
    {
        $position->update($request->validate(['title' => 'required|string|max:255', 'grade' => 'nullable|string|max:30']));

        return back()->with('success', 'تم تحديث المسمى الوظيفي');
    }

    public function destroyPosition(JobPosition $position)
    {
        if (Employee::withTrashed()->where('position_id', $position->id)->exists()) {
            throw ValidationException::withMessages(['position' => 'المسمى الوظيفي مستخدم في ملفات موظفين؛ لا يُحذف.']);
        }
        $position->delete();

        return back()->with('success', 'تم حذف المسمى الوظيفي');
    }

    public function storePosition(Request $request)
    {
        $position = JobPosition::create($request->validate(['title' => 'required|string|max:255', 'grade' => 'nullable|string|max:30']));

        if ($json = $this->createdResponse($request, $position, $position->title)) {
            return $json;
        }

        return back()->with('success', 'تمت إضافة المسمى الوظيفي');
    }

    protected function shiftData(Request $request): array
    {
        $request->merge(['start_time' => substr((string) $request->input('start_time'), 0, 5), 'end_time' => substr((string) $request->input('end_time'), 0, 5)]);

        return $request->validate([
            'name' => 'required|string|max:100',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i',
            'break_minutes' => 'required|integer|min:0|max:240',
            'grace_minutes' => 'required|integer|min:0|max:120',
            'work_days' => 'required|array|min:1',
            'work_days.*' => 'integer|between:1,7',
            'is_default' => 'boolean',
        ]);
    }

    /** The new times apply to attendance recorded from now on; days already recorded keep their figures. */
    public function updateShift(Request $request, WorkShift $shift)
    {
        $validated = $this->shiftData($request);
        if (! empty($validated['is_default'])) {
            WorkShift::where('is_default', true)->whereKeyNot($shift->id)->update(['is_default' => false]);
        }
        $shift->update($validated);

        return back()->with('success', 'تم تحديث الوردية');
    }

    public function destroyShift(WorkShift $shift)
    {
        if (Employee::withTrashed()->where('shift_id', $shift->id)->exists()) {
            throw ValidationException::withMessages(['shift' => 'الوردية مسندة لموظفين؛ انقلهم إلى وردية أخرى أولاً.']);
        }
        $shift->delete();

        return back()->with('success', 'تم حذف الوردية');
    }

    /**
     * Shifts by date: one shift for a period, or a rotation of several shifts changing every so many days,
     * for one employee or everyone in a department. A later assignment overrides an earlier one on the same day.
     */
    public function storeShiftAssignment(Request $request)
    {
        $data = $request->validate([
            'employee_id' => 'nullable|required_without:department_id|tenant_exists:employees,id',
            'department_id' => 'nullable|required_without:employee_id|tenant_exists:departments,id',
            'shift_ids' => 'required|array|min:1|max:6',
            'shift_ids.*' => 'required|tenant_exists:work_shifts,id',
            'every_days' => 'nullable|integer|min:1|max:90',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);
        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->startOfDay();
        if ($start->diffInDays($end) > 366) {
            throw ValidationException::withMessages(['end_date' => 'مدة جدول الورديات لا تتجاوز سنة.']);
        }
        $employees = ! empty($data['employee_id'])
            ? [(int) $data['employee_id']]
            : Employee::where('department_id', $data['department_id'])->where('status', 'active')->limit(1000)->pluck('id')->all();
        if (! $employees) {
            throw ValidationException::withMessages(['department_id' => 'لا موظفين على رأس العمل في هذه الإدارة.']);
        }
        $shifts = array_values($data['shift_ids']);
        $step = count($shifts) > 1 ? (int) ($data['every_days'] ?? 7) : (int) $start->diffInDays($end) + 1;
        $periods = [];
        for ($from = $start->copy(), $i = 0; $from->lte($end); $from->addDays($step), $i++) {
            $periods[] = [$shifts[$i % count($shifts)], $from->toDateString(), min($from->copy()->addDays($step - 1), $end)->toDateString()];
        }
        $company = app(TenantManager::class)->getCompany()?->id;
        $rows = [];
        foreach ($employees as $employee) {
            foreach ($periods as [$shift, $from, $until]) {
                $rows[] = ['company_id' => $company, 'employee_id' => $employee, 'shift_id' => $shift, 'start_date' => $from, 'end_date' => $until, 'created_at' => now(), 'updated_at' => now()];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            EmployeeShiftAssignment::insert($chunk);
        }

        return back()->with('success', 'تم حفظ جدول الورديات');
    }

    public function destroyShiftAssignment(EmployeeShiftAssignment $assignment)
    {
        $assignment->delete();

        return back()->with('success', 'حُذف إسناد الوردية');
    }

    public function storeShift(Request $request)
    {
        $validated = $this->shiftData($request);
        if (! empty($validated['is_default'])) {
            WorkShift::where('is_default', true)->update(['is_default' => false]);
        }
        $shift = WorkShift::create($validated);

        if ($json = $this->createdResponse($request, $shift, $shift->name)) {
            return $json;
        }

        return back()->with('success', 'تمت إضافة الوردية');
    }

    // ----- Attendance -----

    public function attendance(Request $request)
    {
        $date = Carbon::parse($request->input('date', now()->toDateString()));
        $search = trim((string) $request->input('search'));
        // A page of employees at a time; the day's records are read for that page only.
        $employees = Employee::where('status', 'active')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('employee_number', 'like', "%{$search}%")))
            ->orderBy('name')->paginate(min(200, max(10, (int) $request->input('per_page', 100))), ['id', 'name', 'employee_number', 'shift_id'])->withQueryString();
        $day = [$date->toDateString(), $date->toDateString().' 23:59:59'];
        $month = [$date->copy()->startOfMonth()->toDateString(), $date->copy()->endOfMonth()->toDateString().' 23:59:59'];

        return Inertia::render('HR/Attendance', [
            'date' => $date->toDateString(),
            'search' => $search,
            'employees' => $employees,
            'records' => AttendanceRecord::whereIn('employee_id', $employees->pluck('id'))->whereBetween('date', $day)->get()->keyBy('employee_id'),
            // By the date range, so the (company, date) index serves it.
            'summary' => AttendanceRecord::whereBetween('date', $month)
                ->selectRaw('status, COUNT(*) as total, SUM(late_minutes) as late, SUM(overtime_minutes) as overtime')->groupBy('status')->get(),
            'overtime' => [
                'requires_approval' => (bool) CompanyPolicy::get('hr.overtime.requires_approval', false),
                'waiting' => AttendanceRecord::whereBetween('date', $month)->where('overtime_minutes', '>', 0)->whereNull('overtime_approved_minutes')->count(),
            ],
        ]);
    }

    /** Overtime read from attendance, day by day, to approve before payroll pays it. */
    public function overtime(Request $request)
    {
        $month = Carbon::parse(preg_match('/^\d{4}-\d{2}$/', (string) $request->input('month')) ? $request->input('month').'-01' : now()->startOfMonth()->toDateString());
        $status = in_array($request->input('status'), ['waiting', 'decided', 'all'], true) ? $request->input('status') : 'waiting';
        $range = [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString().' 23:59:59'];
        $base = fn () => AttendanceRecord::whereBetween('date', $range)->where('overtime_minutes', '>', 0);

        return Inertia::render('HR/Overtime', [
            'month' => $month->format('Y-m'),
            'status' => $status,
            'requiresApproval' => (bool) CompanyPolicy::get('hr.overtime.requires_approval', false),
            'records' => $base()->with('employee:id,name,employee_number')
                ->when($status === 'waiting', fn ($q) => $q->whereNull('overtime_approved_minutes'))
                ->when($status === 'decided', fn ($q) => $q->whereNotNull('overtime_approved_minutes'))
                ->orderBy('date')->orderBy('employee_id')->paginate($this->perPage($request))->withQueryString(),
            'totals' => [
                'waiting' => (int) $base()->whereNull('overtime_approved_minutes')->sum('overtime_minutes'),
                'approved' => (int) $base()->sum('overtime_approved_minutes'),
                'worked' => (int) $base()->sum('overtime_minutes'),
            ],
        ]);
    }

    public function decideOvertime(Request $request, AttendanceService $service)
    {
        $validated = $request->validate([
            'month' => 'nullable|date_format:Y-m',
            'all' => 'nullable|boolean',
            'rows' => 'nullable|array|max:500',
            'rows.*.id' => 'required|integer',
            'rows.*.minutes' => 'required|integer|min:0|max:1440',
        ]);
        $count = ! empty($validated['all']) && ! empty($validated['month'])
            ? $service->approveMonthOvertime(Carbon::parse($validated['month'].'-01'))
            : $service->decideOvertime(collect($validated['rows'] ?? [])->mapWithKeys(fn ($r) => [(int) $r['id'] => (int) $r['minutes']])->all());

        return back()->with('success', "تم البت في الوقت الإضافي لـ {$count} يوم");
    }

    public function storeAttendance(Request $request, AttendanceService $service)
    {
        $validated = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'rows' => 'required|array|max:2000',
            'rows.*.employee_id' => 'required|tenant_exists:employees,id',
            'rows.*.check_in' => 'nullable|date_format:H:i',
            'rows.*.check_out' => 'nullable|date_format:H:i',
            'rows.*.status' => 'nullable|in:present,absent,leave,holiday,weekend',
        ]);

        // One refused row (a closed month, say) does not stop the rest: the saved ones stay and the refusals are reported once.
        $saved = 0;
        $refused = [];
        foreach ($validated['rows'] as $row) {
            try {
                $service->record(Employee::find($row['employee_id']), $validated['date'], $row['check_in'] ?? null, $row['check_out'] ?? null, 'manual', $row['status'] ?? null);
                $saved++;
            } catch (ValidationException $e) {
                $refused[] = collect($e->errors())->flatten()->first();
            }
        }

        if ($refused) {
            $count = count($refused);
            $reasons = implode('؛ ', array_values(array_unique($refused)));

            return back()->with('success', $saved ? "تم حفظ {$saved} من سجلات الحضور" : null)
                ->withErrors(['rows' => "تعذّر حفظ {$count} من السجلات: {$reasons}"]);
        }

        return back()->with('success', 'تم حفظ الحضور');
    }

    public function importAttendance(Request $request, AttendanceService $service)
    {
        $request->validate(['file' => 'required|file|max:5120|mimes:csv,txt']);
        $result = $service->import(file_get_contents($request->file('file')->getRealPath()));

        return back()->with('success', "تم استيراد {$result['imported']} سجل".($result['errors'] ? ' مع '.count($result['errors']).' أخطاء' : ''));
    }

    // ----- Leave -----

    public function leaves(Request $request, LeaveService $leaves)
    {
        $this->ensureLeaveTypes();
        $managerFirst = (bool) CompanyPolicy::get('hr.leave_approval.manager_first', false);
        $status = $request->input('status', 'pending');

        return Inertia::render('HR/Leaves', [
            'requests' => LeaveRequest::with(['employee:id,name,employee_number,manager_id,department_id', 'employee.departmentRef:id,manager_employee_id', 'type:id,name'])
                ->when($status !== 'all', fn ($q) => $q->where('status', $status))
                ->latest('start_date')->paginate($this->perPage($request))->withQueryString()
                ->through(fn ($r) => $r->setAttribute('awaiting_manager', $managerFirst && $r->status === 'pending' && ! $r->manager_approved_at && $leaves->managerUserId($r->employee) !== null)),
            'types' => LeaveType::orderBy('id')->get(),
            'employees' => Employee::where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'status' => $status,
        ]);
    }

    public function storeLeave(Request $request, LeaveService $leaves)
    {
        $validated = $request->validate([
            'employee_id' => 'required|tenant_exists:employees,id',
            'leave_type_id' => 'required|tenant_exists:leave_types,id',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'half_day' => 'nullable|boolean',
            'reason' => 'nullable|string|max:1000',
        ]);
        $leaves->request(Employee::findOrFail($validated['employee_id']), $validated);

        return back()->with('success', 'تم تسجيل طلب الإجازة');
    }

    public function decideLeave(Request $request, LeaveRequest $leave, LeaveService $leaves)
    {
        $note = $request->validate(['note' => 'nullable|string|max:500'])['note'] ?? null;
        $leaves->decide($leave, $request->boolean('approve'), $note);

        return back()->with('success', $request->boolean('approve') ? 'تم اعتماد الإجازة' : 'تم رفض الإجازة');
    }

    /** Cancel an approved leave, or cut it short on the day the employee came back. */
    public function endLeave(Request $request, LeaveRequest $leave, LeaveService $leaves)
    {
        $data = $request->validate(['return_date' => 'nullable|date', 'note' => 'nullable|string|max:300']);
        $ended = $leaves->endEarly($leave, $data['return_date'] ?? null, $data['note'] ?? null);

        return back()->with('success', $ended->status === 'cancelled' ? 'أُلغيت الإجازة وأُعيدت أيامها' : 'قُصِّرت الإجازة حتى يوم العودة');
    }

    // ----- Loans -----

    public function loans(Request $request)
    {
        return Inertia::render('HR/Loans', [
            'loans' => EmployeeLoan::with('employee:id,name,employee_number')->latest('id')->paginate($this->perPage($request)),
            'employees' => Employee::where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'bankAccounts' => BankAccount::where('is_active', true)->get(['id', 'name', 'type']),
        ]);
    }

    public function storeLoan(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|tenant_exists:employees,id',
            'date' => 'required|date',
            'amount' => 'required|numeric|gt:0',
            'kind' => 'nullable|in:loan,salary_advance',
            'monthly_installment' => 'required_unless:kind,salary_advance|nullable|numeric|gt:0|lte:amount',
            'first_deduction_month' => 'required|date',
            'reason' => 'nullable|string|max:500',
        ]);
        $validated['kind'] = $validated['kind'] ?? 'loan';
        // Salary paid early (before a leave) comes back whole from the pay of its month.
        if ($validated['kind'] === 'salary_advance') {
            $validated['monthly_installment'] = $validated['amount'];
        }
        EmployeeLoan::create($validated + ['status' => 'pending']);

        return back()->with('success', 'تم تسجيل طلب السلفة');
    }

    public function decideLoan(Request $request, EmployeeLoan $loan, EmployeeFinanceService $finance)
    {
        if ($request->boolean('approve')) {
            // The loan's entry is filed in the top bar's branch: a box of that one.
            $validated = $request->validate(['bank_account_id' => ['nullable', BranchBox::of()]]);
            $finance->approveLoan($loan, isset($validated['bank_account_id']) ? (int) $validated['bank_account_id'] : null);

            return back()->with('success', 'تم اعتماد وصرف السلفة');
        }
        abort_unless($loan->status === 'pending', 422);
        EmployeeFinanceService::assertNotOwnRequest($loan->employee);
        $loan->update(['status' => 'rejected', 'decision_note' => $request->validate(['note' => 'nullable|string|max:500'])['note'] ?? null, 'approved_by' => auth()->id()]);

        return back()->with('success', 'تم رفض السلفة');
    }

    /** Cash handed back by the employee before the instalments run out. */
    public function repayLoan(Request $request, EmployeeLoan $loan, EmployeeFinanceService $finance)
    {
        $validated = $request->validate(['amount' => 'required|numeric|gt:0', 'date' => 'required|date', 'bank_account_id' => ['nullable', BranchBox::of()]]);
        $finance->repayLoan($loan, (float) $validated['amount'], $validated['bank_account_id'] ?? null, $validated['date']);

        return back()->with('success', 'تم تسجيل السداد على السلفة');
    }

    public function rescheduleLoan(Request $request, EmployeeLoan $loan, EmployeeFinanceService $finance)
    {
        $validated = $request->validate(['monthly_installment' => 'required|numeric|gt:0', 'first_deduction_month' => 'nullable|date']);
        $finance->rescheduleLoan($loan, (float) $validated['monthly_installment'], $validated['first_deduction_month'] ?? null);

        return back()->with('success', 'تمت إعادة جدولة السلفة');
    }

    public function cancelLoan(EmployeeLoan $loan, EmployeeFinanceService $finance)
    {
        $finance->cancelLoan($loan);

        return back()->with('success', 'أُلغيت السلفة وعُكس قيد صرفها');
    }

    // ----- End of service -----

    public function settlements(Request $request, EmployeeFinanceService $finance)
    {
        return Inertia::render('HR/Settlements', [
            'settlements' => EndOfServiceSettlement::with('employee:id,name,employee_number')->latest('id')->paginate($this->perPage($request)),
            'employees' => Employee::where('status', '!=', 'terminated')->orderBy('name')->get(['id', 'name', 'hire_date']),
            'reasons' => EmployeeFinanceService::REASONS,
            'bankAccounts' => BankAccount::where('is_active', true)->get(['id', 'name', 'type']),
        ]);
    }

    public function storeSettlement(Request $request, EmployeeFinanceService $finance)
    {
        $validated = $request->validate([
            'employee_id' => 'required|tenant_exists:employees,id',
            'termination_date' => 'required|date',
            'reason' => 'required|in:'.implode(',', array_keys(EmployeeFinanceService::REASONS)),
            'salary_days' => 'nullable|numeric|min:0|max:31',
            'other_dues' => 'nullable|numeric|min:0',
            'other_deductions' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',
        ]);
        $finance->draftSettlement(Employee::findOrFail($validated['employee_id']), $validated);

        return back()->with('success', 'تم احتساب المخالصة كمسودة');
    }

    public function cancelSettlement(EndOfServiceSettlement $settlement, EmployeeFinanceService $finance)
    {
        $finance->cancelSettlement($settlement);

        return back()->with('success', 'حُذفت مسودة المخالصة؛ يمكنك إعدادها من جديد.');
    }

    public function approveSettlement(EndOfServiceSettlement $settlement, EmployeeFinanceService $finance)
    {
        $finance->approveSettlement($settlement);

        return back()->with('success', 'تم اعتماد المخالصة وإنهاء خدمة الموظف');
    }

    public function unapproveSettlement(EndOfServiceSettlement $settlement, EmployeeFinanceService $finance)
    {
        $finance->unapproveSettlement($settlement);

        return back()->with('success', 'أُلغي اعتماد المخالصة وعاد الموظف إلى رأس العمل');
    }

    public function paySettlement(Request $request, EndOfServiceSettlement $settlement, EmployeeFinanceService $finance)
    {
        // The settlement has no branch: its payment is filed in the top bar's.
        $validated = $request->validate(['date' => 'required|date', 'bank_account_id' => ['nullable', BranchBox::of()]]);
        $finance->paySettlement($settlement, $validated['bank_account_id'] ?? null, $validated['date']);

        return back()->with('success', 'تم صرف المخالصة');
    }

    public function unpaySettlement(EndOfServiceSettlement $settlement, EmployeeFinanceService $finance)
    {
        $finance->unpaySettlement($settlement);

        return back()->with('success', 'أُلغي صرف المخالصة وعُكس قيد الصرف');
    }

    public function accrueProvision(Request $request, EmployeeFinanceService $finance)
    {
        $validated = $request->validate(['date' => 'required|date']);
        $difference = $finance->accrueProvision(Carbon::parse($validated['date']));
        $leave = $finance->accrueLeaveProvision(Carbon::parse($validated['date']));

        return back()->with('success', 'تم تحديث مخصص نهاية الخدمة بفرق '.number_format($difference, 2).' ومخصص الإجازات بفرق '.number_format($leave, 2));
    }

    public function ensureLeaveTypes(): void
    {
        app(LeaveService::class)->ensureTypes(app(TenantManager::class)->getCompany());
    }
}
