<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use App\Traits\InProjectBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LetterOfGuarantee extends Model
{
    use Auditable, BelongsToCompany, InProjectBranch;

    protected $table = 'letters_of_guarantee';

    protected $fillable = ['company_id', 'project_id', 'type', 'number', 'bank_name', 'beneficiary', 'amount', 'cash_margin', 'issue_date', 'expiry_date', 'status', 'notes', 'bank_account_id', 'margin_held', 'commission_total', 'original_expiry_date', 'closed_on'];

    protected $casts = ['issue_date' => 'date', 'expiry_date' => 'date', 'original_expiry_date' => 'date', 'closed_on' => 'date'];

    public function events(): HasMany
    {
        return $this->hasMany(GuaranteeEvent::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
