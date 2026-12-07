<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The shift an employee works between two dates (a rotation, a temporary change): it takes the place of the shift
 * on his file for attendance recorded on those days.
 */
class EmployeeShiftAssignment extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'employee_id', 'shift_id', 'start_date', 'end_date'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class, 'shift_id');
    }

    public function tenantParent(): ?Model
    {
        return $this->employee;
    }
}
