<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A change to a subcontract's value or end date after signing; the contract value is the original plus its addenda. */
class SubcontractAddendum extends Model
{
    use Auditable, BelongsToCompany;

    protected $table = 'subcontract_addenda';

    protected $fillable = ['company_id', 'subcontract_id', 'sequence', 'date', 'description', 'amount', 'new_end_date', 'created_by'];

    protected $casts = ['date' => 'date', 'new_end_date' => 'date', 'amount' => 'decimal:2'];

    public function subcontract(): BelongsTo
    {
        return $this->belongsTo(Subcontract::class);
    }

    public function tenantParent(): ?Model
    {
        return $this->subcontract;
    }
}
