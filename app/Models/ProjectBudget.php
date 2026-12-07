<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One revision of a project's cost budget. */
class ProjectBudget extends Model
{
    use Auditable, BelongsToCompany;

    public const CATEGORIES = ['material', 'labour', 'equipment', 'subcontract', 'overhead', 'other'];

    protected $fillable = ['company_id', 'project_id', 'revision', 'date', 'status', 'total', 'notes', 'created_by', 'approved_by', 'approved_at'];

    protected $casts = ['date' => 'date', 'approved_at' => 'datetime', 'total' => 'decimal:2'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ProjectBudgetLine::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function tenantParent(): ?Model
    {
        return $this->project;
    }
}
