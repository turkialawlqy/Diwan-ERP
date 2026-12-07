<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A delay penalty or a back-charge taken off a subcontractor's certificate. */
class SubcontractCertificateDeduction extends Model
{
    use BelongsToCompany;

    public const KINDS = ['penalty', 'backcharge', 'other'];

    protected $fillable = ['company_id', 'subcontract_certificate_id', 'kind', 'description', 'amount'];

    protected $casts = ['amount' => 'decimal:2'];

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(SubcontractCertificate::class, 'subcontract_certificate_id');
    }

    public function tenantParent(): ?Model
    {
        return $this->certificate;
    }
}
