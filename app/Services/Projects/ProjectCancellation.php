<?php

namespace App\Services\Projects;

use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\ProgressBilling;
use App\Models\Project;
use App\Models\ProjectAdvance;
use App\Models\ProjectBoqItem;
use App\Models\ProjectCost;
use App\Models\ProjectFinanceEvent;
use App\Models\PurchaseInvoice;
use App\Models\Subcontract;
use App\Models\SubcontractCertificate;
use App\Models\Supplier;
use App\Services\Accounting\PostingService;
use App\Services\Documents\DocumentNumberService;
use App\Services\Sales\InvoiceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Undoing what the contracting module posted. Each cancellation reverses the document's own entry (in its period when
 * that is still open, otherwise today) and puts back the counters it moved: billed quantities, advance recovered,
 * retention held, the party's balance. Nothing is deleted: the document stays, marked cancelled, with the reason.
 *
 * A progress billing and a client advance carry a tax invoice, so they are cancelled with a credit note for the whole
 * invoice (the document the tax authority expects); the note has no entry of its own, the reversal is its entry.
 */
class ProjectCancellation
{
    public function __construct(
        protected PostingService $posting,
        protected DocumentNumberService $numbers,
        protected InvoiceService $invoices,
    ) {}

    /** The last approved billing of a project, not yet collected. */
    public function billing(ProgressBilling $billing, string $reason): CreditNote
    {
        return DB::transaction(function () use ($billing, $reason) {
            $billing = ProgressBilling::with('items')->whereKey($billing->id)->lockForUpdate()->firstOrFail();
            if ($billing->status !== 'approved') {
                $this->refuse('billing', 'المستخلص ليس معتمدًا.');
            }
            $project = Project::whereKey($billing->project_id)->lockForUpdate()->firstOrFail();
            if (ProgressBilling::where('project_id', $project->id)->where('status', 'approved')->where('sequence', '>', $billing->sequence)->exists()) {
                $this->refuse('billing', 'بعد هذا المستخلص مستخلصات معتمدة؛ ألغِ الأحدث أولاً.');
            }
            if (ProgressBilling::where('project_id', $project->id)->where('status', 'draft')->exists()) {
                $this->refuse('billing', 'للمشروع مستخلص مسودة مبني على هذا المستخلص؛ احذف المسودة أولاً.');
            }
            $invoice = Invoice::whereKey($billing->invoice_id)->lockForUpdate()->firstOrFail();
            $this->assertUntouched($invoice, 'billing');

            $retention = (float) $billing->retention;
            if ((float) $billing->retention_released > 0.004 || (float) $project->retention_held - $retention < (float) $project->retention_released - 0.005) {
                $this->refuse('billing', 'أُفرج عن محتجزات هذا المستخلص؛ ألغِ الإفراج أولاً.');
            }

            $today = now()->toDateString();
            $this->reverseEntries($billing, "إلغاء المستخلص {$billing->number}: {$reason}", $today);

            foreach ($billing->items as $item) {
                ProjectBoqItem::whereKey($item->boq_item_id)->decrement('billed_quantity', (float) $item->current_quantity);
            }
            $project->update([
                'advance_recovered' => round((float) $project->advance_recovered - (float) $billing->advance_recovery, 2),
                'retention_held' => round((float) $project->retention_held - $retention, 2),
            ] + ($billing->is_final ? ['handover_date' => null] : []));
            // What the customer still owed on it (the invoice less the retention held back).
            Customer::whereKey($invoice->customer_id)->decrement('current_balance', round((float) $invoice->remaining_amount * (float) ($invoice->exchange_rate ?: 1), 2));

            $note = $this->creditInvoice($invoice, $today, "إلغاء المستخلص {$billing->number}: {$reason}", 'approved');
            $invoice->update(['remaining_amount' => 0, 'payment_status' => 'paid']);
            $billing->update(['status' => 'cancelled', 'credit_note_id' => $note->id, 'cancelled_at' => now(), 'cancelled_by' => auth()->id(), 'cancel_reason' => $reason]);

            return $note;
        });
    }

