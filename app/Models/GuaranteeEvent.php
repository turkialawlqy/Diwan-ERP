<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A step in the life of a letter of guarantee: issue, extension, release or liquidation, with its journal entry. */
class GuaranteeEvent extends Model
{
    use BelongsToCompany;

    public const KINDS = ['issue', 'extension', 'release', 'liquidation'];

    protected $fillable = ['company_id', 'letter_of_guarantee_id', 'kind', 'date', 'amount', 'commission', 'expiry_date', 'journal_entry_id', 'notes', 'created_by'];

    protected $casts = ['date' => 'date', 'expiry_date' => 'date', 'amount' => 'decimal:2', 'commission' => 'decimal:2'];

    public function letter(): BelongsTo
    {
        return $this->belongsTo(LetterOfGuarantee::class, 'letter_of_guarantee_id');
    }
}
