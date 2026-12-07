<?php

namespace App\Services\Projects;

use App\Models\ProgressBilling;
use App\Models\Project;
use App\Models\ProjectBoqItem;
use App\Models\ProjectProgressLog;
use App\Models\ProjectWipEntry;
use App\Services\Accounting\AccountingException;
use App\Services\Accounting\PostingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Revenue by progress. The executed quantity of each BOQ line (work done, certified or not) × its selling rate is
 * the revenue earned; what the approved billings already recognised is subtracted. A positive difference is a
 * contract asset (earned, not yet billed), a negative one a contract liability (billed ahead of the work).
 * The adjustment is posted at a period end and reversed automatically on the next day.
 *
 * A project may instead recognise by cost (cost to cost): the cost booked to the date over the cost expected at
 * completion, applied to the contract value. Either way, when the cost at completion passes the contract value the
 * part of that loss not yet in the books is held as a provision, raised or released with each run (not reversed).
 *
 * Every change of an executed quantity is logged with its date, so the figures of a past period end use the progress
 * and the billings as they stood on that date, not today's.
 */
class ProjectWip
{
    public const METHODS = ['output', 'cost'];

    public function __construct(protected PostingService $posting, protected ProjectReport $report) {}

    /** @param Carbon|null $asOf a period end: progress and billings up to that day (null: as they stand now) */
    public function figures(Project $project, ?Carbon $asOf = null): array
    {
        $items = ProjectBoqItem::where('project_id', $project->id)->where('is_group', false)->get(['id', 'quantity', 'unit_price', 'executed_quantity']);
        $contract = round((float) $items->sum(fn ($i) => (float) $i->quantity * (float) $i->unit_price), 2);
        $executed = $asOf ? $this->executedAsOf($project, $asOf) : null;
        $earned = round((float) $items->sum(fn ($i) => (float) ($executed === null ? $i->executed_quantity : ($executed[$i->id] ?? $i->executed_quantity)) * (float) $i->unit_price), 2);
        $billed = round((float) ProgressBilling::where('project_id', $project->id)->where('status', 'approved')
            ->when($asOf, fn ($q) => $q->whereDate('billing_date', '<=', $asOf->toDateString()))->sum(DB::raw('current_value * COALESCE(exchange_rate, 1)')), 2);
        $method = in_array($project->revenue_method, self::METHODS, true) ? $project->revenue_method : 'output';
        $cost = $this->report->actualCost($project, $asOf);
        $atCompletion = $this->report->costAtCompletion($project, $cost);
        // The books are in the base currency: the contract's figures at the rate of the day (the billings at their own).
        $rate = $this->report->rate($project, $asOf);
        $contract = round($contract * $rate, 2);
        $earned = round($earned * $rate, 2);
        $agreed = (float) $project->contract_value > 0 ? round((float) $project->contract_value * $rate, 2) : $contract;
        if ($method === 'cost') {
            $contract = round($agreed, 2);
            $ratio = $atCompletion > 0 ? min(max($cost, 0) / $atCompletion, 1.0) : 0.0;
            $earned = round($contract * $ratio, 2);
        } else {
            $ratio = $contract > 0 ? min($earned / $contract, 1.0) : 0.0;
        }
        $wip = round($earned - $billed, 2);
        // The loss expected on the whole contract; the share of the work done is already in the books through its cost.
        $expectedLoss = $agreed > 0 ? round(max($atCompletion - $agreed, 0), 2) : 0.0;
        $held = round((float) ProjectWipEntry::where('project_id', $project->id)->where('status', 'posted')
            ->when($asOf, fn ($q) => $q->whereDate('date', '<=', $asOf->toDateString()))->sum('loss_provision'), 2);

        return [
            'method' => $method, 'cost' => $cost, 'cost_at_completion' => $atCompletion,
            'expected_loss' => $expectedLoss, 'loss_required' => round($expectedLoss * (1 - $ratio), 2), 'loss_held' => $held,
            'contract_value' => $contract, 'earned' => $earned, 'billed' => $billed, 'wip' => $wip,
            'percent' => round($ratio * 100, 2),
            'asset' => max($wip, 0.0), 'liability' => max(-$wip, 0.0),
            'posted' => ProjectWipEntry::where('project_id', $project->id)->where('status', 'posted')->latest('date')->first(),
        ];
    }

