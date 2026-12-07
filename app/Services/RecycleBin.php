<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\CostCenter;
use App\Models\GoodsReceipt;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Services\Projects\ProjectService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Deleted quotations and sales / purchase orders stay in the recycle bin for
 * RETENTION_DAYS and can be restored; after that they are erased for good. Issued
 * invoices are never deletable (tax law) — they are reversed with credit notes.
 */
class RecycleBin
{
    public const RETENTION_DAYS = 90;

    /** type => [model, Arabic label, number column, permission to delete] */
    public const TYPES = [
        'quotation' => [Quotation::class, 'عرض سعر', 'quotation_number', 'sales.quotations.delete'],
        'sales_order' => [SalesOrder::class, 'أمر بيع', 'order_number', 'sales.orders.cancel'],
        'purchase_order' => [PurchaseOrder::class, 'أمر شراء', 'order_number', 'purchases.orders.cancel'],
        'project' => [Project::class, 'مشروع', 'code', 'projects.projects.delete'],
    ];

    /** Move a document to the bin, or explain why it cannot be deleted. */
    public function trash(Model $document): void
    {
        $blocker = match (true) {
            $document instanceof Quotation => $document->status === 'converted' || $document->converted_invoice_id ? 'عرض السعر تحوّل إلى فاتورة ولا يمكن حذفه.' : null,
            $document instanceof SalesOrder => $document->items()->where(fn ($q) => $q->where('delivered_quantity', '>', 0)->orWhere('invoiced_quantity', '>', 0))->exists() ? 'لا يمكن حذف أمر بيع تم التسليم أو الفوترة عليه.' : null,
            $document instanceof PurchaseOrder => ($document->items()->where('invoiced_quantity', '>', 0)->exists() || GoodsReceipt::where('purchase_order_id', $document->id)->where('status', '!=', 'cancelled')->exists()) ? 'لا يمكن حذف أمر شراء تم الاستلام أو الفوترة عليه.' : null,
            $document instanceof Project => app(ProjectService::class)->deletionBlocker($document),
            default => 'نوع مستند غير مدعوم.',
        };

        if ($blocker) {
            throw ValidationException::withMessages(['document' => $blocker]);
        }

        $document->delete();
        // A deleted project's cost centre is not offered on new entries while it waits in the bin.
        if ($document instanceof Project && $document->cost_center_id) {
            CostCenter::whereKey($document->cost_center_id)->update(['is_active' => false]);
        }
    }

    public function restore(Model $document): void
    {
        $document->restore();
        if ($document instanceof Project && $document->cost_center_id) {
            CostCenter::whereKey($document->cost_center_id)->update(['is_active' => true]);
        }
    }

    /** Erase a binned document for good, with what hangs on it. */
    public function erase(Model $document): void
    {
        if (! $document instanceof Project) {
            $document->items()->delete();
            $document->forceDelete();

            return;
        }
        $files = Attachment::where('attachable_type', Project::class)->where('attachable_id', $document->id)->get();
        $costCenter = $document->cost_center_id;
        $document->forceDelete();   // BOQ, programme, budgets, drafts and reports go with it (cascade)
        foreach ($files as $file) {
            Storage::disk('local')->delete($file->path);
            $file->delete();
        }
        // Its cost centre goes too, unless an entry was posted on it meanwhile.
        if ($costCenter && ! DB::table('journal_entry_lines')->where('cost_center_id', $costCenter)->exists()) {
            try {
                CostCenter::whereKey($costCenter)->delete();
            } catch (\Throwable) {
                // still referenced somewhere: it stays, inactive
            }
        }
    }

    /** Erase documents deleted more than the retention period ago (current tenant). */
    public function purgeExpired(): int
    {
        $count = 0;
        foreach (self::TYPES as [$model]) {
            $model::onlyTrashed()->where('deleted_at', '<', now()->subDays(self::RETENTION_DAYS))->each(function ($document) use (&$count) {
                $this->erase($document);
                $count++;
            });
        }

        return $count;
    }
}
