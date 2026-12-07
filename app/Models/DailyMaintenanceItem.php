<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One item of the company's daily maintenance list (engine oil, oil filter, greasing...). */
class DailyMaintenanceItem extends Model
{
    use BelongsToCompany;

    /** What a company starts with; it adds its own items afterwards. */
    public const DEFAULTS = [
        'زيت مكينة',
        'فلتر زيت مكينة',
        'فلاتر ديزل',
        'فلاتر هيدروليك',
        'زيت هيدروليك',
        'فلتر هواء',
        'زيت تروس',
        'فلتر ماء',
        'تشحيم وتنفيخ — صيانة يومية',
    ];

    protected $table = 'equipment_daily_maintenance_items';

    protected $fillable = ['company_id', 'name', 'sort_order', 'is_active'];

    protected $casts = ['sort_order' => 'integer', 'is_active' => 'boolean'];

    /** Gives the current company the default items once: a company that already has any item is left alone. */
    public static function ensureDefaults(): void
    {
        if (static::query()->exists()) {
            return;
        }
        foreach (self::DEFAULTS as $i => $name) {
            static::create(['name' => $name, 'sort_order' => $i + 1, 'is_active' => true]);
        }
    }
}
