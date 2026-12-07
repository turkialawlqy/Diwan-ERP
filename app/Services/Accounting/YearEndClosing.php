<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\FiscalYearClosing;
use App\Models\JournalEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fiscal year end: transfers the year's revenue and expense balances to
 * retained earnings with a closing entry, then closes every period.
 */
class YearEndClosing
{
    public function __construct(
        protected AccountingReports $reports,
        protected PostingService $posting,
        protected AccountMap $map,
        protected YearEndSnapshots $snapshots,
    ) {}

    /** Branches closed / skipped by the last close() call: [['branch_id', 'name', 'entry']...]. */
    public array $report = ['closed' => [], 'skipped' => []];

    /**
     * Per-branch readiness for closing: draft entries inside the year block a branch.
     *
     * @return array<int, array{branch_id: ?int, name: string, drafts: int, net: float, closed: bool, ready: bool}>
     */
    public function branchStatus(FiscalYear $year): array
    {
        $range = [$year->start_date->toDateString(), $year->end_date->toDateString().' 23:59:59'];
        $closed = FiscalYearClosing::withoutGlobalScopes()->where('fiscal_year_id', $year->id)->pluck('closing_entry_id', 'branch_id');
        $drafts = JournalEntry::withoutGlobalScopes()->where('company_id', $year->company_id)->where('status', JournalEntry::STATUS_DRAFT)->whereBetween('date', $range)->selectRaw('branch_id, COUNT(*) as n')->groupBy('branch_id')->pluck('n', 'branch_id');

        $rows = [];
        // A deleted branch that has entries in the year is closed like the others: its result belongs to the year.
        $used = JournalEntry::withoutGlobalScopes()->where('company_id', $year->company_id)->whereNotNull('branch_id')->whereBetween('date', $range)->distinct()->pluck('branch_id');
        $branches = Branch::withoutGlobalScopes()->where('company_id', $year->company_id)
            ->where(fn ($q) => $q->whereNull('deleted_at')->orWhereIn('id', $used))
            ->orderByDesc('is_main')->orderBy('id')->get(['id', 'name_ar', 'name_en', 'deleted_at']);
        foreach ($branches as $branch) {
            $rows[] = $this->row($year->company_id, $branch->id, $branch->name.($branch->deleted_at ? ' (محذوف)' : ''), $range, (int) ($drafts[$branch->id] ?? 0), $closed->has($branch->id));
        }
        // Entries not tied to any branch are closed with their own entry.
        $unassigned = (int) ($drafts[''] ?? $drafts[null] ?? 0);
        $hasNull = JournalEntry::withoutGlobalScopes()->where('company_id', $year->company_id)->whereNull('branch_id')->whereBetween('date', $range)->exists();
        if ($hasNull || $unassigned) {
            $rows[] = $this->row($year->company_id, null, 'بدون فرع', $range, $unassigned, $closed->has(''));
        }

        return $rows;
    }

    protected function row(int $companyId, ?int $branchId, string $name, array $range, int $drafts, bool $closed): array
    {
        $net = 0.0;
        foreach ($this->branchBalances($companyId, $branchId, $range) as $balance) {
            $net += $balance['balance'];
        }

        return ['branch_id' => $branchId, 'name' => $name, 'drafts' => $drafts, 'net' => round(-$net, 2), 'closed' => $closed, 'ready' => ! $closed && $drafts === 0];
    }

    /** Warnings that do not block the closing. */
    public function warnings(FiscalYear $year): array
    {
        $warnings = [];
        $outside = JournalEntry::withoutGlobalScopes()->where('company_id', $year->company_id)->whereIn('status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->whereDate('date', '<', $year->start_date->toDateString())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('fiscal_years as y')->whereColumn('y.company_id', 'journal_entries.company_id')
                ->whereColumn('y.start_date', '<=', 'journal_entries.date')->whereColumn('y.end_date', '>=', 'journal_entries.date'))
            ->count();
        if ($outside) {
            $warnings[] = "يوجد {$outside} قيد مرحّل مؤرخ قبل بداية السنة المالية وخارج أي سنة معرّفة؛ لن يدخل في نتيجة هذه السنة.";
        }

        return $warnings;
    }

