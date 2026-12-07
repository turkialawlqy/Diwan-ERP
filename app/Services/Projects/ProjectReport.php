<?php

namespace App\Services\Projects;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\JournalEntryLine;
use App\Models\ProgressBilling;
use App\Models\Project;
use App\Models\ProjectAdvance;
use App\Models\ProjectBoqItem;
use App\Models\ProjectBudget;
use App\Models\ProjectCost;
use App\Models\ProjectVariation;
use App\Models\ProjectWipEntry;
use App\Models\Subcontract;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\ExchangeRates;
use App\Services\Tax\TaxProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Project control figures: contract, billing, cost (ledger by cost centre
 * and by category), estimate vs actual, margin and cash position.
 */
class ProjectReport
{
    public function __construct(protected AccountMap $accounts) {}

    /**
     * What the project is already bound to pay and has not been billed for yet: approved purchase orders raised for it
     * (ordered less billed, before VAT) and the uncertified balance of its running subcontracts.
     *
     * @return array{orders: float, subcontracts: float, total: float, open_orders: int}
     */
    public function commitments(Project $project): array
    {
        $open = DB::table('purchase_order_items as i')->join('purchase_orders as o', 'o.id', '=', 'i.purchase_order_id')
            ->where('o.company_id', $project->company_id)->where('o.project_id', $project->id)->whereNull('o.deleted_at')
            ->whereNotIn('o.status', ['draft', 'pending', 'pending_approval', 'rejected', 'cancelled'])
            ->whereRaw('i.quantity > i.invoiced_quantity')
            ->selectRaw('COUNT(DISTINCT o.id) as orders, COALESCE(SUM((i.quantity - i.invoiced_quantity) * (i.unit_price - (CASE WHEN i.quantity > 0 THEN i.discount / i.quantity ELSE 0 END))), 0) as v')->first();
        $subcontracts = (float) Subcontract::where('project_id', $project->id)->where('status', 'active')
            ->selectRaw('COALESCE(SUM(contract_value - certified_to_date), 0) as v')->value('v');
        $orders = round(max((float) $open->v, 0), 2);
        $subcontracts = round(max($subcontracts, 0), 2);

        return ['orders' => $orders, 'subcontracts' => $subcontracts, 'total' => round($orders + $subcontracts, 2), 'open_orders' => (int) $open->orders];
    }

    /**
     * Cost the ledger carries for the project (its cost centre and the lines tagged with it), optionally up to a day.
     * The provision for expected losses is an estimate of cost still to come, not cost incurred: it stays out.
     */
    public function actualCost(Project $project, ?Carbon $asOf = null): float
    {
        $cc = $project->cost_center_id;
        $loss = $this->accounts->find('contract_loss_expense', $project->company_id);

        return round((float) JournalEntryLine::where(fn ($q) => $q->where('project_id', $project->id)->when($cc, fn ($q) => $q->orWhere('cost_center_id', $cc)))
            ->whereIn('account_id', Account::where('type', 'expense')->when($loss, fn ($q) => $q->where('id', '!=', $loss))->select('id'))
            ->whereHas('journalEntry', fn ($q) => $q->whereIn('status', ['posted', 'reversed'])->when($asOf, fn ($q) => $q->whereDate('date', '<=', $asOf->toDateString())))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) as v')->value('v'), 2);
    }

    /** Rate of the contract currency on a day (today when none); the rate the contract was signed at when none is on file. */
    public function rate(Project $project, ?Carbon $asOf = null): float
    {
        if (! $project->currency_code) {
            return 1.0;
        }
        try {
            return app(ExchangeRates::class)->rate($project->currency_code, $asOf);
        } catch (ValidationException) {
            return (float) $project->exchange_rate > 0 ? (float) $project->exchange_rate : 1.0;
        }
    }

    /**
     * Cost booked for the project per day (same lines as actualCost), oldest first.
     *
     * @return array<string, float> date => amount
     */
    public function costByDate(Project $project): array
    {
        $cc = $project->cost_center_id;
        $loss = $this->accounts->find('contract_loss_expense', $project->company_id);

        return DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.company_id', $project->company_id)->whereIn('e.status', ['posted', 'reversed'])
            ->where(fn ($q) => $q->where('l.project_id', $project->id)->when($cc, fn ($q) => $q->orWhere('l.cost_center_id', $cc)))
            ->whereIn('l.account_id', Account::where('type', 'expense')->when($loss, fn ($q) => $q->where('id', '!=', $loss))->select('id'))
            ->groupBy('e.date')->orderBy('e.date')->selectRaw('e.date as d, SUM(l.debit - l.credit) as v')->get()
            ->mapWithKeys(fn ($row) => [substr((string) $row->d, 0, 10) => (float) $row->v])->all();
    }

    /** The yardstick of cost: the approved budget, else the estimate of the BOQ. */
    public function baseline(Project $project): float
    {
        $budget = (float) (ProjectBudget::where('project_id', $project->id)->where('status', 'approved')->orderByDesc('revision')->value('total') ?? 0);

        return $budget > 0 ? round($budget, 2) : round((float) ProjectBoqItem::where('project_id', $project->id)->where('is_group', false)
            ->selectRaw('COALESCE(SUM(quantity * unit_cost), 0) as v')->value('v'), 2);
    }

