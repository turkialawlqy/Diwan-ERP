<?php

namespace App\Services\Projects;

use App\Models\Project;
use App\Models\ProjectBoqItem;
use App\Models\ProjectMilestone;
use App\Models\ProjectProgressLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The programme of a project and its S-curve. Planned progress is each stage's weight spread evenly between its
 * planned dates; actual progress is the value of the work executed on the BOQ as it was logged day by day (or, for a
 * project without a priced BOQ, the stages' own percentages, known for today only). Cost comes from the ledger.
 */
class ProjectSchedule
{
    public const MAX_MONTHS = 120;

    public function __construct(protected ProjectReport $report) {}

    /** Replace the programme by the rows given (rows with an id are kept and updated, the others added, the rest removed). */
    public function save(Project $project, array $rows): void
    {
        DB::transaction(function () use ($project, $rows) {
            $existing = ProjectMilestone::where('project_id', $project->id)->lockForUpdate()->get()->keyBy('id');
            $kept = [];
            foreach (array_values($rows) as $n => $row) {
                $progress = round((float) ($row['progress_percent'] ?? 0), 2);
                $actualEnd = $row['actual_end'] ?? null;
                if (Carbon::parse($row['planned_end'])->lt(Carbon::parse($row['planned_start']))) {
                    throw ValidationException::withMessages(['milestones' => "المرحلة «{$row['name']}»: النهاية المخططة قبل البداية."]);
                }
                if ($actualEnd && ! empty($row['actual_start']) && Carbon::parse($actualEnd)->lt(Carbon::parse($row['actual_start']))) {
                    throw ValidationException::withMessages(['milestones' => "المرحلة «{$row['name']}»: الانتهاء الفعلي قبل البدء الفعلي."]);
                }
                if ($actualEnd && empty($row['actual_start'])) {
                    throw ValidationException::withMessages(['milestones' => "المرحلة «{$row['name']}»: أدخل تاريخ البدء الفعلي قبل تاريخ الانتهاء الفعلي."]);
                }
                $values = [
                    'name' => $row['name'], 'sort' => $n, 'planned_start' => $row['planned_start'], 'planned_end' => $row['planned_end'],
                    'weight' => round((float) ($row['weight'] ?? 1), 2), 'actual_start' => $row['actual_start'] ?? null, 'actual_end' => $actualEnd,
                    // A stage that has its actual end is done.
                    'progress_percent' => $actualEnd ? 100 : $progress, 'notes' => $row['notes'] ?? null,
                ];
                $milestone = ! empty($row['id']) ? $existing->get((int) $row['id']) : null;
                if ($milestone) {
                    $milestone->update($values);
                    $kept[] = $milestone->id;
                } else {
                    $kept[] = ProjectMilestone::create($values + ['project_id' => $project->id])->id;
                }
            }
            ProjectMilestone::where('project_id', $project->id)->whereNotIn('id', $kept)->delete();
        });
    }

    /** Planned progress (0–100) of the programme on a day. */
    public function plannedPercent($milestones, Carbon $day): float
    {
        $total = (float) $milestones->sum('weight');
        if ($total <= 0) {
            return 0.0;
        }
        $done = 0.0;
        foreach ($milestones as $m) {
            $span = max($m->planned_start->diffInDays($m->planned_end), 0) + 1;   // both days count
            $elapsed = $day->lt($m->planned_start) ? 0 : min($m->planned_start->diffInDays($day) + 1, $span);
            $done += (float) $m->weight * $elapsed / $span;
        }

        return round($done / $total * 100, 2);
    }

    /**
     * The programme with its curve and indicators.
     *
     * @return array{milestones: mixed, points: array<int, array>, planned_percent: float, actual_percent: float, spi: float|null, cpi: float|null, delayed: int, basis: string}
     */
    public function overview(Project $project): array
    {
        $milestones = ProjectMilestone::where('project_id', $project->id)->orderBy('sort')->orderBy('id')->get();
        $today = now()->startOfDay();

        $items = ProjectBoqItem::where('project_id', $project->id)->where('is_group', false)->where('quantity', '>', 0)->get(['id', 'quantity', 'unit_price', 'executed_quantity']);
        $contract = (float) $items->sum(fn ($i) => (float) $i->quantity * (float) $i->unit_price);
        $byBoq = $contract > 0;
        $weights = (float) $milestones->sum('weight');
        $stagesPercent = $weights > 0 ? round((float) $milestones->sum(fn ($m) => (float) $m->weight * (float) $m->progress_percent) / $weights, 2) : 0.0;

        // Executed quantity per line as it moved: lines never logged keep their present quantity throughout.
        $logs = $byBoq ? ProjectProgressLog::where('project_id', $project->id)->orderBy('date')->orderBy('id')->get(['boq_item_id', 'date', 'executed_quantity']) : collect();
        $price = $items->pluck('unit_price', 'id')->map(fn ($v) => (float) $v);
        $state = $items->pluck('executed_quantity', 'id')->map(fn ($v) => (float) $v)->all();
        foreach ($logs->pluck('boq_item_id')->unique() as $id) {
            if (isset($state[$id])) {
                $state[$id] = 0.0;
            }
        }
        $pointer = 0;
        $list = $logs->values();
        $earnedOn = function (Carbon $day) use (&$state, &$pointer, $list, $price, $contract) {
            while ($pointer < $list->count() && Carbon::parse($list[$pointer]->date)->lte($day)) {
                if (isset($state[$list[$pointer]->boq_item_id])) {
                    $state[$list[$pointer]->boq_item_id] = (float) $list[$pointer]->executed_quantity;
                }
                $pointer++;
            }
            $earned = 0.0;
            foreach ($state as $id => $quantity) {
                $earned += $quantity * ($price[$id] ?? 0);
            }

            return round(min($earned / $contract * 100, 100), 2);
        };

        // Cost booked per day (ledger), accumulated month by month.
        $costs = $this->report->costByDate($project);

        $start = collect([$milestones->min('planned_start'), $project->start_date])->filter()->min();
        $end = collect([$milestones->max('planned_end'), $project->end_date, $today])->filter()->max();
        $points = [];
        if ($start && $milestones->isNotEmpty()) {
            $cursor = Carbon::parse($start)->startOfMonth();
            $cost = 0.0;
            for ($n = 0; $n < self::MAX_MONTHS && $cursor->lte($end); $n++) {
                $monthEnd = $cursor->copy()->endOfMonth()->startOfDay();
                $past = $monthEnd->lte($today) || $cursor->isSameMonth($today);
                $asOf = $monthEnd->lte($today) ? $monthEnd : $today;
                foreach ($costs as $date => $amount) {
                    if ($date <= $asOf->toDateString()) {
                        $cost += $amount;
                        unset($costs[$date]);
                    }
                }
                $points[] = [
                    'month' => $cursor->format('Y-m'),
                    'planned' => $this->plannedPercent($milestones, $monthEnd),
                    'actual' => ! $past ? null : ($byBoq ? $earnedOn($asOf) : ($cursor->isSameMonth($today) ? $stagesPercent : null)),
                    'cost' => $past ? round($cost, 2) : null,
                ];
                $cursor->addMonthNoOverflow();
            }
        }

        $planned = $milestones->isNotEmpty() ? $this->plannedPercent($milestones, $today) : 0.0;
        $actual = $byBoq ? round(min((float) $items->sum(fn ($i) => (float) $i->executed_quantity * (float) $i->unit_price) / $contract * 100, 100), 2) : $stagesPercent;
        $spent = $this->report->actualCost($project);
        $budget = $this->report->baseline($project);
        // Earned value against planned value (schedule) and against cost (both measured on the cost yardstick).
        $earnedValue = $budget * $actual / 100;

        return [
            'milestones' => $milestones,
            'points' => $points,
            'basis' => $byBoq ? 'boq' : 'stages',
            'planned_percent' => $planned,
            'actual_percent' => $actual,
            'spi' => $planned > 0 ? round($actual / $planned, 2) : null,
            'cpi' => $spent > 0 && $budget > 0 ? round($earnedValue / $spent, 2) : null,
            'delayed' => $milestones->filter(fn ($m) => ! $m->actual_end && $m->planned_end->lt($today))->count(),
        ];
    }
}
