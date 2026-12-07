<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Attachment extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'attachable_type', 'attachable_id', 'stage_kind', 'path', 'original_name', 'mime', 'size', 'uploaded_by', 'category'];

    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }
}