    /** Cost expected at completion: never below the yardstick, nor below what is spent plus what is committed today. */
    public function costAtCompletion(Project $project, float $cost): float
    {
        return round(max($this->baseline($project), $cost + $this->commitments($project)['total']), 2);
    }

    public function summary(Project $project): array
    {
        $cc = $project->cost_center_id;
        // Everything the ledger carries for the project, whichever screen booked it: the lines on its cost centre and
        // the lines tagged with the project (purchase invoices, expenses, manual entries, payroll of its cost centre).
        $ledger = fn (string $type) => (float) JournalEntryLine::where(fn ($q) => $q->where('project_id', $project->id)->when($cc, fn ($q) => $q->orWhere('cost_center_id', $cc)))
            ->whereIn('account_id', Account::where('type', $type)->select('id'))
            ->whereHas('journalEntry', fn ($q) => $q->whereIn('status', ['posted', 'reversed']))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) as v')->value('v');

        $revenue = -$ledger('revenue');
        $cost = $this->actualCost($project);

        $estimatedCost = (float) ProjectBoqItem::where('project_id', $project->id)->where('is_group', false)
            ->selectRaw('COALESCE(SUM(quantity * unit_cost), 0) as v')->value('v');
        $approvedVariations = (float) ProjectVariation::where('project_id', $project->id)->where('status', 'approved')->sum('amount');
        $billed = (float) ProgressBilling::where('project_id', $project->id)->where('status', 'approved')->sum('current_value');

        $invoiceIds = ProgressBilling::where('project_id', $project->id)->whereNotNull('invoice_id')->pluck('invoice_id');
        $collected = Invoice::whereIn('id', $invoiceIds)->sumBase('paid_amount') + ($project->currency_code
            ? (float) ProjectAdvance::where('project_id', $project->id)->where('status', 'posted')->selectRaw('COALESCE(SUM((amount + tax_amount) * exchange_rate), 0) as v')->value('v')
            : (float) $project->advance_received * (1 + TaxProfile::rate() / 100));

        // The contract is in its own currency; profit and loss are judged in the base currency, at today's rate.
        $contract = (float) $project->contract_value;
        $rate = $this->rate($project);
        $contractBase = round($contract * $rate, 2);
        $progress = $contract > 0 ? round($billed / $contract * 100, 2) : 0;
        $commitments = $this->commitments($project);
        // Cost at completion: what is spent plus what is already committed, and never less than the estimate of the BOQ.
        // The approved budget, where there is one, is the yardstick; otherwise the estimate of the BOQ.
        $budget = (float) (ProjectBudget::where('project_id', $project->id)->where('status', 'approved')->orderByDesc('revision')->value('total') ?? 0);
        $baseline = $budget > 0 ? $budget : $estimatedCost;
        $forecast = round(max($baseline, $cost + $commitments['total']), 2);
        $provision = (float) ProjectWipEntry::where('project_id', $project->id)->where('status', 'posted')->sum('loss_provision');

        return [
            'contract_value' => $contract,
            'approved_variations' => $approvedVariations,
            'billed_to_date' => $billed,
            'remaining_to_bill' => round($contract - $billed, 2),
            'progress_percent' => $progress,
            'revenue' => round($revenue, 2),
            'actual_cost' => round($cost, 2),
            'estimated_cost' => round($estimatedCost, 2),
            'cost_variance' => round($estimatedCost - $cost, 2),
            'gross_profit' => round($revenue - $cost, 2),
            'margin_percent' => $revenue > 0 ? round(($revenue - $cost) / $revenue * 100, 2) : null,
            'projected_margin' => $contractBase > 0 ? round(($contractBase - $estimatedCost) / $contractBase * 100, 2) : null,
            'advance_open' => round((float) $project->advance_received - (float) $project->advance_recovered, 2),
            'retention_open' => round((float) $project->retention_held - (float) $project->retention_released, 2),
            'collected' => round($collected, 2),
            'committed_orders' => $commitments['orders'],
            'committed_subcontracts' => $commitments['subcontracts'],
            'committed_total' => $commitments['total'],
            'open_orders' => $commitments['open_orders'],
            'forecast_cost' => $forecast,
            'budget_total' => round($budget, 2),
            'forecast_baseline' => round($baseline, 2),
            'forecast_variance' => round($baseline - $forecast, 2),
            'forecast_profit' => round($contractBase - $forecast, 2),
            'kind' => $project->kind ?? 'contract',
            // A joint venture: the books above carry the whole contract; this is what belongs to us.
            'jv_partner' => $project->jv_partner,
            'jv_share' => round($project->share() * 100, 2),
            'our_contract' => round($contractBase * $project->share(), 2),
            'our_gross_profit' => round(($revenue - $cost) * $project->share(), 2),
            'our_forecast_profit' => round(($contractBase - $forecast) * $project->share(), 2),
            'currency' => $project->currency_code,
            'rate' => $rate,
            'contract_value_base' => $contractBase,
            'expected_loss' => $contractBase > 0 ? round(max($forecast - $contractBase, 0), 2) : 0.0,
            'loss_provision' => round($provision, 2),
            'forecast_margin' => $contractBase > 0 ? round(($contractBase - $forecast) / $contractBase * 100, 2) : null,
            'costs_by_category' => ProjectCost::where('project_id', $project->id)->whereNull('cancelled_on')
                ->selectRaw('category, SUM(amount) as total')->groupBy('category')->pluck('total', 'category')
                ->map(fn ($v) => round((float) $v, 2)),
        ];
    }
}
