<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A WhatsApp number or Telegram account allowed to write to the system, and the user it acts as. */
class AssistantSender extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'channel', 'identifier', 'user_id', 'label', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
