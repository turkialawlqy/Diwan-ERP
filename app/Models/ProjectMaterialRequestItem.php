<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A material of a site request: asked for, issued so far and sent to purchasing so far. */
class ProjectMaterialRequestItem extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'project_material_request_id', 'product_id', 'boq_item_id', 'quantity', 'issued_quantity', 'ordered_quantity', 'notes'];

    protected $casts = ['quantity' => 'decimal:4', 'issued_quantity' => 'decimal:4', 'ordered_quantity' => 'decimal:4'];

    public function request(): BelongsTo
    {
        return $this->belongsTo(ProjectMaterialRequest::class, 'project_material_request_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function boqItem(): BelongsTo
    {
        return $this->belongsTo(ProjectBoqItem::class, 'boq_item_id');
    }
}
