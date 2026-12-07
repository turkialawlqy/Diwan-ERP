<?php

namespace App\Services\HR;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Payroll;
use App\Models\PublicHoliday;
use App\Services\Settings\CompanyPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaveService
{
    public function ensureTypes(Company $company): void
    {
        if (LeaveType::where('company_id', $company->id)->exists()) {
            return;
        }
        foreach (config('hr.default_leave_types') as $type) {
            LeaveType::create($type + ['company_id' => $company->id]);
        }
    }

    /**
     * Annual leave accrued since hire (21 days/year, 30 after five years),
     * plus the opening balance, less approved annual leave taken.
     */
    public function balance(Employee $employee, ?Carbon $asOf = null): array
    {
        $asOf ??= now();
        $accrued = $this->accrued($employee, $asOf);
        $taken = LeaveRequest::where('employee_id', $employee->id)->where('status', 'approved')
            ->whereHas('type', fn ($q) => $q->where('deducts_balance', true))
            ->whereDate('start_date', '<=', $asOf)->get(['start_date', 'days']);
        $used = (float) $taken->sum('days');
        $opening = (float) $employee->leave_opening_balance;

        // Days above the carry-over limit are dropped at the end of each year (0 = everything carries over).
        $forfeited = 0.0;
        $limit = (int) CompanyPolicy::get('hr.annual_leave.carry_over_max', 0);
        if ($limit > 0 && $employee->hire_date) {
            for ($year = $employee->hire_date->year; $year < $asOf->year; $year++) {
                $yearEnd = Carbon::create($year, 12, 31)->endOfDay();
                $carried = $opening + $this->accrued($employee, $yearEnd) - (float) $taken->filter(fn ($l) => $l->start_date->lte($yearEnd))->sum('days') - $forfeited;
                $forfeited += max(0, $carried - $limit);
            }
        }

        return [
            'accrued' => round($accrued, 2),
            'opening' => $opening,
            'used' => round($used, 2),
            'forfeited' => round($forfeited, 2),
            'balance' => round($accrued + $opening - $used - $forfeited, 2),
        ];
    }

    public function accrued(Employee $employee, Carbon $asOf): float
    {
        if (! $employee->hire_date || $employee->hire_date->gt($asOf)) {
            return 0.0;
        }

        $rules = CompanyPolicy::get('hr.annual_leave');
        $base = max((int) $employee->annual_leave_days, $rules['days']);
        $seniorFrom = $employee->hire_date->copy()->addYears($rules['senior_after_years']);
        $end = $employee->termination_date && $employee->termination_date->lt($asOf) ? $employee->termination_date : $asOf;

        $juniorDays = $employee->hire_date->diffInDays($end->lt($seniorFrom) ? $end : $seniorFrom);
        $seniorDays = $end->gt($seniorFrom) ? $seniorFrom->diffInDays($end) : 0;

        return $juniorDays * $base / 365 + $seniorDays * max($base, $rules['senior_days']) / 365;
    }

    public function request(Employee $employee, array $data): LeaveRequest
    {
        $type = LeaveType::findOrFail($data['leave_type_id']);
        $start = Carbon::parse($data['start_date']);
        $end = Carbon::parse($data['end_date']);
        $days = (int) round($start->diffInDays($end)) + 1;
        // Half a day: one day only, counted as 0.5.
        $half = ! empty($data['half_day']);
        if ($half && ! $start->isSameDay($end)) {
            throw ValidationException::withMessages(['half_day' => 'نصف اليوم لا يكون إلا ليوم واحد.']);
        }
        // Official holidays inside annual leave are not taken from the balance (Art. 112).
        if ($type->deducts_balance) {
            $days -= PublicHoliday::daysBetween($start, $end);
            if ($days <= 0) {
                throw ValidationException::withMessages(['start_date' => 'الفترة كلها عطلة رسمية؛ لا حاجة لطلب إجازة.']);
            }
        }

        if ($half) {
            $days = 0.5;
        }

        // Hajj leave is granted once in the whole service, after two years with the employer (Labor Law Art. 114).
        if ($type->code === 'hajj') {
            if (! $employee->hire_date || $employee->hire_date->copy()->addYears(2)->gt($start)) {
                throw ValidationException::withMessages(['leave_type_id' => 'إجازة الحج تُمنح بعد سنتين من الخدمة.']);
            }
            if (LeaveRequest::where('employee_id', $employee->id)->where('leave_type_id', $type->id)->whereIn('status', ['pending', 'approved'])->exists()) {
                throw ValidationException::withMessages(['leave_type_id' => 'إجازة الحج تُمنح مرة واحدة طوال الخدمة.']);
            }
        }

        $overlap = LeaveRequest::where('employee_id', $employee->id)->whereIn('status', ['pending', 'approved'])
            ->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start)->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['start_date' => 'توجد إجازة أخرى في نفس الفترة.']);
        }

        if ($type->deducts_balance && $days > $this->balance($employee, $start)['balance'] + 0.001 && ! ($data['allow_negative'] ?? false)) {
            throw ValidationException::withMessages(['end_date' => 'رصيد الإجازات السنوية غير كافٍ ('.$this->balance($employee, $start)['balance'].' يوم).']);
        }

        if ($type->days_per_year > 0 && ! $type->deducts_balance) {
            // Requests still waiting count too: several of them must not each fit the allowance on their own.
            $taken = $this->takenInYear($employee->id, $type->id, $start->year, ['pending', 'approved']);
            if ($taken + $days > $type->days_per_year) {
                throw ValidationException::withMessages(['end_date' => "تتجاوز المدة المسموحة لهذا النوع ({$type->days_per_year} يوم سنوياً)."]);
            }
        }

        return LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'days' => $days,
            'status' => 'pending',
            'reason' => $data['reason'] ?? null,
        ]);
    }

    public function decide(LeaveRequest $request, bool $approve, ?string $note = null): void
    {
        DB::transaction(function () use ($request, $approve, $note) {
            $request = LeaveRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== 'pending') {
                throw ValidationException::withMessages(['leave' => 'الطلب ليس قيد الانتظار.']);
            }
            // The balance is the employee's: two approvals for one employee go one after the other. Locked before
            // any plain read, so that the balance below is read after the other approval has been committed.
            Employee::whereKey($request->employee_id)->lockForUpdate()->first();
            EmployeeFinanceService::assertNotOwnRequest($request->employee);
            // The manager's word comes first where the company asks for it (an approver who is that manager gives both).
            if ($approve && CompanyPolicy::get('hr.leave_approval.manager_first', false) && ! $request->manager_approved_at
                && ($manager = $this->managerUserId($request->employee)) && $manager !== (int) auth()->id()) {
                throw ValidationException::withMessages(['leave' => 'الطلب بانتظار موافقة المدير المباشر أولاً.']);
            }
            // Leave inside a month whose payroll is already approved would change pay that was settled.
            if ($approve) {
                for ($m = Carbon::parse($request->start_date)->startOfMonth(); $m->lte(Carbon::parse($request->end_date)); $m->addMonth()) {
                    if (Payroll::closedFor($m->year, $m->month, (int) $request->employee_id)) {
                        throw ValidationException::withMessages(['leave' => 'مسير شهر '.$m->format('m/Y').' معتمد؛ لا تُعتمد إجازة داخله قبل إعادته إلى مسودة.']);
                    }
                }
            }
            // The yearly allowance of the type is checked again against what was approved since the request was filed.
            if ($approve && $request->type && $request->type->days_per_year > 0 && ! $request->type->deducts_balance) {
                $taken = $this->takenInYear($request->employee_id, $request->leave_type_id, Carbon::parse($request->start_date)->year, ['approved'], $request->id);
                if ($taken + (float) $request->days > $request->type->days_per_year) {
                    throw ValidationException::withMessages(['leave' => 'اعتماد الطلب يتجاوز المدة السنوية المسموحة لهذا النوع من الإجازات.']);
                }
            }
            // Another request may have used the balance since this one was filed.
            if ($approve && $request->type?->deducts_balance) {
                $available = $this->availableFor($request);
                if ((float) $request->days > $available + 0.001) {
                    throw ValidationException::withMessages(['leave' => "رصيد الإجازات السنوية لا يكفي لهذا الطلب (المتاح {$available} يوم)."]);
                }
            }
            $request->update(['status' => $approve ? 'approved' : 'rejected', 'decision_note' => $note, 'approved_by' => auth()->id(), 'approved_at' => now()]);
        });
    }

    /** The user who approves an employee's leave first: his direct manager, else the head of his department. */
    public function managerUserId(?Employee $employee): ?int
    {
        if (! $employee) {
            return null;
        }
        $manager = $employee->manager_id ? Employee::find($employee->manager_id) : null;
        if (! $manager?->user_id) {
            $head = $employee->departmentRef?->manager_employee_id;
            $manager = $head && (int) $head !== (int) $employee->id ? Employee::find($head) : null;
        }

        return $manager?->user_id && (int) $manager->id !== (int) $employee->id ? (int) $manager->user_id : null;
    }

    /** Pending requests of the people this user manages, still waiting for his word. */
    public function teamRequests(int $userId)
    {
        $me = Employee::where('user_id', $userId)->first();
        if (! $me) {
            return collect();
        }
        $departments = Department::where('manager_employee_id', $me->id)->pluck('id');

        return LeaveRequest::with(['employee:id,name,employee_number,manager_id,department_id', 'employee.departmentRef:id,manager_employee_id', 'type:id,name'])
            ->where('status', 'pending')->whereNull('manager_approved_at')
            ->whereHas('employee', fn ($q) => $q->where('id', '!=', $me->id)->where(fn ($q) => $q->where('manager_id', $me->id)->orWhereIn('department_id', $departments)))
            ->orderBy('start_date')->limit(100)->get()
            ->filter(fn ($r) => $this->managerUserId($r->employee) === $userId)->values();
    }

    /** The manager's decision: his approval passes the request on to HR, his refusal ends it. */
    public function managerDecide(LeaveRequest $request, int $userId, bool $approve, ?string $note = null): void
    {
        DB::transaction(function () use ($request, $userId, $approve, $note) {
            $request = LeaveRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== 'pending' || $request->manager_approved_at) {
                throw ValidationException::withMessages(['leave' => 'الطلب ليس بانتظار قرارك.']);
            }
            if ($this->managerUserId($request->employee) !== $userId) {
                abort(403, 'لست المدير المباشر لصاحب الطلب.');
            }
            $request->update($approve
                ? ['manager_approved_at' => now(), 'manager_approved_by' => $userId]
                : ['status' => 'rejected', 'decision_note' => $note, 'approved_by' => $userId, 'approved_at' => now()]);
        });
    }

    /** Days of a leave type an employee has in a year, in the given states. */
    protected function takenInYear(int $employeeId, int $typeId, int $year, array $statuses, ?int $exceptId = null): float
    {
        return (float) LeaveRequest::where('employee_id', $employeeId)->where('leave_type_id', $typeId)->whereIn('status', $statuses)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->whereYear('start_date', $year)->sum('days');
    }

    /**
     * An approved leave is cancelled, or cut short when the employee came back early: $returnDate is the first day
     * back at work (none, or the first day of the leave: the whole leave is cancelled). The days given back return
     * to the balance, and unpaid days are no longer deducted. Refused inside a month whose payroll is approved.
     */
    public function endEarly(LeaveRequest $request, ?string $returnDate, ?string $note = null): LeaveRequest
    {
        return DB::transaction(function () use ($request, $returnDate, $note) {
            $request = LeaveRequest::with('type')->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== 'approved') {
                throw ValidationException::withMessages(['leave' => 'تُلغى أو تُقصَّر الإجازة المعتمدة فقط.']);
            }
            Employee::whereKey($request->employee_id)->lockForUpdate()->first();
            EmployeeFinanceService::assertNotOwnRequest($request->employee);
            $start = Carbon::parse($request->start_date)->startOfDay();
            $end = Carbon::parse($request->end_date)->startOfDay();
            $back = $returnDate ? Carbon::parse($returnDate)->startOfDay() : null;
            if ($back && $back->gt($end)) {
                throw ValidationException::withMessages(['return_date' => 'تاريخ العودة بعد نهاية الإجازة: لا شيء يُقصَّر.']);
            }
            $whole = ! $back || $back->lte($start);
            // The days given back change the pay of their months.
            for ($m = ($whole ? $start : $back)->copy()->startOfMonth(); $m->lte($end); $m->addMonth()) {
                if (Payroll::closedFor($m->year, $m->month, (int) $request->employee_id)) {
                    throw ValidationException::withMessages(['leave' => 'مسير أحد أشهر هذه الإجازة معتمد؛ أعده إلى مسودة أولاً لتعديلها.']);
                }
            }
            $note = trim(($request->decision_note ? $request->decision_note.' | ' : '').($whole ? 'أُلغيت بعد الاعتماد' : 'عودة مبكرة في '.$back->toDateString()).($note ? ': '.$note : ''));
            if ($whole) {
                $request->update(['status' => 'cancelled', 'decision_note' => mb_substr($note, 0, 500)]);
            } else {
                $newEnd = $back->copy()->subDay();
                $days = (int) round($start->diffInDays($newEnd)) + 1;
                if ($request->type?->deducts_balance) {
                    $days = max(0, $days - PublicHoliday::daysBetween($start, $newEnd));
                }
                $request->update(['end_date' => $newEnd->toDateString(), 'days' => $days, 'decision_note' => mb_substr($note, 0, 500)]);
            }

            return $request->refresh();
        });
    }

    /**
     * Days this request can take: the balance on its first day, or on the first day of a leave already approved
     * after it, whichever is lower. That later leave was approved counting on days this one would now use.
     */
    protected function availableFor(LeaveRequest $request): float
    {
        $start = Carbon::parse($request->start_date);
        $later = LeaveRequest::where('employee_id', $request->employee_id)->where('status', 'approved')
            ->whereHas('type', fn ($q) => $q->where('deducts_balance', true))
            ->whereDate('start_date', '>', $start)->pluck('start_date');

        return collect([$start, ...$later])->map(fn ($day) => $this->balance($request->employee, Carbon::parse($day))['balance'])->min();
    }

    /**
     * Days of approved leave of a pay rule falling in [from, to].
     */
    public function daysInPeriod(Employee $employee, string $payRule, Carbon $from, Carbon $to): float
    {
        return $this->daysOf(LeaveRequest::with('type:id,pay_rule')->where('employee_id', $employee->id)->where('status', 'approved')
            ->whereHas('type', fn ($q) => $q->where('pay_rule', $payRule))
            ->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->get(), $payRule, $from, $to);
    }

    /**
     * The same count over leave already read (approved requests with their type): payroll loads the leave of
     * all employees once and counts from it.
     *
     * @param  iterable<LeaveRequest>  $leaves
     */
    public function daysOf(iterable $leaves, string $payRule, Carbon $from, Carbon $to): float
    {
        $from = $from->toDateString();
        $to = $to->toDateString();

        return (float) collect($leaves)
            ->filter(fn ($l) => $l->type?->pay_rule === $payRule && $l->start_date->toDateString() <= $to && $l->end_date->toDateString() >= $from)
            // A leave of less than a day (half a day) counts what it was granted for, not a whole day.
            ->sum(fn ($l) => (float) $l->days > 0 && (float) $l->days < 1 ? (float) $l->days
                : Carbon::parse(max($l->start_date->toDateString(), $from))->diffInDays(Carbon::parse(min($l->end_date->toDateString(), $to))) + 1);
    }
}