    /** A client advance none of which was recovered yet: the money goes back, the invoice is credited. */
    public function advance(ProjectAdvance $advance, string $reason): CreditNote
    {
        return DB::transaction(function () use ($advance, $reason) {
            $advance = ProjectAdvance::whereKey($advance->id)->lockForUpdate()->firstOrFail();
            if ($advance->status !== 'posted') {
                $this->refuse('advance', 'الدفعة المقدمة ملغاة مسبقاً.');
            }
            $project = Project::whereKey($advance->project_id)->lockForUpdate()->firstOrFail();
            $open = round((float) $project->advance_received - (float) $project->advance_recovered, 2);
            if ((float) $advance->amount > $open + 0.005) {
                $this->refuse('advance', 'استُرد جزء من الدفعة المقدمة في المستخلصات؛ المتاح للإلغاء '.number_format(max(0, $open), 2).'.');
            }
            $invoice = Invoice::whereKey($advance->invoice_id)->lockForUpdate()->firstOrFail();
            if (CreditNote::where('invoice_id', $invoice->id)->whereIn('status', ['approved', 'refunded'])->exists()) {
                $this->refuse('advance', 'على فاتورة الدفعة إشعار دائن.');
            }

            $today = now()->toDateString();
            $this->reverseEntries($invoice, "إلغاء الدفعة المقدمة لمشروع {$project->code}: {$reason}", $today);
            $note = $this->creditInvoice($invoice, $today, "إلغاء دفعة مقدمة - مشروع {$project->code}: {$reason}", 'refunded');

            $project->update(['advance_received' => round((float) $project->advance_received - (float) $advance->amount, 2)]);
            $advance->update(['status' => 'cancelled', 'credit_note_id' => $note->id, 'cancelled_at' => now(), 'cancel_reason' => $reason]);

            return $note;
        });
    }

    /** The last certificate of a subcontract. */
    public function certificate(SubcontractCertificate $certificate, string $reason): void
    {
        DB::transaction(function () use ($certificate, $reason) {
            $certificate = SubcontractCertificate::whereKey($certificate->id)->lockForUpdate()->firstOrFail();
            if ($certificate->status !== 'approved') {
                $this->refuse('certificate', $certificate->status === 'draft' ? 'المستخلص مسودة لم تُرحَّل؛ احذفها بدل إلغائها.' : 'مستخلص الباطن ملغى مسبقاً.');
            }
            $subcontract = Subcontract::whereKey($certificate->subcontract_id)->lockForUpdate()->firstOrFail();
            if (SubcontractCertificate::where('subcontract_id', $subcontract->id)->where('status', 'approved')->where('id', '>', $certificate->id)->exists()) {
                $this->refuse('certificate', 'بعد هذا المستخلص مستخلصات أحدث للمقاول؛ ألغِ الأحدث أولاً.');
            }
            $retention = (float) $certificate->retention;
            if ((float) $certificate->retention_released > 0.004 || (float) $subcontract->retention_held - $retention < (float) $subcontract->retention_released - 0.005) {
                $this->refuse('certificate', 'أُفرج عن محتجزات هذا المستخلص؛ ألغِ الإفراج أولاً.');
            }

            $this->dropBill($certificate, 'certificate');
            $date = $this->reverseEntries($certificate, "إلغاء مستخلص الباطن {$certificate->number}: {$reason}");
            Supplier::whereKey($subcontract->supplier_id)->decrement('current_balance', (float) $certificate->net_payable);
            $subcontract->update([
                'certified_to_date' => round((float) $subcontract->certified_to_date - (float) $certificate->current_value, 2),
                'advance_recovered' => round((float) $subcontract->advance_recovered - (float) $certificate->advance_recovery, 2),
                'retention_held' => round((float) $subcontract->retention_held - $retention, 2),
            ]);
            // Its cost line on the project goes with it (the certificate itself keeps the trace).
            ProjectCost::where('project_id', $subcontract->project_id)->where('source', 'subcontract')->where('reference', $certificate->number)->get()->each->delete();
            $certificate->update(['status' => 'cancelled', 'cancelled_on' => $date, 'cancel_reason' => $reason]);
        });
    }