    /**
     * Executed quantity per BOQ line as of a day: the last one logged on or before it; zero for a line first logged
     * later. Lines never logged (progress entered before the log existed) are left out and keep their present quantity.
     *
     * @return array<int, float>
     */
    protected function executedAsOf(Project $project, Carbon $asOf): array
    {
        $day = $asOf->toDateString();
        $executed = array_fill_keys(ProjectProgressLog::where('project_id', $project->id)->distinct()->pluck('boq_item_id')->all(), 0.0);
        $latest = DB::table('project_progress_logs as l')->where('l.project_id', $project->id)->where('l.date', '<=', $day)
            ->whereRaw('l.date = (select max(m.date) from project_progress_logs m where m.boq_item_id = l.boq_item_id and m.date <= ?)', [$day])
            ->pluck('l.executed_quantity', 'l.boq_item_id');
        foreach ($latest as $itemId => $quantity) {
            $executed[(int) $itemId] = (float) $quantity;
        }

        return $executed;
    }

    /** @param array<int, array{boq_item_id: int, executed_quantity: float}> $lines */
    public function updateProgress(Project $project, array $lines): void
    {
        DB::transaction(function () use ($project, $lines) {
            $today = now()->toDateString();
            // All the lines are read (and locked) in one query, and written back in one statement per 500.
            $ids = array_column($lines, 'boq_item_id');
            $items = ProjectBoqItem::where('project_id', $project->id)->where('is_group', false)->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
            $logged = ProjectProgressLog::whereIn('boq_item_id', $ids)->distinct()->pluck('boq_item_id')->flip();
            $changed = [];
            $logs = [];
            $stamp = ['project_id' => $project->id, 'company_id' => $project->company_id, 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()];
            foreach ($lines as $line) {
                $item = $items->get((int) $line['boq_item_id']);
                if (! $item) {
                    throw ValidationException::withMessages(['lines' => 'أحد البنود لا يخص المشروع.']);
                }
                $executed = round((float) $line['executed_quantity'], 4);
                if ($executed < (float) $item->billed_quantity - 0.0001) {
                    throw ValidationException::withMessages(['lines' => "الكمية المنفذة للبند {$item->code} أقل من المعتمد في المستخلصات ({$item->billed_quantity})."]);
                }
                if ($executed > (float) $item->quantity * (1 + (float) $project->overrun_percent / 100) + 0.0001) {
                    throw ValidationException::withMessages(['lines' => "الكمية المنفذة للبند {$item->code} تتجاوز كمية العقد ({$item->quantity})."]);
                }
                if (abs($executed - (float) $item->executed_quantity) < 0.00005) {
                    continue;
                }
                // The quantity it had until now stands for the days before today, if nothing was logged for them yet.
                $before = $item->updated_at?->toDateString() ?? $today;
                if (! $logged->has($item->id) && (float) $item->executed_quantity != 0.0 && $before !== $today) {
                    $logs[] = ['boq_item_id' => $item->id, 'date' => $before, 'executed_quantity' => (float) $item->executed_quantity] + $stamp;
                }
                $changed[$item->id] = $executed;
                $logs[] = ['boq_item_id' => $item->id, 'date' => $today, 'executed_quantity' => $executed] + $stamp;
            }
            ProjectBoqItem::writeQuantities('executed_quantity', $changed);
            foreach (array_chunk($logs, 500) as $chunk) {
                ProjectProgressLog::upsert($chunk, ['boq_item_id', 'date'], ['executed_quantity', 'created_by', 'updated_at']);
            }

            // Omission variations lower the contract while their original lines stay: the work done may not pass it.
            $ceiling = ProjectBoqItem::omissionCeiling($project->id);
            if ($ceiling !== null) {
                $earned = (float) ProjectBoqItem::where('project_id', $project->id)->where('is_group', false)->get(['executed_quantity', 'unit_price'])
                    ->sum(fn ($i) => round((float) $i->executed_quantity * (float) $i->unit_price, 2));
                if ($earned > $ceiling + 1.0) {
                    throw ValidationException::withMessages(['lines' => 'قيمة الأعمال المنفذة ('.number_format($earned, 2).') تتجاوز قيمة العقد بعد أوامر التغيير بالحذف ('.number_format($ceiling, 2).').']);
                }
            }
        });
    }

