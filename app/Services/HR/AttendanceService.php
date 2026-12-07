<?php

namespace App\Services\HR;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\PublicHoliday;
use App\Models\WorkShift;
use App\Services\Settings\CompanyPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Daily attendance against the employee's shift: worked, late and overtime
 * minutes. Manual entry or CSV import (employee number, date, in, out) from
 * fingerprint devices.
 */
class AttendanceService
{
    public function record(Employee $employee, string $date, ?string $in, ?string $out, string $source = 'manual', ?string $status = null, ?string $notes = null): AttendanceRecord
    {
        $day = Carbon::parse($date);
        $shift = $this->shiftFor($employee, $day);
        $this->assertMonthOpen($day, $employee->id);

        // Several punches in one day (device exports): the first in and the last out make the day.
        if ($source === 'import' && ($existing = AttendanceRecord::where('employee_id', $employee->id)->whereDate('date', $day->toDateString())->first()) && $existing->source === 'import') {
            $times = array_values(array_unique(array_map(fn ($t) => substr((string) $t, 0, 5), array_filter([$existing->check_in, $existing->check_out, $in, $out]))));
            // In the order they happen in the working day: a night shift's day starts in the evening, so its
            // 22:00 comes before its 06:00 (sorted as clock times the two would swap into sixteen hours of work).
            $dayStart = $this->dayStartMinutes($shift);
            usort($times, fn ($a, $b) => $this->minutesFrom($a, $dayStart) <=> $this->minutesFrom($b, $dayStart));
            if (count($times) >= 2) {
                $in = reset($times);
                $out = end($times);
            }
        }

        $metrics = ['worked_minutes' => 0, 'late_minutes' => 0, 'overtime_minutes' => 0];

        if (! $status) {
            $status = $in ? 'present' : ($shift && ! in_array($day->isoWeekday(), $shift->work_days ?? [], true) ? 'weekend' : (PublicHoliday::covers($day) ? 'holiday' : 'absent'));
        }

        if ($in && $out) {
            $start = Carbon::parse($date.' '.$in);
            $end = Carbon::parse($date.' '.$out);
            // A night worker who comes in after midnight came in late on the shift's day, not early.
            if ($this->dayStartMinutes($shift) > 0 && $this->minutesOf($in) < $this->dayStartMinutes($shift)) {
                $start->addDay();
                $end->addDay();
            }
            if ($end->lt($start)) {
                $end->addDay(); // night shift
            }
            $worked = (int) round($start->diffInMinutes($end)) - ($shift?->break_minutes ?? 0);
            $metrics['worked_minutes'] = max(0, $worked);

            if ($shift) {
                $shiftStart = Carbon::parse($date.' '.$shift->start_time);
                $shiftEnd = Carbon::parse($date.' '.$shift->end_time);
                if ($shiftEnd->lt($shiftStart)) {
                    $shiftEnd->addDay();
                }
                $scheduled = (int) round($shiftStart->diffInMinutes($shiftEnd)) - $shift->break_minutes;
                // Reduced hours (Ramadan): work beyond them is overtime, whatever the shift's own length.
                $scheduled = min($scheduled, $this->reducedMinutes($day) ?? $scheduled);
                $late = (int) round($shiftStart->diffInMinutes($start, false));
                $metrics['late_minutes'] = $late > $shift->grace_minutes ? $late : 0;
                $isWorkDay = in_array($day->isoWeekday(), $shift->work_days ?? [], true);
                $metrics['overtime_minutes'] = max(0, $isWorkDay ? $metrics['worked_minutes'] - $scheduled : $metrics['worked_minutes']);
            }
        }

        // One record a day, found by its day whatever way the database keeps the date.
        $record = AttendanceRecord::where('employee_id', $employee->id)->whereDate('date', $day->toDateString())->first()
            ?? new AttendanceRecord(['employee_id' => $employee->id, 'date' => $day->toDateString()]);
        $record->fill($metrics + ['check_in' => $in, 'check_out' => $out, 'status' => $status, 'source' => $source, 'notes' => $notes]);
        // Overtime that changed is no longer the overtime that was approved.
        if ($record->isDirty('overtime_minutes')) {
            $record->fill(['overtime_approved_minutes' => null, 'overtime_decided_by' => null]);
        }
        $record->save();

        return $record;
    }

    /** The shift of a day: the one assigned for that date (a rotation), else the employee's own, else the company's default. */
    public function shiftFor(Employee $employee, Carbon $day): ?WorkShift
    {
        $assigned = EmployeeShiftAssignment::with('shift')->where('employee_id', $employee->id)
            ->whereDate('start_date', '<=', $day->toDateString())->whereDate('end_date', '>=', $day->toDateString())->latest('id')->first();

        return $assigned?->shift ?? $employee->shift ?? WorkShift::where('is_default', true)->first();
    }

    /** Working minutes of a day inside the company's reduced-hours period (Ramadan), or null outside it. */
    protected function reducedMinutes(Carbon $day): ?int
    {
        $rule = (array) CompanyPolicy::get('hr.attendance', []);
        if (empty($rule['ramadan_start']) || empty($rule['ramadan_end']) || $day->toDateString() < $rule['ramadan_start'] || $day->toDateString() > $rule['ramadan_end']) {
            return null;
        }

        return (int) round((float) ($rule['ramadan_hours'] ?? 6) * 60);
    }