    /**
     * Close the year branch by branch (a closing entry per branch). $mode 'all': every
     * branch must be ready or nothing is closed; 'passed': ready branches are closed and
     * the rest skipped (the year stays open until the remaining branches close later).
     */
    public function close(FiscalYear $year, string $mode = 'all'): ?JournalEntry
    {
        if ($year->isClosed()) {
            throw new AccountingException('السنة المالية مغلقة مسبقاً.');
        }
        if (Carbon::parse($year->end_date)->endOfDay()->isFuture()) {
            throw new AccountingException('لا يمكن إقفال سنة مالية قبل انتهائها.');
        }
        $earlier = FiscalYear::where('company_id', $year->company_id)->whereDate('end_date', '<', $year->start_date)->where('status', '!=', 'closed')->orderBy('start_date')->first();
        if ($earlier) {
            throw new AccountingException("يجب إقفال السنة المالية السابقة ({$earlier->name}) أولاً.");
        }

        // The closing checklist's failed items (unposted depreciation, unbalanced entries...) stop every branch.
        // Resolved here, not injected: the checklist itself reads this service.
        if ($blockers = app(ClosingChecklist::class)->blockers($year)) {
            $reasons = array_map(fn ($b) => "{$b['label']} ({$b['count']})", $blockers);
            AuditLog::record('fiscal_year.close_blocked', $year, [], ['blockers' => $reasons]);
            $list = implode('، ', $reasons);
            throw new AccountingException("لا يمكن إقفال السنة المالية قبل معالجة: {$list}. التفاصيل في قائمة تحقق الإقفال.");
        }

        $pending = array_values(array_filter($this->branchStatus($year), fn ($b) => ! $b['closed']));
        $blocked = array_values(array_filter($pending, fn ($b) => ! $b['ready']));
        $ready = array_values(array_filter($pending, fn ($b) => $b['ready']));

        if ($blocked && $mode !== 'passed') {
            $names = implode('، ', array_map(fn ($b) => "{$b['name']} ({$b['drafts']} مسودة)", $blocked));
            throw new AccountingException("يوجد قيود مسودة داخل السنة المالية في: {$names}. يجب ترحيلها أو حذفها قبل الإقفال.");
        }
        if (! $ready && $pending) {
            throw new AccountingException('لا يوجد فرع جاهز للإقفال: كل الفروع المتبقية فيها قيود مسودة.');
        }

        $this->report = ['closed' => [], 'skipped' => array_map(fn ($b) => $b['name'], $blocked)];

        $entry = DB::transaction(function () use ($year, $ready, $blocked) {
            $first = null;
            // One closing at a time per year: a second request waits here, then finds the branch already closed.
            FiscalYear::withoutGlobalScopes()->whereKey($year->id)->lockForUpdate()->first();
            foreach ($ready as $branch) {
                // The unique index does not see two rows of «no branch» (NULL), so the check is made here too.
                $again = FiscalYearClosing::withoutGlobalScopes()->where('fiscal_year_id', $year->id)
                    ->when($branch['branch_id'], fn ($q, $id) => $q->where('branch_id', $id), fn ($q) => $q->whereNull('branch_id'))->exists();
                if ($again) {
                    throw new AccountingException("الفرع «{$branch['name']}» مُقفل مسبقاً في هذه السنة.");
                }

                $entry = $this->closeBranch($year, $branch['branch_id']);
                $first ??= $entry;

                // Tie-out with the trial balance: after the closing entry no revenue or expense is left on the branch.
                $left = $this->snapshots->residualResult($year, $branch['branch_id']);
                if (abs($left) > 0.009) {
                    $leftText = number_format($left, 2);
                    throw new AccountingException("لم تُصفَّر إيرادات ومصروفات «{$branch['name']}» بعد قيد الإقفال (المتبقي {$leftText}). لم يُقفل شيء؛ راجع قيود الإقفال السابقة لهذه السنة.");
                }

                FiscalYearClosing::create([
                    'company_id' => $year->company_id, 'fiscal_year_id' => $year->id, 'branch_id' => $branch['branch_id'],
                    'closing_entry_id' => $entry?->id, 'net_result' => $branch['net'], 'closed_at' => now(), 'closed_by' => auth()->id(),
                ]);
                $this->snapshots->takeBalances($year, $branch['branch_id']);
                $this->report['closed'][] = ['branch_id' => $branch['branch_id'], 'name' => $branch['name'], 'entry' => $entry?->entry_number, 'net' => $branch['net']];
            }

            // Every branch closed: the year closes and its periods with it.
            if (! $blocked) {
                $periodIds = FiscalPeriod::where('fiscal_year_id', $year->id)->where('status', 'open')->pluck('id')->all();
                FiscalPeriod::whereIn('id', $periodIds)->update(['status' => 'closed']);
                $this->snapshots->takeStock($year);
                $year->update([
                    'closed_period_ids' => $periodIds,
                    'status' => 'closed',
                    'closing_entry_id' => FiscalYearClosing::where('fiscal_year_id', $year->id)->whereNotNull('closing_entry_id')->orderBy('id')->value('closing_entry_id'),
                    'closed_at' => now(),
                    'closed_by' => auth()->id(),
                ]);
            }

            return $first;
        });

        AuditLog::record('fiscal_year.closed', $year, [], ['mode' => $mode, 'closed' => $this->report['closed'], 'skipped' => $this->report['skipped'], 'year_closed' => ! $blocked]);

        return $entry;
    }

