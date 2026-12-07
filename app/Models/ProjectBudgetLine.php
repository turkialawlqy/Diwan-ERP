<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectBudgetLine extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'project_budget_id', 'category', 'amount', 'notes'];

    protected $casts = ['amount' => 'decimal:2'];

    public function budget(): BelongsTo
    {
        return $this->belongsTo(ProjectBudget::class, 'project_budget_id');
    }

    public function tenantParent(): ?Model
    {
        return $this->budget;
    }
}
