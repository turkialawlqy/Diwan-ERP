<?php

namespace App\Services\Manufacturing;

use App\Models\Bom;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderMaterial;
use App\Models\ProductionOrderOperation;
use App\Models\ProductionReceipt;
use App\Models\ProductionTimeLog;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\Routing;
use App\Models\WorkCenter;
use App\Services\Accounting\PostingService;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Job costing. A production order draws materials from stock into work in
 * progress (Dr WIP / Cr inventory), takes labour and machine time at the work
 * centre rates (Dr WIP / Cr applied labour / overhead) and hands finished
 * goods back to stock at the cost accumulated (Dr inventory / Cr WIP). What is
 * left in WIP when the order is closed becomes a production variance.
 */
class ProductionService
{
    public function __construct(
        protected StockService $stock,
        protected PostingService $posting,
        protected DocumentNumberService $numbers,
    ) {}

    // ------------------------------------------------------------------ create

    /** @param array{product_id:int, quantity:float, warehouse_id:int, output_warehouse_id?:?int, bom_id?:?int, routing_id?:?int, planned_start?:?string, planned_end?:?string, sales_order_id?:?int, priority?:?int, notes?:?string} $data */
    public function create(array $data): ProductionOrder
    {
        $quantity = round((float) $data['quantity'], 4);
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => 'الكمية يجب أن تكون أكبر من صفر.']);
        }

        return DB::transaction(function () use ($data, $quantity) {
            $bom = ! empty($data['bom_id'])
                ? Bom::with('items')->findOrFail($data['bom_id'])
                : $this->defaultBom((int) $data['product_id']);
            if ($bom && (int) $bom->product_id !== (int) $data['product_id']) {
                throw ValidationException::withMessages(['bom_id' => 'قائمة المواد لا تخص هذا المنتج.']);
            }
            $routing = ! empty($data['routing_id']) ? Routing::with('operations')->findOrFail($data['routing_id']) : ($bom?->routing_id ? Routing::with('operations')->find($bom->routing_id) : null);

            $start = ! empty($data['planned_start']) ? Carbon::parse($data['planned_start']) : now();
            $order = ProductionOrder::create([
                'order_number' => $this->numbers->next('production_order', $start),
                'product_id' => $data['product_id'],
                'bom_id' => $bom?->id,
                'routing_id' => $routing?->id,
                'warehouse_id' => $data['warehouse_id'],
                'output_warehouse_id' => $data['output_warehouse_id'] ?? null,
                'quantity' => $quantity,
                'planned_start' => $start->toDateString(),
                'planned_end' => ! empty($data['planned_end']) ? Carbon::parse($data['planned_end'])->toDateString() : null,
                'status' => 'draft',
                'priority' => $data['priority'] ?? 3,
                'sales_order_id' => $data['sales_order_id'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            $this->planMaterials($order, $bom);
            $this->planOperations($order, $routing);

            return $order;
        });
    }

    public function defaultBom(int $productId): ?Bom
    {
        return Bom::with('items')->where('product_id', $productId)->where('is_active', true)
            ->orderByDesc('is_default')->orderByDesc('id')->first();
    }

    /** Materials needed for the quantity, with the BOM's and each line's scrap allowance. */
    public function planMaterials(ProductionOrder $order, ?Bom $bom): void
    {
        $order->materials()->delete();
        if (! $bom) {
            return;
        }
        $runs = (float) $order->quantity / max(0.0001, (float) $bom->output_quantity);
        foreach ($bom->items as $item) {
            $need = (float) $item->quantity * $runs * (1 + (float) $item->scrap_percent / 100) * (1 + (float) $bom->scrap_percent / 100);
            $order->materials()->create(['product_id' => $item->component_id, 'planned_quantity' => round($need, 4)]);
        }
    }

    public function planOperations(ProductionOrder $order, ?Routing $routing): void
    {
        $order->operations()->delete();
        if (! $routing) {
            return;
        }
        $start = Carbon::parse($order->planned_start ?? now());
        $elapsed = 0.0;
        foreach ($routing->operations->sortBy('seq') as $op) {
            $wc = WorkCenter::find($op->work_center_id);
            $efficiency = max(1.0, (float) ($wc?->efficiency ?? 100)) / 100;
            $minutes = round(((float) $op->setup_minutes + (float) $op->run_minutes * (float) $order->quantity) / $efficiency, 2);
            $dayMinutes = max(60.0, (float) ($wc?->dailyMinutes() ?? 480));
            $order->operations()->create([
                'seq' => $op->seq, 'name' => $op->name, 'work_center_id' => $op->work_center_id,
                'planned_minutes' => $minutes,
                'planned_date' => $start->copy()->addDays((int) floor($elapsed / $dayMinutes))->toDateString(),
            ]);
            $elapsed += $minutes;
        }
    }

    // ------------------------------------------------------------------ lifecycle

    public function release(ProductionOrder $order): ProductionOrder
    {
        return DB::transaction(function () use ($order) {
            $this->lock($order);
            $this->assertStatus($order, ['draft'], 'الإفراج يكون لأمر في حالة مسودة.');
            if (! $order->materials()->exists() && ! $order->operations()->exists()) {
                throw ValidationException::withMessages(['order' => 'أمر الإنتاج بلا مواد ولا عمليات. اختر قائمة مواد أو مسار تشغيل.']);
            }
            // An item kept at standard: the order carries the standard of the day it is released.
            app(StandardCostService::class)->freeze($order);
            $order->update(['status' => 'released']);

            return $order;
        });
    }

    public function cancel(ProductionOrder $order): ProductionOrder
    {
        return DB::transaction(function () use ($order) {
            $this->lock($order);
            $this->assertStatus($order, ['draft', 'released'], 'لا يمكن إلغاء أمر بدأ تنفيذه.');
            if ($order->materials()->where('issued_quantity', '>', 0)->exists() || $order->timeLogs()->exists() || $order->receipts()->exists()) {
                throw ValidationException::withMessages(['order' => 'للأمر حركات مسجلة فلا يُلغى. أغلقه بدلاً من ذلك.']);
            }
            $order->update(['status' => 'cancelled']);

            return $order;
        });
    }

    // ------------------------------------------------------------------ materials

    /** @param  array<int, string>  $serials  of a serial-tracked component; none named: the oldest in the warehouse */
    public function issueMaterial(ProductionOrder $order, ProductionOrderMaterial $material, float $quantity, ?string $date = null, array $serials = []): float
    {
        $quantity = round($quantity, 4);
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => 'الكمية يجب أن تكون أكبر من صفر.']);
        }
        $date = Carbon::parse($date ?? now());

        return DB::transaction(function () use ($order, $material, $quantity, $date, $serials) {
            $this->lock($order);
            $this->assertStatus($order, ['released', 'in_progress'], 'صرف المواد لأمر مُفرَج عنه أو قيد التنفيذ فقط.');
            $cost = $this->draw($order, $material, $quantity, $date, Product::findOrFail($material->product_id), $serials);
            $this->issued($order, $cost, $date);

            return $cost;
        });
    }

    /** One material out of stock and onto its line; the order's total and the entry are the caller's. */
    protected function draw(ProductionOrder $order, ProductionOrderMaterial $material, float $quantity, Carbon $date, Product $product, array $serials = []): float
    {
        $this->lock($material);
        $cost = round($this->stock->issue(Tracking::issue($product, (int) $order->warehouse_id, $quantity, $serials) + [
            'product_id' => $material->product_id,
            'warehouse_id' => $order->warehouse_id,
            'quantity' => $quantity,
            'type' => 'production_out',
            'date' => $date,
            'source' => $order,
            'reference' => $order->order_number,
        ]), 2);
        $material->update(['issued_quantity' => (float) $material->issued_quantity + $quantity, 'cost' => (float) $material->cost + $cost]);

        return $cost;
    }

    /** The cost of what was drawn goes on the order and into work in progress: one entry per issue. */
    protected function issued(ProductionOrder $order, float $cost, Carbon $date): void
    {
        $order->update(['material_cost' => (float) $order->material_cost + $cost]);
        $this->post($order, $date, "صرف مواد لأمر إنتاج {$order->order_number}", [['role' => 'wip', 'debit' => $cost], ['role' => 'inventory', 'credit' => $cost]]);
        $this->started($order, $date);
    }

    /** Issue whatever is still planned and not yet issued. */
    public function issueRemaining(ProductionOrder $order, ?string $date = null): float
    {
        $date = Carbon::parse($date ?? now());

        return DB::transaction(function () use ($order, $date) {
            // Locked before reading what is left: a second click then finds nothing left to issue.
            $this->lock($order);
            // Always in product order: two orders sharing components then lock them in the same sequence.
            $materials = $order->materials()->orderBy('product_id')->orderBy('id')->get();
            $products = Product::whereIn('id', $materials->pluck('product_id')->unique())->get()->keyBy('id');
            $total = 0.0;
            $drawn = false;
            foreach ($materials as $material) {
                $left = round((float) $material->planned_quantity - $material->netIssued(), 4);
                if ($left > 0) {
                    $this->assertStatus($order, ['released', 'in_progress'], 'صرف المواد لأمر مُفرَج عنه أو قيد التنفيذ فقط.');
                    $total += $this->draw($order, $material, $left, $date, $products[$material->product_id] ?? Product::findOrFail($material->product_id));
                    $drawn = true;
                }
            }
            // One entry for the whole issue, however many materials the order has.
            if ($drawn) {
                $this->issued($order, round($total, 2), $date);
            }

            return round($total, 2);
        });
    }

    public function returnMaterial(ProductionOrder $order, ProductionOrderMaterial $material, float $quantity, ?string $date = null): float
    {
        $quantity = round($quantity, 4);
        $date = Carbon::parse($date ?? now());

        return DB::transaction(function () use ($order, $material, $quantity, $date) {
            $this->lock($order);
            $this->assertStatus($order, ['released', 'in_progress'], 'إرجاع المواد لأمر مُفرَج عنه أو قيد التنفيذ فقط.');
            $this->lock($material);
            if ($quantity <= 0 || $quantity > round($material->netIssued(), 4)) {
                throw ValidationException::withMessages(['quantity' => 'كمية الإرجاع أكبر من المصروف.']);
            }
            $unit = (float) $material->cost / max(0.0001, $material->netIssued());
            $cost = round($unit * $quantity, 2);
            // A batch goes back to the batch it left; serials back are the ones this order took.
            $this->stock->receive(Tracking::returned(Product::findOrFail($material->product_id), $order, 'production_out') + [
                'product_id' => $material->product_id, 'warehouse_id' => $order->warehouse_id, 'quantity' => $quantity, 'unit_cost' => $unit, 'total_cost' => $cost,
                'type' => 'production_return', 'date' => $date, 'source' => $order, 'reference' => $order->order_number,
            ]);
            $material->update(['returned_quantity' => (float) $material->returned_quantity + $quantity, 'cost' => (float) $material->cost - $cost]);
            $order->update(['material_cost' => (float) $order->material_cost - $cost]);
            $this->post($order, $date, "إرجاع مواد من أمر إنتاج {$order->order_number}", [['role' => 'inventory', 'debit' => $cost], ['role' => 'wip', 'credit' => $cost]]);

            return $cost;
        });
    }

    // ------------------------------------------------------------------ labour and machine time

    /** @param array{work_center_id:int, minutes:float, operation_id?:?int, employee_id?:?int, quantity?:float, date?:?string, notes?:?string} $data */
    public function logTime(ProductionOrder $order, array $data): ProductionTimeLog
    {
        $minutes = round((float) $data['minutes'], 2);
        if ($minutes <= 0) {
            throw ValidationException::withMessages(['minutes' => 'الدقائق يجب أن تكون أكبر من صفر.']);
        }
        $center = WorkCenter::findOrFail($data['work_center_id']);
        $date = Carbon::parse($data['date'] ?? now());

        return DB::transaction(function () use ($order, $data, $minutes, $center, $date) {
            $this->lock($order);
            $this->assertStatus($order, ['released', 'in_progress'], 'تسجيل الوقت لأمر مُفرَج عنه أو قيد التنفيذ فقط.');
            $hours = $minutes / 60;
            $labour = round($hours * (float) $center->labour_rate_per_hour, 2);
            $overhead = round($hours * (float) $center->overhead_rate_per_hour, 2);

            $log = $order->timeLogs()->create([
                'operation_id' => $data['operation_id'] ?? null, 'work_center_id' => $center->id, 'employee_id' => $data['employee_id'] ?? null,
                'date' => $date->toDateString(), 'minutes' => $minutes, 'quantity' => $data['quantity'] ?? 0,
                'labour_cost' => $labour, 'overhead_cost' => $overhead, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);

            $order->update(['labour_cost' => (float) $order->labour_cost + $labour, 'overhead_cost' => (float) $order->overhead_cost + $overhead]);

            if (! empty($data['operation_id']) && ($op = ProductionOrderOperation::where('production_order_id', $order->id)->whereKey($data['operation_id'])->lockForUpdate()->first())) {
                $done = (float) $op->completed_quantity + (float) ($data['quantity'] ?? 0);
                $op->update([
                    'actual_minutes' => (float) $op->actual_minutes + $minutes, 'completed_quantity' => $done,
                    'labour_cost' => (float) $op->labour_cost + $labour, 'overhead_cost' => (float) $op->overhead_cost + $overhead,
                    'status' => $done >= (float) $order->quantity ? 'done' : 'in_progress',
                ]);
            }

            $lines = [['role' => 'wip', 'debit' => $labour + $overhead]];
            if ($labour > 0) {
                $lines[] = ['role' => 'applied_labour', 'credit' => $labour];
            }
            if ($overhead > 0) {
                $lines[] = ['role' => 'applied_overhead', 'credit' => $overhead];
            }
            if ($labour + $overhead > 0) {
                $this->post($order, $date, "تكلفة تشغيل ({$center->name}) لأمر إنتاج {$order->order_number}", $lines, $center->cost_center_id);
            }
            $this->started($order, $date);

            return $log;
        });
    }

    // ------------------------------------------------------------------ finished goods

    /** @param array{quantity:float, scrap_quantity?:float, scrap_abnormal?:bool, date?:?string, batch_number?:?string, serials?:array|string, notes?:?string} $data */
    public function receive(ProductionOrder $order, array $data): ProductionReceipt
    {
        $good = round((float) $data['quantity'], 4);
        $scrap = round((float) ($data['scrap_quantity'] ?? 0), 4);
        if ($good <= 0 && $scrap <= 0) {
            throw ValidationException::withMessages(['quantity' => 'أدخل كمية سليمة أو هالكاً.']);
        }
        $date = Carbon::parse($data['date'] ?? now());

        return DB::transaction(function () use ($order, $data, $good, $scrap, $date) {
            $this->lock($order);
            $this->assertStatus($order, ['released', 'in_progress'], 'استلام المنتج لأمر مُفرَج عنه أو قيد التنفيذ.');
            $this->assertCostToReceive($order, $good);
            $receipt = $order->receipts()->create([
                'date' => $date->toDateString(), 'quantity' => $good, 'scrap_quantity' => $scrap,
                'scrap_abnormal' => (bool) ($data['scrap_abnormal'] ?? false), 'status' => 'posted',
                'batch_number' => $data['batch_number'] ?? null, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            $this->started($order, $date);

            // Product under a quality plan: stock and ledger wait for the inspection.
            $plan = QcPlan::where('is_active', true)->where('applies_to', 'production')->where(fn ($q) => $q->where('product_id', $order->product_id)->orWhereNull('product_id'))->orderByRaw('product_id is null')->first();
            if ($plan && $good > 0) {
                $receipt->update(['status' => 'pending_qc']);
                QcInspection::create([
                    'inspection_number' => $this->numbers->next('qc_inspection', $date), 'qc_plan_id' => $plan->id, 'product_id' => $order->product_id,
                    'source_type' => $receipt->getMorphClass(), 'source_id' => $receipt->id, 'inspection_date' => $date->toDateString(),
                    'inspected_quantity' => $good, 'accepted_quantity' => 0, 'rejected_quantity' => 0, 'result' => 'pending', 'disposition' => 'accept',
                    'inspector_id' => auth()->id(),
                ]);

                return $receipt->refresh();
            }

            return $this->postReceipt($receipt, $good, $scrap, (bool) $receipt->scrap_abnormal, Tracking::clean($data['serials'] ?? []));
        });
    }

    /**
     * Value and book a receipt. Every good unit of the order carries the same cost: what the order is expected to
     * cost when finished (spent so far, plus the planned materials and operations still to come) over the good units
     * it will give. Normal scrap is part of making the product, so the good units absorb it; abnormal scrap is
     * costed like a unit and written off. The receipt that finishes the order takes whatever is left in WIP.
     *
     * @param  array<int, string>  $serials  of a serial-tracked product; none named: numbered after the order
     */
    public function postReceipt(ProductionReceipt $receipt, float $good, float $scrap, bool $abnormal, array $serials = []): ProductionReceipt
    {
        $order = $this->lock($receipt->order()->firstOrFail());
        $this->assertCostToReceive($order, $good);
        $date = Carbon::parse($receipt->date);
        $wip = max(0.0, $order->wipBalance());

        // Good units the order will give in all: its quantity less the normal scrap so far (this receipt's included).
        // Scrap reported on a receipt still at inspection counts already: those units are gone whatever the inspection says.
        $normalScrap = (float) $order->receipts()->whereKeyNot($receipt->id)->whereIn('status', ['posted', 'pending_qc'])->where('scrap_abnormal', false)->sum('scrap_quantity') + ($abnormal ? 0.0 : $scrap);
        $received = (float) $order->received_quantity;
        $target = max(round((float) $order->quantity - $normalScrap, 4), round($received + $good, 4));
        // Units made so far, good or written off: abnormal scrap is one of the units the order set out to make.
        $made = $received + (float) $order->receipts()->whereKeyNot($receipt->id)->where('status', 'posted')->where('scrap_abnormal', true)->sum('scrap_quantity');
        $making = $good + ($abnormal ? $scrap : 0.0);
        $unitsLeft = max($target - $made, $making);
        $costLeft = $wip + max(0.0, $this->estimateAtCompletion($order) - $order->accumulatedCost());
        $unitCost = $unitsLeft > 0 ? $costLeft / $unitsLeft : 0.0;

        $scrapCost = $abnormal && $scrap > 0 ? min($wip, round($unitCost * $scrap, 2)) : 0.0;
        $transfer = $good > 0 ? min(round($wip - $scrapCost, 2), round($unitCost * $good, 2)) : 0.0;
        $finishes = $good > 0 && $made + $making >= $target - 0.00005;
        if ($finishes) {
            $transfer = round($wip - $scrapCost, 2);
        }
        // Kept at standard: every unit, good or written off, leaves work in progress at the order's standard,
        // whatever was spent; the difference stays there and becomes the variance when the order closes.
        if ($order->atStandard()) {
            $scrapCost = $abnormal && $scrap > 0 ? round((float) $order->standard_unit_cost * $scrap, 2) : 0.0;
            $transfer = $good > 0 ? round((float) $order->standard_unit_cost * $good, 2) : 0.0;
        }

        $unit = $good > 0 ? round($transfer / $good, 4) : 0.0;
        if ($good > 0) {
            $product = Product::findOrFail($order->product_id);
            $this->stock->receive(Tracking::output($product, $order->order_number, $good, $receipt->batch_number, $serials) + [
                'product_id' => $order->product_id, 'warehouse_id' => $order->output_warehouse_id ?: $order->warehouse_id, 'quantity' => $good, 'unit_cost' => $unit,
                'total_cost' => $transfer, // the entry's amount exactly, whatever the rounding of the unit cost
                'type' => 'production_in', 'date' => $date, 'source' => $order, 'reference' => $order->order_number,
            ]);
        }

        $lines = [];
        if ($transfer > 0) {
            $lines[] = ['role' => 'inventory', 'debit' => $transfer];
        }
        if ($scrapCost > 0) {
            $lines[] = ['role' => 'scrap_loss', 'debit' => $scrapCost];
        }
        if ($transfer + $scrapCost > 0) {
            $lines[] = ['role' => 'wip', 'credit' => round($transfer + $scrapCost, 2)];
            $this->post($order, $date, "استلام منتج تام من أمر إنتاج {$order->order_number}", $lines);
        }

        $receipt->update(['quantity' => $good, 'scrap_quantity' => $scrap, 'scrap_abnormal' => $abnormal, 'unit_cost' => $unit, 'total_cost' => $transfer, 'status' => 'posted']);

        $received = $received + $good;
        $done = $received >= $target - 0.00005;
        $order->update([
            'received_quantity' => $received,
            'scrap_quantity' => (float) $order->scrap_quantity + $scrap,
            'transferred_cost' => (float) $order->transferred_cost + $transfer + $scrapCost,
            'status' => $done ? 'completed' : 'in_progress',
            'actual_end' => $done ? $date->toDateString() : null,
        ]);

        return $receipt->refresh();
    }

    // ------------------------------------------------------------------ close

    /** Close the order; the cost still in WIP becomes a production variance. */
    public function close(ProductionOrder $order, ?string $date = null): ProductionOrder
    {
        $date = Carbon::parse($date ?? now());

        return DB::transaction(function () use ($order, $date) {
            $this->lock($order);
            $this->assertStatus($order, ['in_progress', 'completed'], 'يُغلق الأمر بعد بدء تنفيذه.');
            if ($order->receipts()->where('status', 'pending_qc')->exists()) {
                throw ValidationException::withMessages(['order' => 'توجد استلامات بانتظار فحص الجودة.']);
            }
            $left = round($order->wipBalance(), 2);
            if ($left != 0.0) {
                $this->post($order, $date, "إقفال أمر إنتاج {$order->order_number} (فروقات)", $left > 0
                    ? [['role' => 'production_variance', 'debit' => $left], ['role' => 'wip', 'credit' => $left]]
                    : [['role' => 'wip', 'debit' => abs($left)], ['role' => 'production_variance', 'credit' => abs($left)]]);
            }
            $causes = [];
            if ($order->atStandard()) {
                $parts = app(StandardCostService::class)->analyse($order, $left);
                $causes = ['variance_material_price' => $parts['material_price'], 'variance_material_usage' => $parts['material_usage'], 'variance_conversion' => $parts['conversion'], 'variance_other' => $parts['other']];
            }
            $order->update($causes + ['variance' => (float) $order->variance + $left, 'status' => 'closed', 'actual_end' => $order->actual_end ?? $date->toDateString()]);

            return $order;
        });
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Must be the first thing a change does: two operators on one order go one after the other, and each decides on
     * the row as the other left it. The values come from the locking read, which sees what was committed while it
     * waited (refresh() may not, inside a transaction that already read something), onto the caller's own instance.
     *
     * @template T of ProductionOrder|ProductionOrderMaterial
     *
     * @param  T  $row
     * @return T
     */
    protected function lock(ProductionOrder|ProductionOrderMaterial $row): ProductionOrder|ProductionOrderMaterial
    {
        return $row->setRawAttributes($row->newQueryWithoutScopes()->whereKey($row->getKey())->lockForUpdate()->firstOrFail()->getAttributes(), true);
    }

    protected function started(ProductionOrder $order, Carbon $date): void
    {
        if ($order->status === 'released') {
            $order->update(['status' => 'in_progress', 'actual_start' => $order->actual_start ?? $date->toDateString()]);
        }
    }

    /**
     * What the order will have cost when finished: the materials issued plus those still planned (at today's
     * cost) and each operation at the larger of its plan and what was logged.
     */
    public function estimateAtCompletion(ProductionOrder $order): float
    {
        $materials = 0.0;
        foreach ($order->materials()->with('product:id,average_cost,purchase_price')->get() as $m) {
            // Still to be issued; what was issued and sent back is not expected again.
            $left = max(0.0, (float) $m->planned_quantity - (float) $m->issued_quantity);
            $materials += (float) $m->cost + $left * ((float) $m->product?->average_cost ?: (float) $m->product?->purchase_price);
        }
        $conversion = 0.0;
        foreach ($order->operations()->with('workCenter:id,labour_rate_per_hour,overhead_rate_per_hour')->get() as $op) {
            $planned = (float) $op->planned_minutes / 60 * ((float) $op->workCenter?->labour_rate_per_hour + (float) $op->workCenter?->overhead_rate_per_hour);
            $conversion += max((float) $op->labour_cost + (float) $op->overhead_cost, $planned);
        }

        // Time logged without naming an operation is taken as part of the planned operations, not on top of them.
        return round($materials + max($conversion, (float) $order->labour_cost + (float) $order->overhead_cost), 2);
    }

    /** Finished goods never enter stock at no cost: nothing spent on the order yet, or all of it already transferred. */
    protected function assertCostToReceive(ProductionOrder $order, float $good): void
    {
        // An order at standard always has a cost for its units.
        if ($good > 0 && ! $order->atStandard() && $order->wipBalance() <= 0) {
            throw ValidationException::withMessages(['quantity' => $order->accumulatedCost() > 0
                ? 'تكلفة الأمر حُوِّلت كلها إلى المخزون مع الكميات المستلمة. للإنتاج الإضافي أنشئ أمر إنتاج جديداً.'
                : 'لا تكلفة مسجلة على الأمر بعد. اصرف المواد أو سجّل وقت التشغيل قبل استلام المنتج.']);
        }
    }

    protected function assertStatus(ProductionOrder $order, array $allowed, string $message): void
    {
        if (! in_array($order->status, $allowed, true)) {
            throw ValidationException::withMessages(['order' => $message]);
        }
    }

    protected function post(ProductionOrder $order, Carbon $date, string $description, array $lines, ?int $costCenterId = null): void
    {
        if ($costCenterId) {
            $lines = array_map(fn ($l) => isset($l['debit']) && ($l['role'] ?? '') === 'wip' ? $l + ['cost_center_id' => $costCenterId] : $l, $lines);
        }
        $this->posting->post(['date' => $date, 'description' => $description, 'source' => $order, 'lines' => $lines]);
    }
}
