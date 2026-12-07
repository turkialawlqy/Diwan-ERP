<?php

namespace App\Services\Assistant\Operations;

use App\Models\AssistantMessage;
use App\Models\User;

/**
 * A supplier's invoice read from a photo or PDF. A purchase invoice posts to stock and to the books the moment it is
 * saved, so the assistant never saves one: what it read waits in the assistant's inbox, and a reviewer opens it in the
 * purchase-invoice form already filled, corrects it and saves.
 */
class SupplierInvoiceOperation extends Operation
{
    public function key(): string
    {
        return 'supplier_invoice';
    }

    public function label(): string
    {
        return 'فاتورة مورد (مشتريات)';
    }

    public function permission(): string
    {
        return 'purchases.invoices.create';
    }

    public function lookups(): array
    {
        return ['supplier', 'product'];
    }

    public function description(): string
    {
        return 'Record a supplier (purchase) invoice read from the photo, PDF or text the sender sent. It is saved for review, not posted. '
            .'Search the supplier and each item with the lookup tool first and pass their ids when found; when the supplier or an item is not found, '
            .'leave its id null and pass the name as written on the invoice — the reviewer will pick or create it. Amounts are exactly as printed.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'required' => ['supplier_name', 'items'], 'properties' => [
            'supplier_id' => ['type' => ['integer', 'null'], 'description' => 'Id from lookup, or null when not found'],
            'supplier_name' => ['type' => 'string'],
            'supplier_tax_number' => ['type' => ['string', 'null']],
            'supplier_invoice_number' => ['type' => ['string', 'null'], 'description' => 'The invoice number printed by the supplier'],
            'invoice_date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD'],
            'due_date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD'],
            'total' => ['type' => ['number', 'null'], 'description' => 'Grand total including tax, as printed'],
            'notes' => ['type' => ['string', 'null']],
            'items' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'required' => ['description', 'quantity', 'unit_price'], 'properties' => [
                'product_id' => ['type' => ['integer', 'null'], 'description' => 'Id from lookup, or null when not found'],
                'description' => ['type' => 'string'],
                'quantity' => ['type' => 'number'],
                'unit_price' => ['type' => 'number', 'description' => 'Price of one unit before tax'],
                'discount' => ['type' => ['number', 'null'], 'description' => 'Line discount amount'],
                'tax_rate' => ['type' => ['number', 'null'], 'description' => 'Tax percent of the line, e.g. 15'],
            ]]],
        ]];
    }

    protected function rules(): array
    {
        return [
            'supplier_id' => 'nullable|integer|tenant_exists:suppliers,id',
            'supplier_name' => 'required|string|max:190',
            'supplier_tax_number' => 'nullable|string|max:40',
            'supplier_invoice_number' => 'nullable|string|max:50',
            'invoice_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'total' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1|max:200',
            'items.*.product_id' => 'nullable|integer|tenant_exists:products,id',
            'items.*.description' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|min:0.0001',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
        ];
    }

    protected function record(array $input, AssistantMessage $message, User $user): array
    {
        return [
            'label' => $this->label(),
            'number' => $message->reference(),
            'url' => route('purchases.invoices.create', ['assistant' => $message->id], false),
            'review' => true,
            'payload' => $input,
            'note' => 'Saved for review under this reference; an accountant completes it in the purchase-invoice form. Tell the sender it awaits review.',
        ];
    }
}
