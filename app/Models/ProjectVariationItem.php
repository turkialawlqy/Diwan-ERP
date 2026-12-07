<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A line of a variation order: more or less of a BOQ line of the contract, or a new line. */
class ProjectVariationItem extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'project_variation_id', 'boq_item_id', 'description', 'unit', 'quantity', 'unit_price', 'unit_cost'];

    protected $casts = ['quantity' => 'decimal:4', 'unit_price' => 'decimal:4', 'unit_cost' => 'decimal:4'];

    public function variation(): BelongsTo
    {
        return $this->belongsTo(ProjectVariation::class, 'project_variation_id');
    }

    public function boqItem(): BelongsTo
    {
        return $this->belongsTo(ProjectBoqItem::class, 'boq_item_id');
    }

    public function tenantParent(): ?Model
    {
        return $this->variation;
    }
}
