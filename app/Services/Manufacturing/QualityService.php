<?php

namespace App\Services\Manufacturing;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\ProductBatch;
use App\Models\ProductionOrder;
use App\Models\ProductionReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\WorkCenter;
use App\Services\Accounting\DocumentPoster;
use App\Services\Accounting\PostingService;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockService;
use App\Services\Purchases\PurchaseCycleService;
use App\Services\Saas\PlanGuard;
use App\Services\TenantManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quality control: inspections against a plan's checks.
 *
 * An inspection of a production receipt decides what reaches stock: accepted units are received at their share
 * of the order's cost, scrapped units are written off, and units sent back for rework stay in work in progress,
 * with an operation added to the order for the time the rework takes.
 *
 * An inspection of a purchase receipt line is opened when the goods are received (they are in stock already):
 * what it rejects goes back to the supplier, out of stock and off the "received not invoiced" account, and the
 * purchase order line is open again for the replacement.
 */
class QualityService
{
    public function __construct(protected ProductionService $production) {}

    /**
     * Pass / fail of every check of a plan for the values measured.
     *
     * @param  array<int, array{name:string, type:string, min?:?float, max?:?float}>  $checks
     * @param  array<int, mixed>  $values  keyed like $checks
     * @return array<int, array{name:string, value:mixed, passed:bool}>
     */
    public function evaluate(array $checks, array $values): array
    {
        $out = [];
        foreach ($checks as $i => $check) {
            $value = $values[$i] ?? null;
            if (($check['type'] ?? 'passfail') === 'numeric') {
                $n = is_numeric($value) ? (float) $value : null;
                $passed = $n !== null
                    && (! isset($check['min']) || $check['min'] === '' || $n >= (float) $check['min'])
                    && (! isset($check['max']) || $check['max'] === '' || $n <= (float) $check['max']);
            } else {
                $passed = in_array($value, [true, 1, '1', 'pass', 'yes'], true);
            }
            $out[] = ['name' => $check['name'] ?? '', 'value' => $value, 'passed' => $passed];
        }

        return $out;
    }

    /** production, purchase, or null for an inspection opened by hand (a record only). */
    public function kind(QcInspection $inspection): ?string
    {
        return match ($inspection->source_type) {
            (new ProductionReceipt)->getMorphClass() => 'production',
            (new GoodsReceiptItem)->getMorphClass() => 'purchase',
            default => null,
        };
    }

    /**
     * Goods just received: every line whose item is under a purchase quality plan gets an inspection.
     *
     * @return int inspections opened
     */
    public function openForReceipt(GoodsReceipt $receipt): int
    {
        $company = app(TenantManager::class)->getCompany();
        if (! $company || ! app(PlanGuard::class)->hasModule($company, 'manufacturing')) {
            return 0;
        }
        $plans = QcPlan::where('is_active', true)->where('applies_to', 'purchase')->orderByRaw('product_id is null')->orderBy('id')->get(['id', 'product_id']);
        if ($plans->isEmpty()) {
            return 0;
        }
        $opened = 0;
        $date = Carbon::parse($receipt->receipt_date);
        foreach ($receipt->items()->whereNotNull('product_id')->get() as $item) {
            // The item's own plan first, else the plan for every item.
            $plan = $plans->firstWhere('product_id', $item->product_id) ?? $plans->firstWhere('product_id', null);
            if (! $plan) {
                continue;
            }
            QcInspection::create([
                'inspection_number' => app(DocumentNumberService::class)->next('qc_inspection', $date), 'qc_plan_id' => $plan->id, 'product_id' => $item->product_id,
                'branch_id' => $receipt->branch_id, 'source_type' => $item->getMorphClass(), 'source_id' => $item->id, 'inspection_date' => $date->toDateString(),
                'inspected_quantity' => $item->quantity, 'accepted_quantity' => 0, 'rejected_quantity' => 0, 'rework_quantity' => 0, 'result' => 'pending', 'disposition' => 'accept',
                'inspector_id' => auth()->id(),
            ]);
            $opened++;
        }

        return $opened;
    }

