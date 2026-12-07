<?php

namespace App\Services\Accounting;

use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The figures a closed year ended with, kept when it is closed and compared with the ledger afterwards. Balances are
 * always computed from the lines (there is no carried-forward opening entry), so a new year opens with exactly what
 * the previous one closed with as long as nothing dated inside the closed year changes: the snapshot is what shows
 * that it did not. Reopening a year drops its snapshots; closing it again takes new ones.
 */
class YearEndSnapshots
{
    protected function until(FiscalYear $year): string
    {
        return $year->end_date->toDateString().' 23:59:59';
    }

    protected function ledger(FiscalYear $year): Builder
    {
        return DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.company_id', $year->company_id)->whereIn('e.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->where('l.date', '<=', $this->until($year));
    }

    /** account_id => balance (debit - credit) of one branch up to the year's end, zero balances left out. */
    public function ledgerBalances(FiscalYear $year, ?int $branchId): array
    {
        return $this->ledger($year)
            ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId), fn ($q) => $q->whereNull('e.branch_id'))
            ->groupBy('l.account_id')->selectRaw('l.account_id, ROUND(SUM(l.debit) - SUM(l.credit), 2) as balance')
            ->get()->filter(fn ($r) => abs((float) $r->balance) > 0.004)->mapWithKeys(fn ($r) => [(int) $r->account_id => round((float) $r->balance, 2)])->all();
    }

    /** "warehouse:product" => [quantity, value] from the movements up to the year's end. */
    public function ledgerStock(FiscalYear $year): array
    {
        return DB::table('stock_movements')->where('company_id', $year->company_id)->where('date', '<=', $this->until($year))
            ->groupBy('warehouse_id', 'product_id')->selectRaw('warehouse_id, product_id, SUM(quantity) as quantity, SUM(total_cost) as value')
            ->get()->filter(fn ($r) => abs((float) $r->quantity) > 0.00004 || abs((float) $r->value) > 0.004)
            ->mapWithKeys(fn ($r) => ["{$r->warehouse_id}:{$r->product_id}" => [round((float) $r->quantity, 4), round((float) $r->value, 2)]])->all();
    }

    public function takeBalances(FiscalYear $year, ?int $branchId): void
    {
        $this->balanceRows($year)->when($branchId, fn ($q) => $q->where('branch_id', $branchId), fn ($q) => $q->whereNull('branch_id'))->delete();
        $now = now();
        $rows = [];
        foreach ($this->ledgerBalances($year, $branchId) as $accountId => $balance) {
            $rows[] = ['company_id' => $year->company_id, 'fiscal_year_id' => $year->id, 'branch_id' => $branchId, 'account_id' => $accountId, 'balance' => $balance, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('fiscal_year_balance_snapshots')->insert($chunk);
        }
    }

    public function takeStock(FiscalYear $year): void
    {
        $this->stockRows($year)->delete();
        $now = now();
        $rows = [];
        foreach ($this->ledgerStock($year) as $key => [$quantity, $value]) {
            [$warehouseId, $productId] = array_map('intval', explode(':', $key));
            $rows[] = ['company_id' => $year->company_id, 'fiscal_year_id' => $year->id, 'warehouse_id' => $warehouseId, 'product_id' => $productId, 'quantity' => $quantity, 'value' => $value, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('fiscal_year_stock_snapshots')->insert($chunk);
        }
    }

    public function forget(FiscalYear $year): void
    {
        $this->balanceRows($year)->delete();
        $this->stockRows($year)->delete();
    }

    public function hasBalances(FiscalYear $year): bool
    {
        return $this->balanceRows($year)->exists();
    }

    public function hasStock(FiscalYear $year): bool
    {
        return $this->stockRows($year)->exists();
    }

    /** Branches the snapshot covers: ['b<id>' | 'none' => ?int]. */
    protected function snapshotBranches(FiscalYear $year): array
    {
        return DB::table('fiscal_year_closings')->where('fiscal_year_id', $year->id)->pluck('branch_id')->map(fn ($id) => $id === null ? null : (int) $id)->all();
    }

    /**
     * Accounts whose balance at the year's end is no longer what the closing kept, per closed branch.
     *
     * @return array<int, array{branch_id: ?int, account_id: int, snapshot: float, ledger: float, difference: float}>
     */
    public function balanceDifferences(FiscalYear $year): array
    {
        $rows = [];
        foreach ($this->snapshotBranches($year) as $branchId) {
            $kept = $this->balanceRows($year)->when($branchId, fn ($q) => $q->where('branch_id', $branchId), fn ($q) => $q->whereNull('branch_id'))
                ->pluck('balance', 'account_id')->map(fn ($b) => round((float) $b, 2))->all();
            $now = $this->ledgerBalances($year, $branchId);
            foreach (array_unique(array_merge(array_keys($kept), array_keys($now))) as $accountId) {
                $difference = round(($now[$accountId] ?? 0.0) - ($kept[$accountId] ?? 0.0), 2);
                if (abs($difference) > 0.009) {
                    $rows[] = ['branch_id' => $branchId, 'account_id' => (int) $accountId, 'snapshot' => $kept[$accountId] ?? 0.0, 'ledger' => $now[$accountId] ?? 0.0, 'difference' => $difference];
                }
            }
        }

        return $rows;
    }

    /**
     * Warehouse / product pairs whose quantity or value at the year's end differs from the kept snapshot.
     *
     * @return array<int, array{warehouse_id: int, product_id: int, snapshot_quantity: float, quantity: float, snapshot_value: float, value: float}>
     */
    public function stockDifferences(FiscalYear $year): array
    {
        $kept = $this->stockRows($year)->get(['warehouse_id', 'product_id', 'quantity', 'value'])
            ->mapWithKeys(fn ($r) => ["{$r->warehouse_id}:{$r->product_id}" => [round((float) $r->quantity, 4), round((float) $r->value, 2)]])->all();
        $now = $this->ledgerStock($year);
        $rows = [];
        foreach (array_unique(array_merge(array_keys($kept), array_keys($now))) as $key) {
            [$keptQuantity, $keptValue] = $kept[$key] ?? [0.0, 0.0];
            [$quantity, $value] = $now[$key] ?? [0.0, 0.0];
            if (abs($quantity - $keptQuantity) > 0.00009 || abs($value - $keptValue) > 0.009) {
                [$warehouseId, $productId] = array_map('intval', explode(':', $key));
                $rows[] = ['warehouse_id' => $warehouseId, 'product_id' => $productId, 'snapshot_quantity' => $keptQuantity, 'quantity' => $quantity, 'snapshot_value' => $keptValue, 'value' => $value];
            }
        }

        return $rows;
    }

    /**
     * Revenue and expense left on a branch inside the year, every entry counted (the closing entry too): zero once
     * the branch is closed, so the next year starts its result from nothing.
     */
    public function residualResult(FiscalYear $year, ?int $branchId): float
    {
        return round((float) $this->ledger($year)->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('a.type', ['revenue', 'expense'])->where('l.date', '>=', $year->start_date->toDateString())
            ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId), fn ($q) => $q->whereNull('e.branch_id'))
            ->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) as balance')->value('balance'), 2);
    }

    protected function balanceRows(FiscalYear $year): Builder
    {
        return DB::table('fiscal_year_balance_snapshots')->where('fiscal_year_id', $year->id);
    }

    protected function stockRows(FiscalYear $year): Builder
    {
        return DB::table('fiscal_year_stock_snapshots')->where('fiscal_year_id', $year->id);
    }
}
