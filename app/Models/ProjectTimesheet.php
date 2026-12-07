<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hours an employee worked on a project on one day. */
class ProjectTimesheet extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'project_id', 'employee_id', 'boq_item_id', 'date', 'hours', 'notes', 'created_by'];

    protected $casts = ['date' => 'date', 'hours' => 'decimal:2'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function boqItem(): BelongsTo
    {
        return $this->belongsTo(ProjectBoqItem::class, 'boq_item_id');
    }

    public function tenantParent(): ?Model
    {
        return $this->project;
    }
}
