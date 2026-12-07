<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What the client takes off a progress billing: a delay penalty or another deduction. */
class ProgressBillingDeduction extends Model
{
    use BelongsToCompany;

    public const KINDS = ['penalty', 'other'];

    protected $fillable = ['company_id', 'progress_billing_id', 'kind', 'description', 'amount'];

    protected $casts = ['amount' => 'decimal:2'];

    public function billing(): BelongsTo
    {
        return $this->belongsTo(ProgressBilling::class, 'progress_billing_id');
    }

    public function tenantParent(): ?Model
    {
        return $this->billing;
    }
}