    /**
     * @param array{accepted:float, rejected:float, rework?:float, disposition?:?string, results?:?array, notes?:?string,
     *     rework_work_center_id?:?int, rework_minutes?:?float, serials?:array} $data
     */
    public function complete(QcInspection $inspection, array $data): QcInspection
    {
        $accepted = round((float) $data['accepted'], 4);
        $rejected = round((float) $data['rejected'], 4);
        $rework = round((float) ($data['rework'] ?? 0), 4);
        if (abs($accepted + $rejected + $rework - (float) $inspection->inspected_quantity) > 0.0001) {
            throw ValidationException::withMessages(['accepted' => 'المقبول + المرفوض + إعادة التشغيل يجب أن يساوي الكمية المفحوصة.']);
        }
        // A check that failed says something is wrong with the lot: it is not accepted whole.
        $failed = collect($data['results'] ?? [])->where('passed', false)->pluck('name')->filter()->implode('، ');
        if ($failed !== '' && $accepted > 0 && $rejected + $rework <= 0) {
            throw ValidationException::withMessages(['accepted' => "فحوص لم تجتز الحدود ({$failed}): لا تُقبل الكمية كاملة. ارفض الكمية المخالفة أو أعدها للتشغيل."]);
        }

        // What can be done with the rejects depends on where the goods came from.
        $kind = $this->kind($inspection);
        $disposition = $rejected > 0 ? ($data['disposition'] ?? null) : null;
        if (in_array($disposition, [null, '', 'accept'], true)) {
            $disposition = $rejected > 0 ? ($kind === 'purchase' ? 'return' : 'scrap') : ($rework > 0 ? 'rework' : 'accept');
        }
        if ($kind === 'production' && $disposition === 'return') {
            throw ValidationException::withMessages(['disposition' => 'الإرجاع للمورد يخص فحص المشتريات؛ مرفوض الإنتاج يُعدم أو يُعاد تشغيله.']);
        }
        if ($kind === 'purchase' && ($rework > 0 || in_array($disposition, ['scrap', 'rework'], true))) {
            throw ValidationException::withMessages(['disposition' => 'مرفوض المشتريات يُرجع للمورد. لإتلافه لديك اقبله ثم سجّل تسوية مخزون.']);
        }

        return DB::transaction(function () use ($inspection, $data, $accepted, $rejected, $rework, $disposition) {
            // Decided on the row as it is now: a second click finds the inspection completed.
            $inspection = QcInspection::whereKey($inspection->id)->lockForUpdate()->firstOrFail();
            if ($inspection->result !== 'pending') {
                throw ValidationException::withMessages(['inspection' => 'اكتمل هذا الفحص من قبل.']);
            }
            $inspection->update([
                'accepted_quantity' => $accepted, 'rejected_quantity' => $rejected, 'rework_quantity' => $rework,
                'result' => $accepted <= 0 ? 'fail' : (($rejected + $rework) > 0 ? 'partial' : 'pass'),
                'disposition' => $disposition, 'results' => $data['results'] ?? null, 'notes' => $data['notes'] ?? null, 'inspector_id' => auth()->id(),
            ]);

            $source = $inspection->source;
            if ($source instanceof ProductionReceipt && $source->status === 'pending_qc') {
                $scrap = $disposition === 'scrap' ? $rejected : 0.0;
                // What the inspection scraps is abnormal and is written off on a line of its own, costed before
                // the accepted units are; the scrap the operator reported keeps the kind he gave it.
                if ($scrap > 0) {
                    $loss = $source->order->receipts()->create([
                        'date' => $source->date, 'quantity' => 0, 'scrap_quantity' => $scrap, 'scrap_abnormal' => true, 'status' => 'posted',
                        'notes' => 'هالك فحص الجودة '.$inspection->inspection_number, 'created_by' => auth()->id(),
                    ]);
                    $this->production->postReceipt($loss, 0.0, $scrap, true);
                }
                if ($accepted <= 0 && (float) $source->scrap_quantity <= 0) {
                    $source->update(['status' => 'rejected', 'quantity' => 0]);
                } else {
                    $this->production->postReceipt($source, $accepted, (float) $source->scrap_quantity, (bool) $source->scrap_abnormal);
                }
                // Units to rework stay in work in progress; the order gets an operation for the time they take.
                $toRework = $rework + ($disposition === 'rework' ? $rejected : 0.0);
                if ($toRework > 0 && ! empty($data['rework_work_center_id'])) {
                    $inspection->update(['rework_operation_id' => $this->reworkOperation($source->order, $inspection, (int) $data['rework_work_center_id'], (float) ($data['rework_minutes'] ?? 0))]);
                }
            } elseif ($source instanceof GoodsReceiptItem && $rejected > 0) {
                $inspection->update(['return_value' => $this->returnToSupplier($inspection, $source, $rejected, array_values(array_filter(array_map('trim', (array) ($data['serials'] ?? [])))))]);
            }

            return $inspection->refresh();
        });
    }

