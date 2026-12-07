<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class ProjectBoqItem extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'project_id', 'parent_id', 'variation_id', 'code', 'description', 'unit', 'quantity', 'unit_price', 'unit_cost', 'billed_quantity', 'executed_quantity', 'is_group', 'sort'];

    protected $casts = ['quantity' => 'decimal:4', 'billed_quantity' => 'decimal:4', 'executed_quantity' => 'decimal:4', 'unit_price' => 'decimal:4', 'unit_cost' => 'decimal:4', 'is_group' => 'boolean'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(ProjectBoqItem::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(ProjectBoqItem::class, 'parent_id');
    }

    /**
     * The value the cumulative work of a project may not pass, when it has omission variations (lines with a negative
     * quantity): the contract value, i.e. every line at its rate, the omissions taken off. Null when there is none —
     * each line's own quantity is then limit enough.
     */
    /**
     * Set (or, with $add, increase) one quantity column of many lines in a single statement per 500 lines.
     *
     * @param  array<int, float>  $byId  line id => quantity
     */
    public static function writeQuantities(string $column, array $byId, bool $add = false): void
    {
        if (! in_array($column, ['billed_quantity', 'executed_quantity'], true)) {
            throw new \InvalidArgumentException("Unknown quantity column [{$column}].");
        }
        foreach (array_chunk($byId, 500, true) as $chunk) {
            $cases = '';
            foreach ($chunk as $id => $quantity) {
                $cases .= ' WHEN '.(int) $id.' THEN '.number_format((float) $quantity, 4, '.', '');
            }
            static::whereIn('id', array_keys($chunk))->update([
                $column => DB::raw(($add ? "{$column} + " : '')."CASE id{$cases} END"),
                'updated_at' => now(),
            ]);
        }
    }

    public static function omissionCeiling(int $projectId): ?float
    {
        $items = static::where('project_id', $projectId)->where('is_group', false)->get(['quantity', 'unit_price']);
        if (! $items->contains(fn ($i) => (float) $i->quantity < 0)) {
            return null;
        }

        return round((float) $items->sum(fn ($i) => round((float) $i->quantity * (float) $i->unit_price, 2)), 2);
    }

    public function tenantParent(): ?Model
    {
        return $this->project;
    }
}
