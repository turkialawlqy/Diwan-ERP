<?php

namespace App\Services\Accounting;

use App\Models\ApprovalRequest;
use App\Models\AssetDepreciation;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\RecurringJournal;
use App\Models\StockCount;
use App\Models\StockTransfer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One list of what is still open before a fiscal year can be closed with confidence. Each item is ok, warn
 * (worth a look) or fail (blocks the closing or leaves the books wrong); the details point to the screen that fixes it.
 * It only reads: the figures come from the same services the individual screens use.
 */
class ClosingChecklist
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    public function __construct(
        protected YearEndClosing $closing,
        protected AccountingControls $controls,
        protected TaxSettlementService $tax,
        protected DepreciationService $depreciation,
        protected AccountMap $map,
        protected YearEndSnapshots $snapshots,
    ) {}

    /**
     * What stops the year from closing whatever the branch: the failed items, drafts aside
     * (YearEndClosing counts those branch by branch, so ready branches can still close).
     *
     * @return array<int, array{key: string, label: string, status: string, count: int, detail: string}>
     */
    public function blockers(FiscalYear $year, ?Carbon $today = null): array
    {
        return array_values(array_filter($this->forYear($year, $today), fn ($item) => $item['status'] === self::FAIL && $item['key'] !== 'drafts'));
    }

    /**
     * @return array<int, array{key: string, label: string, status: string, count: int, detail: string}>
     */
    public function forYear(FiscalYear $year, ?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $end = $year->end_date->copy()->startOfDay();
        $asOf = $end->lt($today) ? $end : $today;   // nothing after today can be pending yet
        $items = [];
        $add = function (string $key, string $label, int $count, string $failStatus, string $detail) use (&$items) {
            $items[] = ['key' => $key, 'label' => $label, 'status' => $count === 0 ? self::OK : $failStatus, 'count' => $count, 'detail' => $count === 0 ? 'لا شيء معلّق' : $detail];
        };

        $drafts = (int) collect($this->closing->branchStatus($year))->sum('drafts');
        $add('drafts', 'قيود مسودة داخل السنة', $drafts, self::FAIL, 'ترحيل المسودات أو حذفها قبل الإقفال — تقارير الرقابة ← الاستثناءات المحاسبية.');

        $range = [$year->start_date->toDateString(), $year->end_date->toDateString().' 23:59:59'];
        $unbalanced = JournalEntry::whereIn('status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])->whereBetween('date', $range)
            ->whereRaw(AccountingControls::UNBALANCED)->count(); // by its lines, and by its header totals
        $add('unbalanced', 'قيود مرحّلة غير متوازنة داخل السنة', $unbalanced, self::FAIL, 'قيد مدينه لا يساوي دائنه يُفسد ميزان المراجعة — تقارير الرقابة ← الاستثناءات المحاسبية.');

        $openPeriods = FiscalPeriod::where('fiscal_year_id', $year->id)->where('status', 'open')->whereDate('end_date', '<', $today->toDateString())->count();
        $add('open_periods', 'فترات انتهت ولم تُقفل', $openPeriods, self::WARN, 'فترات شهرية مضى آخرها ما زالت مفتوحة — المحاسبة ← السنوات المالية.');

        $stale = collect($this->controls->cashMovement($year->start_date->copy(), $asOf)['unreconciled'])->filter(fn ($b) => ! str_starts_with($b['label'], '0-30'))->sum('count');
        $add('bank_unreconciled', 'حركات بنكية غير مسوّاة أقدم من 30 يومًا', (int) $stale, self::WARN, 'تسوية الحركات البنكية — المحاسبة ← التسويات البنكية، وتقرير حركة الصناديق والبنوك.');

        $unstated = $this->banksWithoutStatement($year, $asOf);
        $add('bank_statement', 'حسابات بنكية بلا تسوية مكتملة تغطي نهاية السنة', $unstated, self::WARN, 'رصيد الدفتر لم يُطابَق مع كشف البنك في آخر السنة — المحاسبة ← التسويات البنكية.');

        [$stock, $ledger] = $this->inventoryAgainstLedger($year, $asOf);
        $gap = round($stock - $ledger, 2);
        $add('inventory_ledger', 'فرق قيمة المخزون عن حساب المخزون في الدفتر', abs($gap) > 0.009 ? 1 : 0, self::WARN,
            'قيمة المخزون من الحركات '.number_format($stock, 2).' ورصيد حساب المخزون '.number_format($ledger, 2).' (الفرق '.number_format($gap, 2).') — المستودعات ← تقييم المخزون، وكشف حساب المخزون.');

        $until = $asOf->toDateString();
        $add('stock_counts', 'جرد مخزني لم يُعتمد', StockCount::where('status', 'draft')->whereDate('count_date', '<=', $until)->count(), self::WARN,
            'جرد مفتوح لم تُرحَّل فروقه بعد — المستودعات ← الجرد.');
        $add('stock_transfers', 'تحويلات مخزنية لم تكتمل', StockTransfer::whereIn('status', ['draft', 'in_transit'])->whereDate('transfer_date', '<=', $until)->count(), self::WARN,
            'تحويل لم يُرسل أو لم يُستلم: كميته خارج المستودعين — المستودعات ← التحويلات.');
        $negative = DB::query()->fromSub(DB::table('stock_movements')->where('company_id', $year->company_id)->where('date', '<=', $until.' 23:59:59')
            ->groupBy('warehouse_id', 'product_id')->selectRaw('SUM(quantity) as quantity'), 'balances')->where('quantity', '<', -0.00009)->count();
        $add('negative_stock', 'أصناف برصيد سالب في مستودع', $negative, self::WARN, 'صرف قبل الاستلام يُفسد تكلفة الصنف — المستودعات ← تقييم المخزون.');

        $add('depreciation', 'أصول لم يُرحَّل إهلاكها', $this->undepreciated($end, $today), self::FAIL, 'ترحيل الإهلاك الشهري — المحاسبة ← الأصول الثابتة.');

        $add('vat', 'ربع ضريبي بحركة ولم تُسوَّ ضريبته', $this->unsettledVatQuarters($year, $asOf), self::WARN, 'تسوية ضريبة القيمة المضافة — المحاسبة ← إقرار القيمة المضافة.');

        $reconciliation = $this->controls->partyReconciliation();
        $diffs = count($reconciliation['parties']) + collect($reconciliation['control'])->filter(fn ($c) => abs($c['difference']) > 0.009 || abs($c['untagged']) > 0.009)->count();
        $add('party_reconciliation', 'فروق مطابقة العملاء والموردين مع الدفتر', $diffs, self::WARN, 'أرصدة مخزّنة تختلف عن الدفتر أو قيود بلا طرف — تقارير الرقابة ← مطابقة الأستاذ المساعد.');

        $add('approvals', 'طلبات موافقة معلّقة', ApprovalRequest::where('status', 'pending')->count(), self::WARN, 'قرار المعتمد في طلبات الموافقة — تقارير الرقابة ← تدفق طلبات الموافقة.');

        $due = RecurringJournal::where('is_active', true)->whereDate('next_run_date', '<=', $asOf->toDateString())->count();
        $add('recurring', 'قيود متكررة مستحقة لم تُنشأ', $due, self::WARN, 'تشغيل القيود المتكررة المستحقة (أو مراجعة أخطائها) — المحاسبة ← القيود المتكررة.');

        $add('prior_year', 'أرصدة السنة السابقة تغيّرت بعد إقفالها', $this->priorYearDifferences($year), self::FAIL,
            'رصيد افتتاح هذه السنة لم يعد يساوي ختام السابقة — تقارير الرقابة ← مطابقة الأرصدة الختامية والافتتاحية، ومطابقة المخزون مع الدفتر.');

        return $items;
    }

    /** Accounts and stock items of the closed year just before this one that no longer match what its closing kept. */
    protected function priorYearDifferences(FiscalYear $year): int
    {
        $prior = FiscalYear::where('status', 'closed')->whereDate('end_date', '<', $year->start_date->toDateString())->orderByDesc('end_date')->first();
        if (! $prior) {
            return 0;
        }

        return ($this->snapshots->hasBalances($prior) ? count($this->snapshots->balanceDifferences($prior)) : 0)
            + ($this->snapshots->hasStock($prior) ? count($this->snapshots->stockDifferences($prior)) : 0);
    }

    /** Active bank accounts that moved inside the year and have no completed reconciliation dated in its last month (or later). */
    protected function banksWithoutStatement(FiscalYear $year, Carbon $asOf): int
    {
        $banks = BankAccount::where('type', 'bank')->where('is_active', true)->whereNotNull('account_id')->get(['id', 'account_id']);
        if ($banks->isEmpty()) {
            return 0;
        }
        $moved = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.company_id', $year->company_id)->whereIn('e.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->whereIn('l.account_id', $banks->pluck('account_id')->unique())
            ->where('l.date', '>=', $year->start_date->toDateString())->where('l.date', '<=', $asOf->toDateString().' 23:59:59')
            ->distinct()->pluck('l.account_id')->map(fn ($id) => (int) $id)->all();
        $covered = BankReconciliation::where('status', 'completed')->whereDate('statement_date', '>=', $asOf->copy()->startOfMonth()->toDateString())
            ->pluck('bank_account_id')->map(fn ($id) => (int) $id)->all();

        return $banks->filter(fn (BankAccount $bank) => in_array((int) $bank->account_id, $moved, true) && ! in_array((int) $bank->id, $covered, true))->count();
    }

    /** @return array{0: float, 1: float} stock value from the movements, and the inventory account's ledger balance, both as of the date */
    protected function inventoryAgainstLedger(FiscalYear $year, Carbon $asOf): array
    {
        $until = $asOf->toDateString().' 23:59:59';
        $stock = (float) DB::table('stock_movements')->where('company_id', $year->company_id)->where('date', '<=', $until)->sum('total_cost');
        $accountId = $this->map->find('inventory', $year->company_id);
        $ledger = $accountId ? (float) DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.company_id', $year->company_id)->whereIn('e.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->where('l.account_id', $accountId)->where('l.date', '<=', $until)->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as balance')->value('balance') : 0.0;

        return [round($stock, 2), round($ledger, 2)];
    }

    /** Active assets that still miss months of depreciation up to the month the year (or today) allows. */
    protected function undepreciated(Carbon $yearEnd, Carbon $today): int
    {
        // The scheduler posts the previous month on the 1st, so before the year ends only completed months count.
        $target = (int) ($yearEnd->lte($today) ? $yearEnd->copy()->endOfMonth() : $today->copy()->subMonthNoOverflow()->endOfMonth())->format('Ym');
        $last = AssetDepreciation::selectRaw('fixed_asset_id, MAX(period) as p')->groupBy('fixed_asset_id')->pluck('p', 'fixed_asset_id');

        return FixedAsset::where('status', 'active')->where('depreciation_method', '!=', 'units_of_production')->get()
            ->filter(fn (FixedAsset $a) => (int) $a->depreciation_start_date->format('Ym') <= $target && (int) ($last[$a->id] ?? 0) < $target && $this->depreciation->remaining($a) > 0.004)
            ->count();
    }

    /** Calendar quarters of the year (already over) with VAT activity in the ledger and no settlement covering them. */
    protected function unsettledVatQuarters(FiscalYear $year, Carbon $asOf): int
    {
        $count = 0;
        for ($q = $year->start_date->copy()->startOfQuarter(); $q->lte($year->end_date) && $q->copy()->endOfQuarter()->lte($asOf); $q->addQuarter()) {
            $from = $q->copy()->max($year->start_date);
            $to = $q->copy()->endOfQuarter();
            $preview = $this->tax->preview($from, $to);
            if ((abs($preview['output']) > 0.009 || abs($preview['input']) > 0.009) && ! $preview['settlement']) {
                $count++;
            }
        }

        return $count;
    }
}
