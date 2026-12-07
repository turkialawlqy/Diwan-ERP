<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A client advance on a project and the tax invoice issued for it. */
class ProjectAdvance extends Model
{
    use Auditable, BelongsToCompany;

    protected $fillable = ['company_id', 'project_id', 'invoice_id', 'date', 'amount', 'tax_amount', 'created_by', 'status', 'credit_note_id', 'cancelled_at', 'cancel_reason', 'exchange_rate'];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2', 'tax_amount' => 'decimal:2', 'cancelled_at' => 'datetime'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function tenantParent(): ?Model
    {
        return $this->project;
    }
}