    /**
     * Revenue / expense balances of one branch inside the year, one row per account, cost centre and project, so the
     * closing entry empties each centre's and project's result and not only the account's: [account_id, name,
     * cost_center_id, project_id, balance (debit - credit)]. Lines booked on no centre stay on no centre.
     */
    protected function branchBalances(int $companyId, ?int $branchId, array $range): array
    {
        return DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.company_id', $companyId)
            ->whereIn('e.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->where('e.entry_type', '!=', 'closing')
            // Reopening a year reverses its closing entry; that reversal is no more part of the year's result than the entry itself.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as c')->whereColumn('c.id', 'e.reversal_of_id')->where('c.entry_type', 'closing'))
            ->whereIn('a.type', ['revenue', 'expense'])->where('a.is_parent', false)
            ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId), fn ($q) => $q->whereNull('e.branch_id'))
            ->where('l.date', '>=', $range[0])->where('l.date', '<=', $range[1])
            ->groupBy('l.account_id', 'a.name_ar', 'a.code', 'l.cost_center_id', 'l.project_id')
            ->orderBy('a.code')->orderBy('l.cost_center_id')->orderBy('l.project_id')
            ->selectRaw('l.account_id, a.name_ar, a.code, l.cost_center_id, l.project_id, ROUND(SUM(l.debit) - SUM(l.credit), 2) as balance')
            ->get()->filter(fn ($r) => (float) $r->balance != 0.0)
            ->map(fn ($r) => ['account_id' => (int) $r->account_id, 'code' => $r->code, 'name' => $r->name_ar, 'cost_center_id' => $r->cost_center_id ? (int) $r->cost_center_id : null,
                'project_id' => $r->project_id ? (int) $r->project_id : null, 'balance' => (float) $r->balance])->values()->all();
    }

    /**
     * What closing would post, branch by branch, before anything is posted: the lines of each ready branch's entry
     * with the names a reader needs.
     *
     * @return array<int, array{branch_id: ?int, name: string, net: float, lines: array<int, array{account: string, cost_center: ?string, project: ?string, debit: float, credit: float}>}>
     */
    public function preview(FiscalYear $year): array
    {
        $branches = array_values(array_filter($this->branchStatus($year), fn ($b) => ! $b['closed'] && $b['ready']));
        $centers = DB::table('cost_centers')->where('company_id', $year->company_id)->pluck('name_ar', 'id');
        $projects = DB::table('projects')->where('company_id', $year->company_id)->pluck('name', 'id');
        $retained = ($id = $this->map->find('retained_earnings', $year->company_id)) ? Account::withoutGlobalScopes()->find($id) : null;
        $accounts = [];

        $preview = [];
        foreach ($branches as $branch) {
            $lines = [];
            foreach ($this->closingLines($year, $branch['branch_id']) as $line) {
                $account = isset($line['account_id']) ? ($accounts[$line['account_id']] ??= Account::withoutGlobalScopes()->find($line['account_id'])) : $retained;
                $lines[] = [
                    'account' => $account ? "{$account->code} - {$account->name_ar}" : 'الأرباح المحتجزة',
                    'cost_center' => isset($line['cost_center_id']) ? ($centers[$line['cost_center_id']] ?? null) : null,
                    'project' => isset($line['project_id']) ? ($projects[$line['project_id']] ?? null) : null,
                    'debit' => round((float) $line['debit'], 2), 'credit' => round((float) $line['credit'], 2),
                ];
            }
            if ($lines) {
                $preview[] = ['branch_id' => $branch['branch_id'], 'name' => $branch['name'], 'net' => $branch['net'], 'lines' => $lines];
            }
        }

        return $preview;
    }

    protected function closeBranch(FiscalYear $year, ?int $branchId): ?JournalEntry
    {
        if (! $lines = $this->closingLines($year, $branchId)) {
            return null;
        }

        return $this->posting->post([
            'date' => $year->end_date,
            'description' => "قيد إقفال السنة المالية {$year->name}",
            'entry_type' => 'closing',
            'source' => $year,
            'branch_id' => $branchId,
            'no_branch' => $branchId === null, // entries of no branch close in no branch, whatever the top bar shows
            'lines' => $lines,
        ]);
    }

    /** The lines of a branch's closing entry (empty when the branch has no result to close). */
    protected function closingLines(FiscalYear $year, ?int $branchId): array
    {
        $range = [$year->start_date->toDateString(), $year->end_date->toDateString().' 23:59:59'];
        $lines = [];
        $net = 0.0;
        foreach ($this->branchBalances($year->company_id, $branchId, $range) as $row) {
            $balance = $row['balance']; // positive = debit balance
            $lines[] = [
                'account_id' => $row['account_id'],
                'debit' => $balance < 0 ? -$balance : 0,
                'credit' => $balance > 0 ? $balance : 0,
                'description' => 'إقفال '.$row['name'],
                'cost_center_id' => $row['cost_center_id'],
                'project_id' => $row['project_id'],
            ];
            $net += $balance;
        }
        if (! $lines) {
            return [];
        }

        // Debit balances (expenses) exceed credits => loss. The result goes to retained earnings on no centre and
        // no project: it is not spread over them.
        $lines[] = [
            'role' => 'retained_earnings',
            'debit' => $net > 0 ? $net : 0,
            'credit' => $net < 0 ? -$net : 0,
            'description' => $net < 0 ? 'صافي ربح السنة' : 'صافي خسارة السنة',
        ];

        return $lines;
    }

    /**
     * Re-open a closed year (reverses the closing entry). Locked periods block it.
     */
    public function reopen(FiscalYear $year, ?string $reason = null): void
    {
        // A year closed branch by branch may still be open with some branches closed: those reopen too.
        if (! $year->isClosed() && ! FiscalYearClosing::withoutGlobalScopes()->where('fiscal_year_id', $year->id)->exists()) {
            return;
        }

        if (FiscalPeriod::where('fiscal_year_id', $year->id)->where('status', 'locked')->exists()) {
            throw new AccountingException('لا يمكن إعادة فتح سنة تحتوي على فترات مقفلة نهائياً.');
        }

        // A later closed year was closed on top of this one's result (retained earnings): reopen the later one first.
        if (FiscalYear::where('company_id', $year->company_id)->where('start_date', '>', $year->end_date)->where('status', 'closed')->exists()) {
            throw new AccountingException('لا يمكن إعادة فتح هذه السنة لأن سنة لاحقة مقفلة؛ أعد فتح السنة اللاحقة أولاً.');
        }

        // Who closed what and when leaves with the rows deleted below: the audit log keeps it.
        $closings = FiscalYearClosing::withoutGlobalScopes()->where('fiscal_year_id', $year->id)->get();
        $before = [
            'closed_at' => $year->closed_at ? Carbon::parse($year->closed_at)->toDateTimeString() : null, 'closed_by' => $year->closed_by,
            'closings' => $closings->map(fn (FiscalYearClosing $c) => ['branch_id' => $c->branch_id, 'closing_entry_id' => $c->closing_entry_id, 'closed_at' => (string) $c->closed_at, 'closed_by' => $c->closed_by])->all(),
        ];

        DB::transaction(function () use ($year, $closings) {
            // Only the periods the closing itself closed reopen; one closed by hand before the year-end stays closed.
            // (Years closed before this was recorded reopen all their periods, as they always did.)
            $periodIds = $year->closed_period_ids;
            FiscalPeriod::where('fiscal_year_id', $year->id)->where('status', 'closed')->when(is_array($periodIds), fn ($q) => $q->whereIn('id', $periodIds))->update(['status' => 'open']);

            $entryIds = FiscalYearClosing::withoutGlobalScopes()->where('fiscal_year_id', $year->id)->pluck('closing_entry_id')->push($year->closing_entry_id)->filter()->unique();
            foreach ($entryIds as $entryId) {
                if (($entry = JournalEntry::withoutGlobalScopes()->find($entryId)) && $entry->status === JournalEntry::STATUS_POSTED) {
                    $this->posting->reverse($entry, $year->end_date, "إلغاء إقفال السنة المالية {$year->name}");
                }
            }
            $closings->each->delete(); // one by one: each deletion is audited

            $this->snapshots->forget($year); // the kept figures describe a closing that no longer stands

            $year->update(['status' => 'open', 'closing_entry_id' => null, 'closed_at' => null, 'closed_by' => null, 'closed_period_ids' => null]);
        });

        AuditLog::record('fiscal_year.reopened', $year, $before, ['status' => 'open'], reason: $reason);
    }
}
