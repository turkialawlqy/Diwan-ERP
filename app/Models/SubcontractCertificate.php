<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubcontractCertificate extends Model
{
    use Auditable, BelongsToCompany;

    protected $fillable = ['company_id', 'subcontract_id', 'number', 'date', 'cumulative_value', 'current_value', 'advance_recovery', 'retention', 'vat_rate', 'vat_amount', 'net_payable', 'supplier_invoice_number', 'status', 'created_by', 'deductions', 'approved_by', 'approved_at', 'cancelled_on', 'cancel_reason', 'purchase_invoice_id', 'retention_released'];

    protected $casts = ['date' => 'date', 'cancelled_on' => 'date', 'approved_at' => 'datetime'];

    public function subcontract(): BelongsTo
    {
        return $this->belongsTo(Subcontract::class);
    }

    /** Penalties and back-charges taken off this certificate. */
    public function deductionLines(): HasMany
    {
        return $this->hasMany(SubcontractCertificateDeduction::class);
    }

    public function tenantParent(): ?Model
    {
        return $this->subcontract;
    }
}
