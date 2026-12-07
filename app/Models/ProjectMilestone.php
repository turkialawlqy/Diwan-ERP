<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A stage of a project's programme. */
class ProjectMilestone extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'project_id', 'name', 'sort', 'planned_start', 'planned_end', 'weight', 'actual_start', 'actual_end', 'progress_percent', 'notes'];

    protected $casts = ['planned_start' => 'date', 'planned_end' => 'date', 'actual_start' => 'date', 'actual_end' => 'date', 'weight' => 'decimal:2', 'progress_percent' => 'decimal:2'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function tenantParent(): ?Model
    {
        return $this->project;
    }
}
