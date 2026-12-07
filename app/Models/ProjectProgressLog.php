<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The executed quantity of a BOQ line as entered on a date (the history behind revenue by progress). */
class ProjectProgressLog extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'project_id', 'boq_item_id', 'date', 'executed_quantity', 'created_by'];

    protected $casts = ['date' => 'date', 'executed_quantity' => 'decimal:4'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function tenantParent(): ?Model
    {
        return $this->project;
    }
}