    /** An extra operation on the order: the time logged on it is costed like any other. */
    protected function reworkOperation(ProductionOrder $order, QcInspection $inspection, int $workCenterId, float $minutes): int
    {
        $centre = WorkCenter::findOrFail($workCenterId);
        if (in_array($order->status, ['completed', 'closed', 'cancelled'], true)) {
            throw ValidationException::withMessages(['rework_work_center_id' => 'أمر الإنتاج مغلق: لا تُضاف له عملية إعادة تشغيل.']);
        }

        return $order->operations()->create([
            'seq' => (int) $order->operations()->max('seq') + 10, 'name' => 'إعادة تشغيل — فحص '.$inspection->inspection_number,
            'work_center_id' => $centre->id, 'planned_minutes' => round(max(0.0, $minutes), 2), 'planned_date' => now()->toDateString(), 'status' => 'pending',
        ])->id;
    }

    /**
     * Rejected goods go back: out of stock, off "received not invoiced", and open again on the purchase order.
     *
     * @param  array<int, string>  $serials  the units sent back, for a serial-tracked item
     * @return float the value taken off the supplier's receipt
     */
    protected function returnToSupplier(QcInspection $inspection, GoodsReceiptItem $item, float $quantity, array $serials): float
    {
        $item = GoodsReceiptItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
        $receipt = GoodsReceipt::whereKey($item->goods_receipt_id)->lockForUpdate()->firstOrFail();
        if ($receipt->status !== 'received') {
            throw ValidationException::withMessages(['rejected' => 'إذن الاستلام ملغى: لا شيء يُرجع.']);
        }
        $open = round((float) $item->quantity - (float) $item->invoiced_quantity - (float) $item->returned_quantity, 4);
        if ($quantity > $open + 0.0001) {
            throw ValidationException::withMessages(['rejected' => "صدرت فاتورة المورد على هذا الاستلام (غير المفوتر {$open}): اقبل الكمية هنا ثم أصدر مرتجع مشتريات من الفاتورة."]);
        }
        $base = round($quantity * (float) ($item->unit_factor ?: 1), 4);
        $own = array_map('strval', (array) ($item->serials ?? []));
        if ($own) {
            if (count($serials) != $base || array_diff($serials, $own)) {
                throw ValidationException::withMessages(['serials' => 'حدد الأرقام التسلسلية المرفوضة من أرقام هذا الاستلام، بعدد الكمية المرفوضة.']);
            }
        } else {
            $serials = [];
        }

        $released = app(StockService::class)->issue([
            'product_id' => $item->product_id, 'warehouse_id' => $receipt->warehouse_id, 'quantity' => $base,
            'batch_id' => $item->batch_number ? ProductBatch::where('product_id', $item->product_id)->where('warehouse_id', $receipt->warehouse_id)->where('batch_number', $item->batch_number)->value('id') : null,
            'serials' => $serials, 'type' => 'purchase_return', 'date' => now()->toDateString(), 'source' => $inspection,
            'reference' => $inspection->inspection_number, 'notes' => 'مرفوض فحص الجودة من '.$receipt->receipt_number,
        ]);
        $value = round((float) $item->unit_cost * $quantity, 2);
        if ($value > 0) {
            app(PostingService::class)->post([
                'date' => now(), 'reference' => $inspection->inspection_number, 'source' => $inspection,
                'description' => "إرجاع مرفوض فحص الجودة {$inspection->inspection_number} من إذن الاستلام {$receipt->receipt_number}",
                'lines' => [
                    ['role' => 'grni', 'debit' => $value, 'party_type' => $receipt->supplier_id ? 'supplier' : null, 'party_id' => $receipt->supplier_id],
                    ['role' => 'inventory', 'credit' => $value],
                ],
            ]);
        }
        // Stock left at its present cost, the receipt is undone at the cost it came in at.
        app(DocumentPoster::class)->stockAdjustment($inspection, $value - $released, now(), 'فرق تكلفة إرجاع مرفوض الفحص '.$inspection->inspection_number);

        $item->increment('returned_quantity', $quantity);
        if ($own) {
            $item->update(['serials' => array_values(array_diff($own, $serials))]);
        }
        if ($item->purchase_order_item_id) {
            PurchaseOrderItem::whereKey($item->purchase_order_item_id)->decrement('received_quantity', $quantity);
            if ($order = PurchaseOrder::find($receipt->purchase_order_id)) {
                app(PurchaseCycleService::class)->refreshOrderStatus($order);
            }
        }

        return $value;
    }
}