    /**
     * The employee clocks himself: the first punch of the working day is his arrival, any later one his departure
     * (the last one counts). A night worker leaving after midnight closes the day he started.
     */
    public function punch(Employee $employee): AttendanceRecord
    {
        if (! CompanyPolicy::get('hr.attendance.self_punch', false)) {
            throw ValidationException::withMessages(['punch' => 'تسجيل الحضور الذاتي غير مفعّل في هذه المنشأة.']);
        }
        $now = now();
        $day = $now->copy()->startOfDay();
        $shift = $this->shiftFor($employee, $day);
        if ($this->dayStartMinutes($shift) > 0 && $this->minutesOf($now->format('H:i')) < $this->dayStartMinutes($shift)) {
            $day->subDay();
        }
        $existing = AttendanceRecord::where('employee_id', $employee->id)->whereDate('date', $day->toDateString())->first();

        return $existing?->check_in
            ? $this->record($employee, $day->toDateString(), substr($existing->check_in, 0, 5), $now->format('H:i'), 'self')
            : $this->record($employee, $day->toDateString(), $now->format('H:i'), null, 'self');
    }

    /** Minutes after midnight at which the working day of a shift begins: 0 for a day shift, four hours before a night shift starts. */
    protected function dayStartMinutes(?WorkShift $shift): int
    {
        if (! $shift || ! $shift->start_time || ! $shift->end_time || $this->minutesOf($shift->end_time) >= $this->minutesOf($shift->start_time)) {
            return 0;
        }

        return max(0, $this->minutesOf($shift->start_time) - 240);
    }

    protected function minutesOf(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    /** Minutes from the start of the working day to a clock time. */
    protected function minutesFrom(string $time, int $dayStart): int
    {
        return ($this->minutesOf($time) - $dayStart + 1440) % 1440;
    }

    /** Attendance of a month whose payroll was approved is part of what was paid: it cannot change quietly. */
    public function assertMonthOpen(Carbon $day, ?int $employeeId = null): void
    {
        if (Payroll::closedFor($day->year, $day->month, $employeeId)) {
            throw ValidationException::withMessages(['date' => 'مسير شهر '.$day->format('m/Y').' معتمد؛ أعده إلى مسودة أولاً لتعديل الحضور.']);
        }
    }

    /**
     * Decide the overtime of attendance days: the minutes to pay for each (0 refuses it), never more than was worked.
     *
     * @param  array<int,int>  $minutesById  record id => approved minutes
     */
    public function decideOvertime(array $minutesById): int
    {
        $decided = 0;
        foreach (AttendanceRecord::whereIn('id', array_keys($minutesById))->where('overtime_minutes', '>', 0)->get() as $record) {
            $this->assertMonthOpen(Carbon::parse($record->date), (int) $record->employee_id);
            $record->update(['overtime_approved_minutes' => max(0, min((int) $minutesById[$record->id], (int) $record->overtime_minutes)), 'overtime_decided_by' => auth()->id()]);
            $decided++;
        }

        return $decided;
    }

    /** Approve in full every overtime day of a month still waiting. */
    public function approveMonthOvertime(Carbon $month): int
    {
        // Employees whose run of the month is approved keep what was paid; the others are approved.
        if (Payroll::where('year', $month->year)->where('month', $month->month)->where('status', '!=', 'draft')->where('scope_branch_id', 0)->exists()) {
            $this->assertMonthOpen($month);
        }
        $paid = PayrollItem::whereHas('payroll', fn ($q) => $q->where('year', $month->year)->where('month', $month->month)->where('status', '!=', 'draft'))->select('employee_id');

        return AttendanceRecord::where('overtime_minutes', '>', 0)->whereNull('overtime_approved_minutes')->whereNotIn('employee_id', $paid)
            ->whereBetween('date', [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString().' 23:59:59'])
            ->update(['overtime_approved_minutes' => DB::raw('overtime_minutes'), 'overtime_decided_by' => auth()->id()]);
    }

    /**
     * Import "employee_number,date,check_in,check_out" rows.
     *
     * @return array{imported: int, errors: array}
     */
    public function import(string $csv): array
    {
        $imported = 0;
        $errors = [];
        $employees = Employee::whereNotNull('employee_number')->pluck('id', 'employee_number');

        foreach (preg_split('/\r?\n/', trim($csv)) as $i => $line) {
            $cells = array_map('trim', str_getcsv($line));
            if ($i === 0 && ! preg_match('#^\d{1,4}[/-]\d{1,2}[/-]\d{2,4}$#', $cells[1] ?? '')) {
                continue; // header
            }
            [$number, $date, $in, $out] = array_pad($cells, 4, null);
            $employeeId = $employees[$number] ?? null;
            // 2026-06-05, or 05/06/2026 read day first as it is written here (never the American month first).
            $date = preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$#', (string) $date, $m) ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : (string) $date;
            $validDate = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
            if (! $employeeId || ! $validDate) {
                $errors[] = 'سطر '.($i + 1).': موظف أو تاريخ غير صحيح';

                continue;
            }
            if ($date > now()->toDateString()) {
                $errors[] = 'سطر '.($i + 1).': تاريخ في المستقبل';

                continue;
            }
            $time = fn ($v) => $v === null || $v === '' || preg_match('/^([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', (string) $v);
            if (! $time($in) || ! $time($out)) {
                $errors[] = 'سطر '.($i + 1).': وقت غير صحيح (الصيغة 08:30)';

                continue;
            }
            $clock = fn ($v) => $v ? sprintf('%02d:%s', (int) strtok((string) $v, ':'), substr((string) $v, strpos((string) $v, ':') + 1, 2)) : null;
            try {
                $this->record(Employee::find($employeeId), $date, $clock($in), $clock($out), 'import');
                $imported++;
            } catch (ValidationException $e) {
                $errors[] = 'سطر '.($i + 1).': '.collect($e->errors())->flatten()->first();
            }
        }

        if ($imported === 0 && $errors) {
            throw ValidationException::withMessages(['file' => implode(' | ', array_slice($errors, 0, 5))]);
        }

        return compact('imported', 'errors');
    }
}
