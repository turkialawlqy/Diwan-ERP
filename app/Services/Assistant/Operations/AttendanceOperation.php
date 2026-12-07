<?php

namespace App\Services\Assistant\Operations;

use App\Models\AssistantMessage;
use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\HR\AttendanceService;
use App\Services\Saas\PlanGuard;
use App\Services\Settings\CompanyPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Attendance: the sender punches in or out for themself (when self-punch is on for the company), or a user with the
 * attendance permission records an employee's day.
 */
class AttendanceOperation extends Operation
{
    public function key(): string
    {
        return 'attendance';
    }

    public function label(): string
    {
        return 'حضور وانصراف الموظفين';
    }

    public function permission(): string
    {
        return 'hr.attendance.create';
    }

    public function lookups(): array
    {
        return ['employee'];
    }

    /** Offered to a sender who may record others, or who may punch for themself. */
    public function available(User $user, Company $company): bool
    {
        if (parent::available($user, $company)) {
            return true;
        }

        return ! app(PlanGuard::class)->permissionUnavailable($company, $this->permission())
            && CompanyPolicy::get('hr.attendance.self_punch', false) && Employee::where('user_id', $user->id)->exists();
    }

    public function description(): string
    {
        return 'Record employee attendance. For the sender themself ("حضرت", "انصرفت", "check in") leave employee_id null: with no times given, the current time is punched '
            .'(in if not yet in today, otherwise out). For another employee pass employee_id from the lookup tool with check_in / check_out times or a status.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'properties' => [
            'employee_id' => ['type' => ['integer', 'null'], 'description' => 'null = the sender'],
            'date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD, today when not said; never in the future'],
            'check_in' => ['type' => ['string', 'null'], 'description' => 'HH:MM 24h'],
            'check_out' => ['type' => ['string', 'null'], 'description' => 'HH:MM 24h'],
            'status' => ['type' => ['string', 'null'], 'enum' => ['present', 'absent', 'leave', null]],
        ]];
    }

    protected function rules(): array
    {
        return [
            'employee_id' => 'nullable|integer|tenant_exists:employees,id',
            'date' => 'nullable|date|before_or_equal:today',
            'check_in' => 'nullable|date_format:H:i',
            'check_out' => 'nullable|date_format:H:i',
            'status' => 'nullable|in:present,absent,leave',
        ];
    }

    protected function record(array $input, AssistantMessage $message, User $user): array
    {
        $own = Employee::where('user_id', $user->id)->first();
        $employee = empty($input['employee_id']) ? $own : Employee::findOrFail($input['employee_id']);
        if (! $employee) {
            throw ValidationException::withMessages(['employee_id' => __('حسابك غير مرتبط بملف موظف؛ حدّد الموظف المقصود.')]);
        }
        $manages = $user->isCompanyOwner() || $user->can($this->permission());
        if (! $manages && (! $own || $employee->id !== $own->id)) {
            throw ValidationException::withMessages(['employee_id' => __('لا تملك صلاحية تسجيل حضور موظف آخر.')]);
        }

        $date = Carbon::parse($input['date'] ?? $this->today())->toDateString();
        $in = $input['check_in'] ?? null;
        $out = $input['check_out'] ?? null;
        $status = $input['status'] ?? null;
        if (! $in && ! $out && ! $status) {
            // A bare "I'm here": punch now — in if the day has no check-in yet, otherwise out.
            $existing = AttendanceRecord::where('employee_id', $employee->id)->whereDate('date', $date)->first();
            $existing?->check_in ? $out = now()->format('H:i') : $in = now()->format('H:i');
        }
        $record = app(AttendanceService::class)->record($employee, $date, $in, $out, $message->channel, $status);
        $times = trim(substr((string) $record->check_in, 0, 5).($record->check_out ? ' - '.substr((string) $record->check_out, 0, 5) : ''));

        return ['label' => $this->label(), 'number' => trim($employee->name.' '.$date.' '.$times), 'url' => route('hr.attendance.index', ['date' => $date], false)];
    }
}
