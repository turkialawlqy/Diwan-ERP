<?php

namespace App\Services\Projects;

use App\Models\Customer;
use App\Models\ProgressBilling;
use App\Models\Project;
use App\Models\ProjectAdvance;
use App\Models\ProjectCost;
use App\Models\ProjectFinanceEvent;
use App\Models\ProjectMilestone;
use App\Models\Subcontract;
use App\Services\Tax\TaxProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cash of a project month by month, in the base currency: what came in and went out so far, and what is expected.
 *
 * So far (from the documents): advances and collections on the project's invoices; payments on its supplier bills
 * (subcontract certificates included), advances to subcontractors, and its direct costs and wages on their dates.
 *
 * Expected: open invoices and bills on their due dates; the work still to bill, spread along the programme and
 * collected collectionDays() after each month's billing (net of advance recovery and retention, with VAT); the cost
 * still to come, spread the same way; and the retention held on both sides at the end of the works.
 */
class ProjectCashFlow
{
    /** Used when neither the project nor its customer says how long the client takes to pay. */
    public const DEFAULT_COLLECTION_DAYS = 30;

    public const MAX_MONTHS = 120;

    public function __construct(protected ProjectReport $report, protected ProjectSchedule $schedule) {}

    /**
     * @return array{months: array<int, array>, sources: array<int, array>, totals: array<string, mixed>, collection_days: int}
     */
    public function overview(Project $project): array
    {
        $today = now()->startOfDay();
        $collectionDays = $this->collectionDays($project);
        $rows = [];      // month => [in, out, in_forecast, out_forecast]
        $sources = [];   // key => [key, direction, actual, forecast]
        $add = function (string $key, string $direction, bool $forecast, $date, float $amount) use (&$rows, &$sources) {
            if (abs($amount) < 0.005) {
                return;
            }
            $month = substr((string) $date, 0, 7);
            $rows[$month] ??= ['in' => 0.0, 'out' => 0.0, 'in_forecast' => 0.0, 'out_forecast' => 0.0];
            $rows[$month][$direction.($forecast ? '_forecast' : '')] += $amount;
            $sources[$key] ??= ['key' => $key, 'direction' => $direction, 'actual' => 0.0, 'forecast' => 0.0];
            $sources[$key][$forecast ? 'forecast' : 'actual'] += $amount;
        };
        $day = fn ($value) => substr((string) $value, 0, 10);
        // Nothing expected lands in the past: what is overdue is expected now.
        $ahead = fn ($value) => $value && $day($value) > $today->toDateString() ? $day($value) : $today->toDateString();

        // ----- So far -----
        foreach (ProjectAdvance::where('project_id', $project->id)->where('status', 'posted')->get(['date', 'amount', 'tax_amount', 'exchange_rate']) as $advance) {
            $add('advances', 'in', false, $day($advance->date), ((float) $advance->amount + (float) $advance->tax_amount) * ((float) $advance->exchange_rate ?: 1));
        }
        $collections = DB::table('payment_allocations as a')->join('customer_payments as p', 'p.id', '=', 'a.customer_payment_id')->join('invoices as i', 'i.id', '=', 'a.invoice_id')
            ->where('i.company_id', $project->company_id)->where('i.project_id', $project->id)->whereNull('p.cancelled_at')
            ->get(['p.payment_date', 'a.amount', 'p.exchange_rate']);
        foreach ($collections as $row) {
            $add('collections', 'in', false, $day($row->payment_date), (float) $row->amount * ((float) $row->exchange_rate ?: 1));
        }
        $payments = DB::table('supplier_payment_allocations as a')->join('supplier_payments as p', 'p.id', '=', 'a.supplier_payment_id')->join('purchase_invoices as i', 'i.id', '=', 'a.purchase_invoice_id')
            ->where('i.company_id', $project->company_id)->where('i.project_id', $project->id)->whereNull('p.cancelled_at')
            ->get(['p.payment_date', 'a.amount', 'p.exchange_rate'])
            // A payment made against one bill directly carries the bill on itself, with no allocation rows.
            ->concat(DB::table('supplier_payments as p')->join('purchase_invoices as i', 'i.id', '=', 'p.purchase_invoice_id')
                ->where('i.company_id', $project->company_id)->where('i.project_id', $project->id)->whereNull('p.cancelled_at')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('supplier_payment_allocations as a')->whereColumn('a.supplier_payment_id', 'p.id'))
                ->get(['p.payment_date', 'p.amount', 'p.exchange_rate']));
        foreach ($payments as $row) {
            $add('supplier_payments', 'out', false, $day($row->payment_date), (float) $row->amount * ((float) $row->exchange_rate ?: 1));
        }
        foreach (ProjectFinanceEvent::where('project_id', $project->id)->where('kind', 'sub_advance')->whereNull('cancelled_at')->get(['date', 'amount']) as $event) {
            $add('sub_advances', 'out', false, $day($event->date), (float) $event->amount);
        }
        // Direct costs paid in cash or accrued (wages and the like) leave on their own date; those on a supplier's
        // account are counted when the bill is paid, and materials from stock were paid for when they were bought.
        $direct = ProjectCost::where('project_id', $project->id)->whereNull('cancelled_on')
            ->where(fn ($q) => $q->where('source', 'payroll')->orWhere(fn ($q) => $q->where('source', 'direct')->where('paid_from', '!=', 'payables')))
            ->get(['date', 'amount', 'vat_amount', 'source']);
        foreach ($direct as $cost) {
            $add($cost->source === 'payroll' ? 'wages' : 'direct_costs', 'out', false, $day($cost->date), (float) $cost->amount + (float) $cost->vat_amount);
        }

