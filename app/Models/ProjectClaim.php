<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A claim raised to the client: extra cost and / or an extension of time. */
class ProjectClaim extends Model
{
    use Auditable, BelongsToCompany;

    protected $fillable = ['company_id', 'project_id', 'number', 'date', 'title', 'details', 'amount', 'time_days', 'status', 'decided_on', 'approved_amount', 'approved_days', 'decision_notes', 'variation_id', 'created_by', 'decided_by'];

    protected $casts = ['date' => 'date', 'decided_on' => 'date', 'amount' => 'decimal:2', 'approved_amount' => 'decimal:2'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function variation(): BelongsTo
    {
        return $this->belongsTo(ProjectVariation::class, 'variation_id');
    }

    public function tenantParent(): ?Model
    {
        return $this->project;
    }
}