    /** A direct cost (labour, equipment, other). Materials go back by a return, allocations and equipment by their own screens. */
    public function cost(ProjectCost $cost, string $reason): void
    {
        DB::transaction(function () use ($cost, $reason) {
            $cost = ProjectCost::whereKey($cost->id)->lockForUpdate()->firstOrFail();
            if ($cost->source !== 'direct') {
                $this->refuse('cost', 'تُلغى من هنا التكاليف المباشرة فقط؛ المواد تُرجَع، والباطن والتوزيع والمعدات تُلغى من مستنداتها.');
            }
            if ($cost->cancelled_on) {
                $this->refuse('cost', 'التكلفة ملغاة مسبقاً.');
            }
            if (Project::whereKey($cost->project_id)->value('status') === 'closed') {
                $this->refuse('cost', 'المشروع مغلق؛ أعد فتحه أولاً.');
            }

            $this->dropBill($cost, 'cost');
            $date = $this->reverseEntries($cost, "إلغاء تكلفة مشروع: {$cost->description} — {$reason}");
            if ($cost->paid_from === 'payables' && $cost->supplier_id) {
                Supplier::whereKey($cost->supplier_id)->decrement('current_balance', round((float) $cost->amount + (float) $cost->vat_amount, 2));
            }
            $cost->update(['cancelled_on' => $date, 'cancel_reason' => $reason]);
        });
    }