        // ----- Expected -----
        foreach (DB::table('invoices')->where('company_id', $project->company_id)->where('project_id', $project->id)->where('remaining_amount', '>', 0.004)->get(['due_date', 'invoice_date', 'remaining_amount', 'exchange_rate']) as $invoice) {
            $add('receivables', 'in', true, $ahead($invoice->due_date ?: $invoice->invoice_date), (float) $invoice->remaining_amount * ((float) $invoice->exchange_rate ?: 1));
        }
        foreach (DB::table('purchase_invoices')->where('company_id', $project->company_id)->where('project_id', $project->id)->where('remaining_amount', '>', 0.004)->get(['due_date', 'invoice_date', 'remaining_amount', 'exchange_rate']) as $bill) {
            $add('payables', 'out', true, $ahead($bill->due_date ?: $bill->invoice_date), (float) $bill->remaining_amount * ((float) $bill->exchange_rate ?: 1));
        }

        $milestones = ProjectMilestone::where('project_id', $project->id)->get();
        $worksEnd = collect([$milestones->max('planned_end'), $project->end_date])->filter()->max();
        $open = ! in_array($project->status, ['completed', 'closed', 'cancelled'], true);
        $rate = $this->report->rate($project);
        $retention = max((float) $project->retention_held - (float) $project->retention_released, 0);

        if ($open) {
            $spread = $this->spread($milestones, $today, $worksEnd ? Carbon::parse($worksEnd) : null);
            $billed = (float) ProgressBilling::where('project_id', $project->id)->where('status', 'approved')->sum('current_value');
            $unbilled = max((float) $project->contract_value - $billed, 0);
            $advanceLeft = max((float) $project->advance_received - (float) $project->advance_recovered, 0);
            $vat = TaxProfile::rate() / 100;
            foreach ($spread as $monthEnd => $share) {
                $value = $unbilled * $share;
                $recovery = min($value * (float) $project->advance_percent / 100, $advanceLeft);
                $advanceLeft -= $recovery;
                $held = $value * (float) $project->retention_percent / 100;
                $retention += $held;
                $add('unbilled', 'in', true, Carbon::parse($monthEnd)->addDays($collectionDays)->toDateString(), (($value - $recovery) * (1 + $vat) - $held) * $rate);
            }
            $cost = $this->report->actualCost($project);
            $toCome = max($this->report->costAtCompletion($project, $cost) - $cost, 0);
            foreach ($spread as $monthEnd => $share) {
                $add('cost_to_come', 'out', true, $monthEnd, $toCome * $share);
            }
        }

        // Retention held from the client: at handover (or the end of the works), in two stages where the contract says so.
        if ($retention > 0.004) {
            $handover = $project->handover_date ?: $worksEnd;
            // What was released already came out of the first stage.
            $first = $project->retention_first_percent !== null
                ? min(max(($retention + (float) $project->retention_released) * (float) $project->retention_first_percent / 100 - (float) $project->retention_released, 0), $retention)
                : $retention;
            $add('retention', 'in', true, $ahead($handover), $first * $rate);
            $add('retention', 'in', true, $ahead($handover ? Carbon::parse($handover)->addDays((int) $project->retention_period_days) : null), ($retention - $first) * $rate);
        }
        $subRetention = (float) Subcontract::where('project_id', $project->id)->selectRaw('COALESCE(SUM(retention_held - retention_released), 0) as v')->value('v');
        $add('sub_retention', 'out', true, $ahead($worksEnd), max($subRetention, 0));

