<?php

namespace App\Models;

use App\Services\Documents\DocumentNumberService;
use App\Traits\Auditable;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use Auditable, BelongsToCompany, HasFactory, SoftDeletes;

    protected $fillable = [
        'company_id',
        'code',
        'name',
        'company_name',
        'tax_number',
        'commercial_register',
        'phone',
        'email',
        'address',
        'bank_name',
        'iban',
        'opening_balance',
        'current_balance',
        'status',
        'notes',
        'is_non_resident',
        'wht_category',
        'country',
        'supplier_group_id',
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'current_balance' => 'decimal:2',
        'is_non_resident' => 'boolean',
    ];

    protected static function booted()
    {
        static::creating(function ($supplier) {
            if (empty($supplier->code) && ! empty($supplier->company_id)) {
                $supplier->code = app(DocumentNumberService::class)->next('supplier', null, (int) $supplier->company_id);
            }
        });
    }

    public function purchaseInvoices(): HasMany
    {
        return $this->hasMany(PurchaseInvoice::class);
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }
}
