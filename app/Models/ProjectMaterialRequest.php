<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use App\Traits\InProjectBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Materials the site asks for: approved, then issued from the warehouse or sent to purchasing. */
class ProjectMaterialRequest extends Model
{
    use Auditable, BelongsToCompany, InProjectBranch;

    protected $fillable = ['company_id', 'project_id', 'number', 'date', 'required_date', 'status', 'notes', 'decision_notes', 'requested_by', 'approved_by', 'approved_at', 'purchase_request_id'];

    protected $casts = ['date' => 'date', 'required_date' => 'date', 'approved_at' => 'datetime'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProjectMaterialRequestItem::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class);
    }
}
