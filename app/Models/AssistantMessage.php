<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A message received from WhatsApp or Telegram and what the assistant made of it. */
class AssistantMessage extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['received', 'processing', 'needs_info', 'review', 'done', 'rejected', 'failed'];

    protected $fillable = ['company_id', 'channel', 'identifier', 'sender_name', 'external_id', 'user_id', 'body', 'attachment_path', 'attachment_mime', 'attachment_name',
        'meta', 'status', 'operation', 'results', 'payload', 'reply', 'error', 'input_tokens', 'output_tokens', 'processed_at'];

    protected $casts = ['meta' => 'array', 'results' => 'array', 'payload' => 'array', 'processed_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The reference a sender is given for a message that waits for a reviewer. */
    public function reference(): string
    {
        return 'AI-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }
}
