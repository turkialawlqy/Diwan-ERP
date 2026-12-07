<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A retention release (client or subcontractor) or a subcontractor advance: the record its entry hangs on. */
class ProjectFinanceEvent extends Model
{
    use Auditable, BelongsToCompany;

    public const KINDS = ['retention_release', 'sub_retention_release', 'sub_advance'];

    protected $fillable = ['company_id', 'project_id', 'subcontract_id', 'kind', 'date', 'amount', 'journal_entry_id', 'status', 'cancelled_at', 'cancel_reason', 'created_by', 'allocations'];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2', 'cancelled_at' => 'datetime', 'allocations' => 'array'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function subcontract(): BelongsTo
    {
        return $this->belongsTo(Subcontract::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function tenantParent(): ?Model
    {
        return $this->project;
    }
}
