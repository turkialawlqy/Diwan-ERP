<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The daily maintenance done to one piece of equipment on one day; its lines are the items done. */
class EquipmentDailyMaintenance extends Model
{
    use BelongsToCompany;

    protected $table = 'equipment_daily_maintenances';

    protected $fillable = ['company_id', 'equipment_id', 'date', 'technician', 'hours_reading', 'km_reading', 'notes', 'created_by'];

    protected $casts = ['date' => 'date', 'hours_reading' => 'float', 'km_reading' => 'float'];

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(EquipmentDailyMaintenanceLine::class, 'daily_maintenance_id');
    }
}