    /** A retention release (client or subcontractor) or a subcontractor advance. */
    public function event(ProjectFinanceEvent $event, string $reason): void
    {
        DB::transaction(function () use ($event, $reason) {
            $event = ProjectFinanceEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($event->status !== 'posted') {
                $this->refuse('event', 'الحركة ملغاة مسبقاً.');
            }
            $amount = (float) $event->amount;

            // What the release added to the customer's balance, at the rates of the billings it was held from.
            $inBase = $amount;
            if ($event->kind === 'retention_release' && $event->allocations) {
                $rates = ProgressBilling::whereIn('id', array_column($event->allocations, 0))->pluck('exchange_rate', 'id');
                $inBase = round(array_sum(array_map(fn ($a) => (float) $a[1] * (float) ($rates[$a[0]] ?? 1 ?: 1), $event->allocations)), 2);
            }
            $this->takeBackRelease($event);
            if ($event->kind === 'retention_release') {
                $project = Project::whereKey($event->project_id)->lockForUpdate()->firstOrFail();
                Customer::whereKey($project->customer_id)->decrement('current_balance', $inBase);
                $project->update(['retention_released' => round((float) $project->retention_released - $amount, 2)]);
            } else {
                $subcontract = Subcontract::whereKey($event->subcontract_id)->lockForUpdate()->firstOrFail();
                if ($event->kind === 'sub_retention_release') {
                    Supplier::whereKey($subcontract->supplier_id)->decrement('current_balance', $amount);
                    $subcontract->update(['retention_released' => round((float) $subcontract->retention_released - $amount, 2)]);
                } else {
                    if ((float) $subcontract->advance_paid - $amount < (float) $subcontract->advance_recovered - 0.005) {
                        $this->refuse('event', 'استُرد جزء من هذه الدفعة في مستخلصات المقاول؛ ألغِ المستخلصات أولاً.');
                    }
                    $subcontract->update(['advance_paid' => round((float) $subcontract->advance_paid - $amount, 2)]);
                }
            }

            if ($entry = $event->journal_entry_id ? JournalEntry::withoutGlobalScopes()->find($event->journal_entry_id) : null) {
                $this->posting->reverse($entry, null, "إلغاء: {$entry->description} — {$reason}");
            }
            $event->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason]);
        });
    }

    /**
     * The supplier bill of a certificate or a cost on credit goes with it — unless something was paid on it.
     * (The VAT return then reads the cancelled document itself: in on its date, out on the day of the reversal.)
     */
    protected function dropBill(Model $document, string $key): void
    {
        $bill = $document->purchase_invoice_id ? PurchaseInvoice::whereKey($document->purchase_invoice_id)->lockForUpdate()->first() : null;
        if (! $bill) {
            return;
        }
        if ((float) $bill->paid_amount > 0.004 || DB::table('supplier_payments')->where('purchase_invoice_id', $bill->id)->where('status', '!=', 'cancelled')->exists()
            || DB::table('supplier_payment_allocations')->where('purchase_invoice_id', $bill->id)->exists()) {
            $this->refuse($key, "سُدِّد من فاتورة المورد {$bill->invoice_number}؛ ألغِ سند الصرف أولاً.");
        }
        $document->update(['purchase_invoice_id' => null]);
        $bill->items()->delete();
        $bill->delete();
    }

    /** A cancelled release leaves the bills / invoices it was put on, which must still be unpaid for that much. */
    protected function takeBackRelease(ProjectFinanceEvent $event): void
    {
        foreach ($event->allocations ?? [] as [$id, $share]) {
            $share = (float) $share;
            if ($event->kind === 'retention_release') {
                $document = ProgressBilling::whereKey($id)->lockForUpdate()->first();
                $bill = $document ? Invoice::whereKey($document->invoice_id)->lockForUpdate()->first() : null;
            } elseif ($event->kind === 'sub_retention_release') {
                $document = SubcontractCertificate::whereKey($id)->lockForUpdate()->first();
                $bill = $document && $document->purchase_invoice_id ? PurchaseInvoice::whereKey($document->purchase_invoice_id)->lockForUpdate()->first() : null;
            } else {
                return;
            }
            if (! $document || ! $bill) {
                continue;
            }
            if ((float) $bill->remaining_amount < $share - 0.005) {
                $this->refuse('event', "سُدِّد من المحتجزات المفرج عنها على الفاتورة {$bill->invoice_number}؛ ألغِ السند أولاً.");
            }
            $remaining = round((float) $bill->remaining_amount - $share, 2);
            $bill->update(['remaining_amount' => $remaining, 'payment_status' => $remaining <= 0.004 ? 'paid' : ((float) $bill->paid_amount > 0.004 ? 'partially_paid' : 'unpaid')]);
            $document->update(['retention_released' => round((float) $document->retention_released - $share, 2)]);
        }
    }

    /** A collected or already credited invoice is not cancelled from under its receipts. */
    protected function assertUntouched(Invoice $invoice, string $key): void
    {
        if ((float) $invoice->paid_amount > 0.004) {
            $this->refuse($key, 'حُصِّل من فاتورة المستخلص '.number_format((float) $invoice->paid_amount, 2).'؛ ألغِ سند القبض أولاً.');
        }
        if (CreditNote::where('invoice_id', $invoice->id)->whereIn('status', ['approved', 'refunded'])->exists()) {
            $this->refuse($key, 'على فاتورة المستخلص إشعار دائن؛ لا تُلغى بعده.');
        }
    }

    /**
     * Reverse the posted entries of a document. With no date each goes to its own period when that is open, else today.
     *
     * @return string the date the (last) reversal was booked on
     */
    protected function reverseEntries(Model $source, string $description, ?string $date = null): string
    {
        $booked = $date ?? now()->toDateString();
        JournalEntry::withoutGlobalScopes()->where('company_id', $source->getAttribute('company_id'))
            ->where('source_type', $source->getMorphClass())->where('source_id', $source->getKey())
            ->where('status', JournalEntry::STATUS_POSTED)->whereNull('reversal_of_id')->orderBy('id')->get()
            ->each(function (JournalEntry $entry) use ($description, $date, &$booked) {
                $booked = Carbon::parse($this->posting->reverse($entry, $date, $description)->date)->toDateString();
            });

        return $booked;
    }

    /** A credit note for the whole invoice, line by line. It posts nothing: the reversal above is its entry. */
    protected function creditInvoice(Invoice $invoice, string $date, string $reason, string $status): CreditNote
    {
        $invoice->loadMissing('items');
        $note = CreditNote::create([
            'branch_id' => $invoice->branch_id,
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'credit_note_number' => $this->numbers->next('credit_note', Carbon::parse($date)),
            'credit_note_date' => $date,
            'subtotal' => (float) $invoice->subtotal,
            'tax_amount' => (float) $invoice->tax_amount,
            'total' => (float) $invoice->total,
            'reason' => mb_substr($reason, 0, 250),
            'status' => $status,
            'refund_method' => $status === 'refunded' ? ($invoice->payment_method ?: 'bank_transfer') : 'credit',
            'bank_account_id' => $status === 'refunded' ? $invoice->bank_account_id : null,
            'kind' => 'amount',
            'zatca_uuid' => (string) Str::uuid(),
            'currency_code' => $invoice->currency_code,
            'exchange_rate' => $invoice->exchange_rate ?: 1,
        ]);
        foreach ($invoice->items as $item) {
            $note->items()->create([
                'invoice_item_id' => $item->id,
                'item_name' => $item->item_name,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->quantity > 0 ? round((float) $item->subtotal / (float) $item->quantity, 4) : (float) $item->unit_price,
                'tax_rate' => (float) $item->tax_rate,
                'tax_amount' => (float) $item->tax_amount,
                'total' => round((float) $item->subtotal + (float) $item->tax_amount, 2),
                'return_to_stock' => false,
                'vat_category' => $item->vat_category,
                'vat_exemption_code' => $item->vat_exemption_code,
            ]);
        }
        $this->invoices->stampCreditNote($note);

        return $note;
    }

    protected function refuse(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
