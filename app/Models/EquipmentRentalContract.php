<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One contract for a group of equipment; each equipment is a rental line with its own price and basis. */
class EquipmentRentalContract extends Model
{
    use Auditable, BelongsToCompany;

    protected $fillable = ['company_id', 'number', 'type', 'customer_id', 'project_id', 'start_date', 'end_date', 'site', 'status', 'notes', 'created_by'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date'];

    public function lines(): HasMany
    {
        return $this->hasMany(EquipmentRental::class, 'contract_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
