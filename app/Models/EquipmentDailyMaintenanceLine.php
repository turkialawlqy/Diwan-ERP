<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One maintenance item done in a daily maintenance record (always reached through its record). */
class EquipmentDailyMaintenanceLine extends Model
{
    public $timestamps = false;

    protected $table = 'equipment_daily_maintenance_lines';

    protected $fillable = ['daily_maintenance_id', 'item_id', 'quantity', 'notes'];

    protected $casts = ['quantity' => 'float'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(DailyMaintenanceItem::class, 'item_id');
    }
}