    /**
     * The period-end run for every running project; a project already adjusted for the date is counted as failed with its reason.
     *
     * @return array{posted: int, skipped: int, failed: array<int, string>}
     */
    public function postAll(string $date): array
    {
        $result = ['posted' => 0, 'skipped' => 0, 'failed' => []];
        foreach (Project::whereIn('status', ['active', 'on_hold', 'completed'])->orderBy('id')->cursor() as $project) {
            try {
                $this->post($project, $date) ? $result['posted']++ : $result['skipped']++;
            } catch (ValidationException $e) {
                $result['failed'][] = $project->code.': '.collect($e->errors())->flatten()->first();
            } catch (AccountingException $e) {
                $result['failed'][] = $project->code.': '.$e->getMessage();
            }
        }

        return $result;
    }

    /** Post the contract asset / liability at $date; it is reversed on the following day (one adjustment per date). */
    public function post(Project $project, string $date): ?ProjectWipEntry
    {
        return DB::transaction(function () use ($project, $date) {
            $project = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $day = Carbon::parse($date);
            // No client, no contract: nothing is earned or billed, so there is nothing to adjust.
            if ($project->isInternal()) {
                return null;
            }

            if (ProjectWipEntry::where('project_id', $project->id)->whereDate('date', $day->toDateString())->exists()) {
                throw ValidationException::withMessages(['date' => 'رُحِّلت تسوية لهذا التاريخ مسبقًا؛ اختر تاريخ نهاية فترة آخر.']);
            }

            $f = $this->figures($project, $day);
            $provision = round($f['loss_required'] - $f['loss_held'], 2);
            if (abs($f['wip']) < 0.005 && abs($provision) < 0.005) {
                return null;
            }

            $entry = ProjectWipEntry::create(['project_id' => $project->id, 'branch_id' => $project->branch_id, 'date' => $day->toDateString(), 'earned' => $f['earned'], 'billed' => $f['billed'], 'amount' => $f['wip'],
                'method' => $f['method'], 'percent' => $f['percent'], 'loss_provision' => $provision, 'created_by' => auth()->id()]);
            $cc = $project->cost_center_id;
            if (abs($provision) >= 0.005) {
                // Raised or released to what the remaining work is expected to lose; it stays until the next run changes it.
                $this->posting->post([
                    'date' => $day,
                    'reference' => $project->code,
                    'description' => ($provision > 0 ? 'تكوين' : 'رد')." مخصص الخسائر المتوقعة لمشروع {$project->code} حتى {$day->toDateString()}",
                    'source' => $entry,
                    'lines' => $provision > 0
                        ? [['role' => 'contract_loss_expense', 'debit' => $provision, 'cost_center_id' => $cc], ['role' => 'contract_loss_provision', 'credit' => $provision, 'cost_center_id' => $cc]]
                        : [['role' => 'contract_loss_provision', 'debit' => -$provision, 'cost_center_id' => $cc], ['role' => 'contract_loss_expense', 'credit' => -$provision, 'cost_center_id' => $cc]],
                ]);
            }
            if (abs($f['wip']) < 0.005) {
                return $entry;
            }
            $amount = abs($f['wip']);
            $journal = $this->posting->post([
                'date' => $day,
                'reference' => $project->code,
                'description' => "تسوية الإيراد بالإنجاز (WIP) لمشروع {$project->code} حتى {$day->toDateString()}",
                'source' => $entry,
                'lines' => $f['wip'] > 0
                    ? [['role' => 'contract_asset', 'debit' => $amount, 'cost_center_id' => $cc], ['role' => 'contract_revenue', 'credit' => $amount, 'cost_center_id' => $cc]]
                    : [['role' => 'contract_revenue', 'debit' => $amount, 'cost_center_id' => $cc], ['role' => 'contract_liability', 'credit' => $amount, 'cost_center_id' => $cc]],
            ]);
            $this->posting->reverse($journal, $day->copy()->addDay(), "عكس تلقائي - تسوية WIP {$project->code}");

            return $entry;
        });
    }
}
