<?php

namespace App\Services\Inventory;

use App\Models\Company;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductSerial;
use App\Models\StockLayer;
use App\Models\StockMovement;
use App\Services\Accounting\DocumentPoster;
use App\Services\Accounting\FiscalCalendar;
use App\Services\TenantManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only way stock quantities change.
 *
 * Every change writes a stock movement (quantity + cost) and updates the
 * warehouse balance under row locks. Costing is the company's choice:
 * moving weighted average (default) or FIFO cost layers. Batch (with expiry,
 * issued FEFO) and serial tracking are enforced per product; kits issue their
 * components.
 */
class StockService
{
    public function __construct(protected TenantManager $tenantManager) {}

    /**
     * Stock in. Returns the movement.
     *
     * $data: product_id, warehouse_id, quantity (> 0, base unit), unit_cost,
     *        type, date?, source? (Model), reference?, notes?,
     *        batch_number?, expiry_date?, manufacture_date?, serials? [], total_cost?,
     *        keep_average? (transfers / returns at current cost)
     */
    public function receive(array $data): StockMovement
    {
        $quantity = round((float) $data['quantity'], 4);
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => 'الكمية يجب أن تكون أكبر من صفر.']);
        }

        return DB::transaction(function () use ($data, $quantity) {
            $product = $this->lockProduct($data['product_id']);

            // A kit is not stocked (its components are): receiving it puts the components back at their own cost.
            if ($product->is_kit) {
                $last = null;
                foreach ($product->kitItems()->get() as $component) {
                    $last = $this->receive(array_merge($data, [
                        'product_id' => $component->component_id, 'quantity' => $quantity * (float) $component->quantity,
                        'unit_cost' => null, 'keep_average' => true, 'batch_number' => null, 'batch_id' => null, 'serials' => [],
                    ]));
                }
                if (! $last) {
                    throw ValidationException::withMessages(['items' => "الطقم «{$product->name_ar}» بلا مكونات."]);
                }

                return $last;
            }
            if (! $product->isStockItem()) {
                throw ValidationException::withMessages(['items' => "«{$product->name_ar}» ليس صنفًا مخزنيًا فلا يُستلم في المخزون."]);
            }
            $unitCost = round((float) ($data['unit_cost'] ?? $product->average_cost ?? 0), 4);
            $stock = $this->lockStock($product->id, $data['warehouse_id']);

            // Moving average across all warehouses of the company.
            $costBefore = (float) $product->average_cost ?: (float) $product->purchase_price;
            $onHand = null;
            if (empty($data['keep_average'])) {
                $onHand = (float) InventoryStock::where('product_id', $product->id)->sum('quantity');
                $average = $onHand > 0
                    ? (($onHand * (float) $product->average_cost) + ($quantity * $unitCost)) / ($onHand + $quantity)
                    : $unitCost;
                $product->forceFill(['average_cost' => round($average, 4)])->saveQuietly();
            }

            $batchId = $this->receiveBatch($product, $data, $quantity);
            $this->receiveSerials($product, $data, $quantity);

            // Stock below zero was already issued (costed at the average):
            // the receipt first covers that deficit, so its FIFO layer only
            // holds what is physically left and nothing is costed twice.
            $deficit = max(0, -(float) $stock->quantity);
            $stock->quantity = (float) $stock->quantity + $quantity;
            $stock->save();

            // A value given with the receipt (production output) is kept to the halala: quantity x a unit cost rounded to four places drifts from the entry.
            $movement = $this->movement($product, $data, $quantity, $unitCost, (float) $stock->quantity, $batchId, isset($data['total_cost']) ? (float) $data['total_cost'] : null);

            StockLayer::create([
                'product_id' => $product->id,
                'warehouse_id' => $data['warehouse_id'],
                'movement_id' => $movement->id,
                'date' => $movement->date,
                'quantity' => $quantity,
                'remaining' => max(0, round($quantity - $deficit, 4)),
                'unit_cost' => $unitCost,
            ]);

            // Units below zero went out at the old cost and are replaced at this one: the difference is not stock.
            // Posted (and taken off the stock value) so the inventory account and the valuation stay equal.
            $short = $this->costingMethod() === 'fifo' ? -min($deficit, $quantity) : min(0.0, max((float) $onHand, -$quantity));
            $variance = $onHand === null ? 0.0 : round($short * ($unitCost - $costBefore), 2);
            if ($variance != 0.0) {
                $this->revalue($product->id, (int) $data['warehouse_id'], $variance, ['date' => $movement->date, 'source' => $data['source'] ?? null, 'reference' => $data['reference'] ?? null, 'notes' => 'فرق تكلفة تغطية مخزون سالب']);
                app(DocumentPoster::class)->stockAdjustment('stock_negative_cover', $variance, $movement->date, 'فرق تكلفة تغطية مخزون سالب - '.$product->name_ar);
            }

            return $movement;
        });
    }

    /**
     * Stock out. Returns the total cost of the quantity issued (for COGS).
     *
     * $data: product_id, warehouse_id, quantity (> 0, base unit), type,
     *        date?, source?, reference?, notes?, batch_id?, serials? []
     */
    public function issue(array $data): float
    {
        $quantity = round((float) $data['quantity'], 4);
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => 'الكمية يجب أن تكون أكبر من صفر.']);
        }

        return DB::transaction(function () use ($data, $quantity) {
            $product = $this->lockProduct($data['product_id']);

            // Kits are not stocked: their components are.
            if ($product->is_kit) {
                $total = 0.0;
                foreach ($product->kitItems()->get() as $component) {
                    $total += $this->issue(array_merge($data, [
                        'product_id' => $component->component_id,
                        'quantity' => $quantity * (float) $component->quantity,
                        'batch_id' => null,
                        'serials' => [],
                    ]));
                }

                return round($total, 2);
            }

            if (! $product->isStockItem()) {
                return 0.0;
            }

            $stock = $this->lockStock($product->id, $data['warehouse_id']);
            $available = (float) $stock->quantity;

            if ($available + 0.00005 < $quantity && ! $this->allowsNegativeStock()) {
                $name = $product->name_ar;
                throw ValidationException::withMessages([
                    'items' => "الكمية المتوفرة من «{$name}» في المستودع غير كافية (المتوفر: ".round($available, 4).'، المطلوب: '.$quantity.').',
                ]);
            }

            $this->issueSerials($product, $data, $quantity);

            // Batch tracked items are allocated FEFO (earliest expiry first),
            // possibly across several batches.
            $allocations = $product->tracking === 'batch'
                ? $this->allocateBatches($product, $data, $quantity)
                : [[null, $quantity]];

            $totalCost = 0.0;
            foreach ($allocations as [$batchId, $qty]) {
                $cost = $this->consumeCost($product, (int) $data['warehouse_id'], $qty);
                $totalCost += $cost;

                $stock->quantity = (float) $stock->quantity - $qty;
                $this->movement($product, $data, -$qty, $qty > 0 ? $cost / $qty : 0, (float) $stock->quantity, $batchId, -$cost);
            }

            $stock->save();

            return round($totalCost, 2);
        });
    }

    /**
     * Move stock between warehouses at cost (average unchanged).
     */
    public function transfer(int $productId, int $fromWarehouseId, int $toWarehouseId, float $quantity, array $context = []): float
    {
        return DB::transaction(function () use ($productId, $fromWarehouseId, $toWarehouseId, $quantity, $context) {
            // No batch chosen: it leaves by earliest expiry like any issue, and each batch arrives under its own number.
            if (empty($context['batch_id']) && $this->lockProduct($productId)->tracking === 'batch') {
                $cost = 0.0;
                foreach ($this->splitByBatch($productId, $fromWarehouseId, $quantity) as [$batch, $part]) {
                    $cost += $this->transfer($productId, $fromWarehouseId, $toWarehouseId, $part, ['batch_id' => $batch->id] + $context);
                }

                return round($cost, 2);
            }

            $batch = ! empty($context['batch_id']) ? ProductBatch::find($context['batch_id']) : null;

            $cost = $this->issue(array_merge($context, [
                'product_id' => $productId,
                'warehouse_id' => $fromWarehouseId,
                'quantity' => $quantity,
                'type' => 'transfer_out',
            ]));

            $this->receive(array_merge($context, [
                'product_id' => $productId,
                'warehouse_id' => $toWarehouseId,
                'quantity' => $quantity,
                'unit_cost' => $quantity > 0 ? $cost / $quantity : 0,
                'type' => 'transfer_in',
                'keep_average' => true,
                'batch_number' => $batch?->batch_number,
                'expiry_date' => $batch?->expiry_date?->toDateString(),
            ]));

            return $cost;
        });
    }

    /**
     * Set the warehouse quantity to a counted figure. Returns the signed value
     * of the difference (positive = surplus).
     */
    public function adjustTo(int $productId, int $warehouseId, float $countedQuantity, array $context = [], ?float $snapshot = null): float
    {
        return DB::transaction(function () use ($productId, $warehouseId, $countedQuantity, $context, $snapshot) {
            // The product first, as receive() and issue() do: the opposite order is a deadlock with them.
            $product = $this->lockProduct($productId);
            $current = (float) $this->lockStock($productId, $warehouseId)->quantity;
            // With the quantity the system showed when it was counted, only the counted difference is applied:
            // sales and receipts made since then are kept, not overwritten by the count.
            $difference = round($countedQuantity - ($snapshot ?? $current), 4);

            if ($difference > 0) {
                // A product that never had a cost comes in at its purchase price (and takes it as its average), not at no value.
                $known = (float) $product->average_cost > 0;
                $cost = $known ? (float) $product->average_cost : (float) $product->purchase_price;
                $this->receive(array_merge($context, $this->surplusBatch($product, $warehouseId, $context), [
                    'product_id' => $productId, 'warehouse_id' => $warehouseId, 'quantity' => $difference,
                    'unit_cost' => $cost, 'keep_average' => $known,
                ]));

                return round($difference * $cost, 2);
            }

            if ($difference < 0) {
                return -$this->issue(array_merge($context, [
                    'product_id' => $productId, 'warehouse_id' => $warehouseId, 'quantity' => -$difference,
                ]));
            }

            return 0.0;
        });
    }

    /**
     * A count does not say which batch a surplus belongs to. It joins the batch that leaves first (earliest
     * expiry), so its shelf life is never overstated; with no batch in the warehouse yet, a batch named after the count.
     */
    protected function surplusBatch(Product $product, int $warehouseId, array $context): array
    {
        if ($product->tracking !== 'batch' || ! empty($context['batch_id']) || ! empty($context['batch_number'])) {
            return [];
        }
        $batch = ProductBatch::where('product_id', $product->id)->where('warehouse_id', $warehouseId)
            ->orderByRaw('CASE WHEN quantity > 0 THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')->orderBy('expiry_date')->orderBy('id')
            ->first();

        return $batch ? ['batch_id' => $batch->id] : ['batch_number' => 'COUNT-'.($context['reference'] ?? now()->format('Ymd'))];
    }

    /**
     * Quantity on hand of a product in a warehouse (or all warehouses).
     */
    public function onHand(int $productId, ?int $warehouseId = null): float
    {
        return (float) InventoryStock::where('product_id', $productId)
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->sum('quantity');
    }

    /**
     * Quantity of a product in a warehouse as of a date, from the movements ledger.
     */
    public function quantityAsOf(int $productId, int $warehouseId, Carbon $date): float
    {
        return (float) StockMovement::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('date', '<=', $date->toDateString().' 23:59:59')
            ->sum('quantity');
    }

    protected function consumeCost(Product $product, int $warehouseId, float $quantity): float
    {
        $remaining = $quantity;
        $fifoCost = 0.0;

        // Layers are always consumed so FIFO stays consistent if the method changes.
        $layers = StockLayer::where('product_id', $product->id)
            ->where('warehouse_id', $warehouseId)
            ->where('remaining', '>', 0)
            ->orderBy('date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($layers as $layer) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, (float) $layer->remaining);
            $layer->remaining = round((float) $layer->remaining - $take, 4);
            $layer->save();
            $fifoCost += $take * (float) $layer->unit_cost;
            $remaining -= $take;
        }

        // Quantity without layers (negative stock) is costed at the average,
        // or the purchase price when nothing was received yet (never at zero).
        $fallback = (float) $product->average_cost > 0 ? (float) $product->average_cost : (float) $product->purchase_price;
        $fifoCost += max(0, $remaining) * $fallback;

        return round($this->costingMethod() === 'fifo' ? $fifoCost : $quantity * $fallback, 2);
    }

    protected function receiveBatch(Product $product, array $data, float $quantity): ?int
    {
        if ($product->tracking !== 'batch') {
            return null;
        }

        $number = trim((string) ($data['batch_number'] ?? ''));
        // Putting back what left (invoice edit/delete, return, cancelled delivery, transfer receipt): the very batch it left from.
        if ($number === '' && ! empty($data['batch_id'])) {
            $batch = ProductBatch::where('product_id', $product->id)->whereKey($data['batch_id'])->lockForUpdate()->first();
            if ($batch) {
                $batch->quantity = (float) $batch->quantity + $quantity;
                $batch->save();

                return $batch->id;
            }
        }
        if ($number === '') {
            throw ValidationException::withMessages(['items' => "الصنف «{$product->name_ar}» يتطلب رقم تشغيلة (Batch)."]);
        }

        $batch = $this->lockRow(ProductBatch::class, ['product_id' => $product->id, 'warehouse_id' => $data['warehouse_id'], 'batch_number' => $number],
            ['expiry_date' => $data['expiry_date'] ?? null, 'manufacture_date' => $data['manufacture_date'] ?? null, 'quantity' => 0]);
        $batch->quantity = (float) $batch->quantity + $quantity;
        if (! empty($data['expiry_date']) && ! $batch->expiry_date) {
            $batch->expiry_date = $data['expiry_date'];
        }
        $batch->save();

        return $batch->id;
    }

    /**
     * Which batches a quantity leaves from when none is chosen (earliest expiry first): [[batch, quantity], ...].
     * For callers that have to carry each batch to another warehouse.
     *
     * @return list<array{0:ProductBatch,1:float}>
     */
    protected function splitByBatch(int $productId, int $warehouseId, float $quantity): array
    {
        $product = $this->lockProduct($productId);
        $parts = [];
        $remaining = round($quantity, 4);
        foreach (ProductBatch::where('product_id', $productId)->where('warehouse_id', $warehouseId)->where('quantity', '>', 0)
            ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')->orderBy('expiry_date')->orderBy('id')->lockForUpdate()->get() as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, (float) $batch->quantity);
            $parts[] = [$batch, $take];
            $remaining = round($remaining - $take, 4);
        }
        if ($remaining > 0) {
            throw ValidationException::withMessages(['items' => "كميات التشغيلات المتاحة من «{$product->name_ar}» غير كافية."]);
        }

        return $parts;
    }

    protected function allocateBatches(Product $product, array $data, float $quantity): array
    {
        $query = ProductBatch::where('product_id', $product->id)
            ->where('warehouse_id', $data['warehouse_id'])
            ->where('quantity', '>', 0)
            ->lockForUpdate();

        $batches = ! empty($data['batch_id'])
            ? $query->whereKey($data['batch_id'])->get()
            : $query->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')->orderBy('expiry_date')->orderBy('id')->get();

        $allocations = [];
        $remaining = $quantity;

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, (float) $batch->quantity);
            $batch->quantity = round((float) $batch->quantity - $take, 4);
            $batch->save();
            $allocations[] = [$batch->id, $take];
            $remaining = round($remaining - $take, 4);
        }

        if ($remaining > 0) {
            if (! $this->allowsNegativeStock()) {
                throw ValidationException::withMessages(['items' => "كميات التشغيلات المتاحة من «{$product->name_ar}» غير كافية."]);
            }
            $allocations[] = [null, $remaining];
        }

        return $allocations;
    }

    protected function receiveSerials(Product $product, array $data, float $quantity): void
    {
        if ($product->tracking !== 'serial') {
            return;
        }

        $serials = array_values(array_unique(array_filter(array_map('trim', $data['serials'] ?? []))));
        // Undoing a document that issued serials (no list given): the serials it took go back.
        if (! $serials && ! empty($data['source']) && $data['source'] instanceof Model) {
            $serials = ProductSerial::where('product_id', $product->id)->where('status', '!=', 'in_stock')
                ->where('last_source_type', $this->sourceType($data))->where('last_source_id', $this->sourceId($data))
                ->orderBy('id')->limit((int) round($quantity))->pluck('serial_number')->all();
        }
        if (count($serials) !== (int) round($quantity)) {
            throw ValidationException::withMessages(['items' => "الصنف «{$product->name_ar}» يتطلب إدخال {$quantity} رقم تسلسلي."]);
        }

        foreach ($serials as $serial) {
            $existing = ProductSerial::where('product_id', $product->id)->where('serial_number', $serial)->first();
            if ($existing && $existing->status === 'in_stock') {
                throw ValidationException::withMessages(['items' => "الرقم التسلسلي {$serial} موجود بالمخزون مسبقاً."]);
            }

            $row = ProductSerial::updateOrCreate(
                ['product_id' => $product->id, 'serial_number' => $serial],
                ['warehouse_id' => $data['warehouse_id'], 'status' => 'in_stock', 'last_source_type' => $this->sourceType($data), 'last_source_id' => $this->sourceId($data)],
            );
            $this->serialEvents([$row->id], $product, 'in', $data);
        }
    }

    /** Every receipt and issue of a serial is kept: the serial itself remembers its last document only. */
    protected function serialEvents(array $serialIds, Product $product, string $direction, array $data): void
    {
        $stamp = now();
        DB::table('product_serial_events')->insert(array_map(fn ($id) => [
            'company_id' => $product->company_id, 'product_serial_id' => $id, 'product_id' => $product->id, 'direction' => $direction,
            'type' => $data['type'] ?? null, 'source_type' => $this->sourceType($data), 'source_id' => $this->sourceId($data),
            'reference' => isset($data['reference']) ? mb_substr((string) $data['reference'], 0, 250) : null,
            'date' => Carbon::parse($data['date'] ?? now())->toDateString(), 'created_at' => $stamp, 'updated_at' => $stamp,
        ], $serialIds));
    }

    protected function issueSerials(Product $product, array $data, float $quantity): void
    {
        if ($product->tracking !== 'serial') {
            return;
        }

        $serials = array_values(array_unique(array_filter(array_map('trim', $data['serials'] ?? []))));
        if (count($serials) !== (int) round($quantity)) {
            throw ValidationException::withMessages(['items' => "يجب تحديد {$quantity} رقم تسلسلي للصنف «{$product->name_ar}»."]);
        }

        $found = ProductSerial::where('product_id', $product->id)
            ->where('warehouse_id', $data['warehouse_id'])
            ->where('status', 'in_stock')
            ->whereIn('serial_number', $serials)
            ->lockForUpdate()
            ->get();

        if ($found->count() !== count($serials)) {
            throw ValidationException::withMessages(['items' => "بعض الأرقام التسلسلية للصنف «{$product->name_ar}» غير متوفرة في المستودع."]);
        }

        $status = in_array($data['type'] ?? '', ['transfer_out'], true) ? 'in_transit' : (($data['type'] ?? '') === 'damage' ? 'scrapped' : 'sold');

        ProductSerial::whereIn('id', $found->pluck('id'))->update([
            'status' => $status,
            'warehouse_id' => $status === 'sold' || $status === 'scrapped' ? null : $data['warehouse_id'],
            'last_source_type' => $this->sourceType($data),
            'last_source_id' => $this->sourceId($data),
        ]);
        $this->serialEvents($found->pluck('id')->all(), $product, 'out', $data);
    }

    /**
     * Value-only movement (quantity 0): landed costs and price variances
     * capitalised on stock, so the valuation report matches the ledger.
     */
    public function revalue(int $productId, int $warehouseId, float $value, array $context = []): ?StockMovement
    {
        if (abs($value) < 0.005) {
            return null;
        }
        $product = Product::findOrFail($productId);
        $balance = (float) InventoryStock::where('product_id', $productId)->where('warehouse_id', $warehouseId)->value('quantity');

        return $this->movement($product, $context + ['warehouse_id' => $warehouseId, 'type' => 'revaluation'], 0, 0, $balance, null, $value);
    }

    protected function movement(Product $product, array $data, float $quantity, float $unitCost, float $balance, ?int $batchId, ?float $totalCost = null): StockMovement
    {
        // A closed period keeps its quantities as it keeps its amounts: a movement with no journal entry
        // (a free issue, a zero-cost receipt) would otherwise slip past the ledger's own check.
        app(FiscalCalendar::class)->assertOpen(Carbon::parse($data['date'] ?? now()), (int) $product->company_id);

        return StockMovement::create([
            'product_id' => $product->id,
            'warehouse_id' => $data['warehouse_id'],
            'batch_id' => $batchId,
            'type' => $data['type'] ?? ($quantity > 0 ? 'adjustment' : 'adjustment'),
            'date' => Carbon::parse($data['date'] ?? now())->toDateString(),
            'quantity' => $quantity,
            'unit_cost' => round($unitCost, 4),
            'total_cost' => round($totalCost ?? $quantity * $unitCost, 2),
            'balance_quantity' => round($balance, 4),
            'source_type' => $this->sourceType($data),
            'source_id' => $this->sourceId($data),
            'reference' => $data['reference'] ?? null,
            'notes' => isset($data['notes']) ? mb_substr((string) $data['notes'], 0, 250) : null,
            'created_by' => auth()->id(),
        ]);
    }

    protected function lockProduct(int $productId): Product
    {
        return Product::whereKey($productId)->lockForUpdate()->firstOrFail();
    }

    protected function lockStock(int $productId, int $warehouseId): InventoryStock
    {
        return $this->lockRow(InventoryStock::class, ['product_id' => $productId, 'warehouse_id' => $warehouseId], ['quantity' => 0]);
    }

    /**
     * The row for $key, under lock, created if it is the first. A document that read anything earlier has an older
     * snapshot and cannot see a row another one committed since, so the row is added with INSERT IGNORE (a plain
     * insert would fail on the unique key). Only then is it read under lock: a locking read of a row that does not
     * exist yet takes a gap lock, and two first receipts of different products would deadlock on it.
     *
     * @param  class-string<Model>  $model
     */
    protected function lockRow(string $model, array $key, array $values): Model
    {
        if (! $model::where($key)->exists()) {
            $now = now();
            $model::insertOrIgnore($key + $values + ['company_id' => $this->tenantManager->getTenantId(), 'created_at' => $now, 'updated_at' => $now]);
        }

        return $model::where($key)->lockForUpdate()->firstOrFail();
    }

    protected function sourceType(array $data): ?string
    {
        return isset($data['source']) && $data['source'] instanceof Model ? $data['source']->getMorphClass() : ($data['source_type'] ?? null);
    }

    protected function sourceId(array $data): ?int
    {
        return isset($data['source']) && $data['source'] instanceof Model ? $data['source']->getKey() : ($data['source_id'] ?? null);
    }

    protected function company(): ?Company
    {
        return $this->tenantManager->getCompany();
    }

    public function costingMethod(): string
    {
        return $this->company()?->setting('costing_method', 'average') === 'fifo' ? 'fifo' : 'average';
    }

    protected function allowsNegativeStock(): bool
    {
        return (bool) $this->company()?->setting('allow_negative_stock', false);
    }
}
