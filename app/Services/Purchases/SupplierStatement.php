<?php

namespace App\Services\Purchases;

use App\Models\JournalEntryLine;
use App\Models\LandedCost;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Models\SupplierPaymentAllocation;
use App\Services\Accounting\ExchangeRates;
use App\Services\Accounting\PartyAccounts;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Supplier account statement with a running balance (what we owe him). Credits: purchase invoices, manual
 * entries crediting his account. Debits: payments, purchase returns settled on account, manual entries debiting it.
 */
class SupplierStatement
{
    /** @return array{transactions: Collection, opening: float, closing: float} */
    public function build(Supplier $supplier, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $supplier->load([
            'purchaseInvoices' => fn ($q) => $q->orderBy('invoice_date'),
            'payments' => fn ($q) => $q->where('status', '!=', 'cancelled')->orderBy('payment_date'),
        ]);

        $rows = collect();
        $day = fn ($date, $fallback = null) => ($date ?? $fallback ?? now())->format('Y-m-d');
        $base = fn ($doc, $amount) => ExchangeRates::toBase((float) $amount, $doc->exchange_rate);
        $note = fn ($doc, $amount, $text) => $doc->currency_code ? $text.' ('.number_format((float) $amount, 2).' '.$doc->currency_code.')' : $text;

        // What vouchers paid on each bill: their allocations, plus vouchers tied to one bill without allocation rows.
        $allocated = SupplierPaymentAllocation::whereIn('supplier_payment_id', $supplier->payments->pluck('id'))->get(['supplier_payment_id', 'purchase_invoice_id', 'amount']);
        $withAllocations = $allocated->pluck('supplier_payment_id')->unique();
        $paidByVouchers = fn ($invoiceId) => (float) $allocated->where('purchase_invoice_id', $invoiceId)->sum('amount')
            + (float) $supplier->payments->where('purchase_invoice_id', $invoiceId)->whereNotIn('id', $withAllocations)->sum('amount');
        $invoiceRates = $supplier->purchaseInvoices->pluck('exchange_rate', 'id');

        foreach ($supplier->purchaseInvoices as $inv) {
            // Paid when the bill was entered with no voucher of its own (a bill made from receipts): it never was owed.
            $immediate = max(0, round((float) $inv->paid_amount - $paidByVouchers($inv->id), 2));
            if ($immediate > 0) {
                $rows->push($this->row($day($inv->invoice_date, $inv->created_at), 2, 'payment', 'سداد فوري للفاتورة', 'سداد '.$inv->invoice_number, $base($inv, $immediate), 0, 'سداد عند تسجيل الفاتورة'));
            }
            $rows->push($this->row($day($inv->invoice_date, $inv->created_at), 1, 'invoice', 'فاتورة مشتريات', (string) $inv->invoice_number, 0, $base($inv, $inv->total), $note($inv, $inv->total, $inv->supplier_invoice_number ? 'فاتورة المورد '.$inv->supplier_invoice_number : 'فاتورة مشتريات')));
        }
        foreach ($supplier->payments as $pmt) {
            $rows->push($this->row($day($pmt->payment_date, $pmt->created_at), 2, 'payment', 'سند صرف', (string) ($pmt->payment_number ?: "PAY-{$pmt->id}"), $base($pmt, $pmt->amount), 0, $note($pmt, $pmt->amount, $pmt->notes ?: 'سند صرف')));

            // Realised exchange difference on what the voucher settled (booked at the bill's rate, paid at the voucher's).
            if ($pmt->currency_code) {
                $difference = round($allocated->where('supplier_payment_id', $pmt->id)
                    ->sum(fn ($a) => ExchangeRates::toBase((float) $a->amount, $invoiceRates[$a->purchase_invoice_id] ?? 1) - ExchangeRates::toBase((float) $a->amount, $pmt->exchange_rate)), 2);
                if ($difference != 0.0) {
                    $rows->push($this->row($day($pmt->payment_date, $pmt->created_at), 3, 'fx', 'فرق عملة', (string) $pmt->payment_number, max($difference, 0), max(-$difference, 0), $difference > 0 ? 'أرباح فروق عملة' : 'خسائر فروق عملة'));
                }
            }
        }
        // A return carries no rate of its own: it is valued at its bill's, as its entry and the balance are.
        PurchaseReturn::where('supplier_id', $supplier->id)->whereNotIn('status', ['draft', 'cancelled'])->where(fn ($q) => $q->whereNull('settlement')->orWhere('settlement', 'credit'))->get()
            ->each(fn ($r) => $rows->push($this->row($day($r->return_date, $r->created_at), 3, 'return', 'مرتجع مشتريات', (string) $r->return_number,
                ExchangeRates::toBase((float) ($r->total ?? ((float) $r->subtotal + (float) $r->tax_amount)), $invoiceRates[$r->purchase_invoice_id] ?? 1), 0, $r->reason ?: 'مرتجع مشتريات')));

        // Subcontractor certificates: his bill above is the whole work; the advance recovered and the retention held
        // are not owed on his account now, and retention comes back onto it when released.
        DB::table('subcontract_certificates as c')->join('subcontracts as s', 's.id', '=', 'c.subcontract_id')->where('s.supplier_id', $supplier->id)
            ->where('c.status', 'approved')->whereNotNull('c.purchase_invoice_id')->get(['c.number', 'c.date', 'c.advance_recovery', 'c.retention', 'c.deductions'])
            ->each(function ($c) use ($rows, $day) {
                if ((float) $c->advance_recovery > 0) {
                    $rows->push($this->row($day(Carbon::parse($c->date)), 2, 'advance_recovery', 'استرداد دفعة مقدمة', (string) $c->number, (float) $c->advance_recovery, 0, 'خصم الدفعة المقدمة من المستخلص'));
                }
                if ((float) $c->retention > 0) {
                    $rows->push($this->row($day(Carbon::parse($c->date)), 2, 'retention', 'محتجزات ضمان', (string) $c->number, (float) $c->retention, 0, 'محتجزات حسن التنفيذ'));
                }
                if ((float) $c->deductions > 0) {
                    $rows->push($this->row($day(Carbon::parse($c->date)), 2, 'deduction', 'غرامات واستقطاعات', (string) $c->number, (float) $c->deductions, 0, 'غرامات واستقطاعات على المستخلص'));
                }
            });
        DB::table('project_finance_events as e')->join('subcontracts as s', 's.id', '=', 'e.subcontract_id')->where('s.supplier_id', $supplier->id)
            ->where('e.kind', 'sub_retention_release')->where('e.status', 'posted')->whereNotNull('e.allocations')->get(['e.date', 'e.allocations', 's.number'])
            ->each(function ($e) use ($rows, $day) {
                $released = (float) collect(json_decode((string) $e->allocations, true) ?: [])->sum(fn ($a) => (float) ($a[1] ?? 0));
                if ($released > 0) {
                    $rows->push($this->row($day(Carbon::parse($e->date)), 1, 'retention_release', 'إفراج عن محتجزات', (string) $e->number, 0, $released, 'الإفراج عن محتجزات حسن التنفيذ'));
                }
            });

        // Freight and other landed costs charged to his account.
        LandedCost::where('supplier_id', $supplier->id)->where('paid_from', 'payables')->get()
            ->each(fn ($c) => $rows->push($this->row($day($c->date, $c->created_at), 1, 'landed_cost', 'تكاليف إضافية', (string) $c->landed_number, 0, (float) $c->amount + (float) $c->tax_amount, $c->description ?: 'تكاليف إضافية على الذمة')));

        // Manual and adjustment entries on his payables account.
        $payables = app(PartyAccounts::class)->payableAccountIds($supplier->company_id);
        if ($payables) {
            JournalEntryLine::withoutGlobalScopes()
                ->join('journal_entries as e', 'e.id', '=', 'journal_entry_lines.journal_entry_id')
                ->where('e.company_id', $supplier->company_id)->where('e.status', 'posted')->whereIn('e.entry_type', ['manual', 'adjustment'])
                ->where('journal_entry_lines.party_type', 'supplier')->where('journal_entry_lines.party_id', $supplier->id)->whereIn('journal_entry_lines.account_id', $payables)
                ->get(['e.entry_number', 'e.date', 'e.description', 'journal_entry_lines.debit', 'journal_entry_lines.credit'])
                ->each(fn ($l) => $rows->push($this->row($day(Carbon::parse($l->date)), (float) $l->credit > 0 ? 1 : 3, 'journal', 'قيد يومية', (string) $l->entry_number, (float) $l->debit, (float) $l->credit, $l->description ?: 'قيد يومية')));
        }

        $rows = $rows->sortBy(fn ($r) => $r['date'].'_'.$r['order_key'])->values();

        $opening = (float) ($supplier->opening_balance ?? 0); // owed at the start: a credit balance
        if ($from) {
            $before = $rows->filter(fn ($r) => $r['date'] < $from->toDateString());
            $opening += $before->sum('credit') - $before->sum('debit');
            $rows = $rows->reject(fn ($r) => $r['date'] < $from->toDateString())->values();
        }
        if ($to) {
            $rows = $rows->reject(fn ($r) => $r['date'] > $to->toDateString())->values();
        }

        $balance = $opening;
        $transactions = collect();
        if ($opening != 0 || $rows->isEmpty()) {
            $transactions->push($this->row($from?->toDateString() ?? ($rows->first()['date'] ?? $day($supplier->created_at)), 0, 'opening_balance', 'رصيد افتتاحي', 'افتتاحي', max(-$opening, 0), max($opening, 0), 'الرصيد الافتتاحي') + ['balance' => round($opening, 2)]);
        }
        foreach ($rows as $row) {
            $balance += $row['credit'] - $row['debit'];
            $transactions->push($row + ['balance' => round($balance, 2)]);
        }

        return ['transactions' => $transactions, 'opening' => round($opening, 2), 'closing' => round($balance, 2)];
    }

    protected function row(string $date, int $order, string $type, string $label, string $reference, float $debit, float $credit, string $notes): array
    {
        return ['date' => $date, 'order_key' => $order, 'type' => $type, 'type_ar' => $label, 'reference' => $reference, 'debit' => round($debit, 2), 'credit' => round($credit, 2), 'notes' => $notes];
    }
}