        // ----- Month by month -----
        $months = [];
        $totals = ['received' => 0.0, 'paid' => 0.0, 'expected_in' => 0.0, 'expected_out' => 0.0];
        if ($rows) {
            ksort($rows);
            $cursor = Carbon::parse(min(array_key_first($rows), $today->format('Y-m')).'-01');
            $last = array_key_last($rows);
            $balance = 0.0;
            for ($n = 0; $n < self::MAX_MONTHS && $cursor->format('Y-m') <= $last; $n++) {
                $key = $cursor->format('Y-m');
                $row = $rows[$key] ?? ['in' => 0.0, 'out' => 0.0, 'in_forecast' => 0.0, 'out_forecast' => 0.0];
                $net = $row['in'] - $row['out'] + $row['in_forecast'] - $row['out_forecast'];
                $balance += $net;
                $months[] = ['month' => $key, 'in' => round($row['in'], 2), 'out' => round($row['out'], 2), 'in_forecast' => round($row['in_forecast'], 2), 'out_forecast' => round($row['out_forecast'], 2),
                    'net' => round($net, 2), 'balance' => round($balance, 2), 'future' => $key > $today->format('Y-m')];
                $totals['received'] += $row['in'];
                $totals['paid'] += $row['out'];
                $totals['expected_in'] += $row['in_forecast'];
                $totals['expected_out'] += $row['out_forecast'];
                $cursor->addMonthNoOverflow();
            }
        }
        $lowest = collect($months)->sortBy('balance')->first();
        $totals = array_map(fn ($v) => round($v, 2), $totals);

        return [
            'months' => $months,
            'sources' => array_values(array_map(fn ($s) => ['actual' => round($s['actual'], 2), 'forecast' => round($s['forecast'], 2)] + $s, $sources)),
            'totals' => $totals + [
                'position' => round($totals['received'] - $totals['paid'], 2),
                'final' => round($totals['received'] - $totals['paid'] + $totals['expected_in'] - $totals['expected_out'], 2),
                // The most the project has to be financed with, and when.
                'peak_need' => $lowest && $lowest['balance'] < 0 ? round(-$lowest['balance'], 2) : 0.0,
                'peak_month' => $lowest && $lowest['balance'] < 0 ? $lowest['month'] : null,
            ],
            'collection_days' => $collectionDays,
        ];
    }

    /** Days from billing to collection: the project's own figure, else the customer's payment terms, else the default. */
    public function collectionDays(Project $project): int
    {
        if ($project->collection_days !== null) {
            return (int) $project->collection_days;
        }
        $terms = Customer::whereKey($project->customer_id)->value('payment_terms_days');

        return $terms !== null && (int) $terms > 0 ? (int) $terms : self::DEFAULT_COLLECTION_DAYS;
    }

    /**
     * How the work still to do falls on the months ahead: by what the programme plans from today on; evenly up to the
     * end date when there is no programme left; all in the present month when there is no end date either.
     *
     * @return array<string, float> last day of the month (today for the present month when it is the only one) => share (they add up to 1)
     */
    protected function spread($milestones, Carbon $today, ?Carbon $end): array
    {
        $months = [];
        $cursor = $today->copy()->startOfMonth();
        $until = $end && $end->gt($today) ? $end : $today;
        for ($n = 0; $n < self::MAX_MONTHS && $cursor->lte($until); $n++) {
            $months[] = $cursor->copy()->endOfMonth()->startOfDay();
            $cursor->addMonthNoOverflow();
        }
        $shares = [];
        if ($milestones->isNotEmpty()) {
            $before = $this->schedule->plannedPercent($milestones, $today);
            foreach ($months as $monthEnd) {
                $planned = $this->schedule->plannedPercent($milestones, $monthEnd);
                $shares[$monthEnd->toDateString()] = max($planned - $before, 0);
                $before = max($planned, $before);
            }
        }
        $total = array_sum($shares);
        if ($total <= 0.0001) {
            $shares = [];
            foreach ($months as $monthEnd) {
                $shares[$monthEnd->toDateString()] = 1;
            }
            $total = count($months);
        }

        return array_filter(array_map(fn ($share) => $share / $total, $shares), fn ($share) => $share > 0);
    }
}
