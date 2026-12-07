<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use App\Traits\InProjectBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subcontract extends Model
{
    use Auditable, BelongsToCompany, InProjectBranch;

    protected $fillable = ['company_id', 'project_id', 'supplier_id', 'number', 'scope', 'contract_value', 'retention_percent', 'advance_paid', 'advance_recovered', 'certified_to_date', 'retention_held', 'retention_released', 'status', 'start_date', 'end_date', 'original_value', 'terminated_on', 'termination_reason'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'terminated_on' => 'date'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(SubcontractCertificate::class);
    }

    public function addenda(): HasMany
    {
        return $this->hasMany(SubcontractAddendum::class)->orderBy('sequence');
    }

    public function tenantParent(): ?Model
    {
        return $this->project;
    }
}
