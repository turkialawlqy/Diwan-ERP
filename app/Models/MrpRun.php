<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MrpRun extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'run_date', 'horizon_days', 'bucket', 'status', 'error', 'started_at', 'finished_at', 'notes', 'created_by'];

    protected $casts = ['run_date' => 'date', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    /** Still to be worked out, or being worked out now. */
    public function isActive(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    public function suggestions(): HasMany
    {
        return $this->hasMany(MrpSuggestion::class);
    }
}
