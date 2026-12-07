<?php

namespace App\Services\Projects;

use App\Models\Payroll;
use App\Models\Project;
use App\Models\ProjectBoqItem;
use App\Models\ProjectCost;
use App\Models\ProjectTimesheet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hours of the employees on the projects. When a month's payroll is approved, each employee's pay (and the employer's
 * GOSI share) is charged to the projects by the hours logged on them, over the hours the month paid for
 * (days worked × HOURS_PER_DAY, or the hours logged when they are more). What is left stays on the employee's own
 * cost centre. The hours of a month whose payroll is approved are closed.
 */
class ProjectTimesheets
{
    public const HOURS_PER_DAY = 8;

    public function __construct(protected ProjectService $projects) {}

    /** @param array<int, array{employee_id: int, hours: float, boq_item_id?: int|null, notes?: string|null}> $rows */
    public function record(Project $project, string $date, array $rows): int
    {
        return DB::transaction(function () use ($project, $date, $rows) {
            $this->projects->assertNotClosed($project);
            $day = Carbon::parse($date)->toDateString();
            $items = ProjectBoqItem::where('project_id', $project->id)->where('is_group', false)->pluck('id')->flip();
            $saved = 0;
            foreach ($rows as $row) {
                $employeeId = (int) $row['employee_id'];
                $hours = round((float) $row['hours'], 2);
                $this->assertOpen($employeeId, $day);
                if (! empty($row['boq_item_id']) && ! $items->has((int) $row['boq_item_id'])) {
                    throw ValidationException::withMessages(['rows' => 'أحد البنود لا يخص المشروع.']);
                }
                $elsewhere = (float) ProjectTimesheet::where('employee_id', $employeeId)->whereDate('date', $day)->where('project_id', '!=', $project->id)->sum('hours');
                if ($hours + $elsewhere > 24.0001) {
                    throw ValidationException::withMessages(['rows' => 'ساعات الموظف في اليوم تتجاوز 24 ساعة مع ما سُجّل له على مشاريع أخرى ('.$elsewhere.').']);
                }
                $existing = ProjectTimesheet::where('project_id', $project->id)->where('employee_id', $employeeId)->whereDate('date', $day)->first();
                $values = ['hours' => $hours, 'boq_item_id' => $row['boq_item_id'] ?? null ?: null, 'notes' => $row['notes'] ?? null];
                $existing ? $existing->update($values) : ProjectTimesheet::create($values + ['project_id' => $project->id, 'employee_id' => $employeeId, 'date' => $day, 'created_by' => auth()->id()]);
                $saved++;
            }

            return $saved;
        });
    }

    public function delete(ProjectTimesheet $timesheet): void
    {
        $this->assertOpen((int) $timesheet->employee_id, $timesheet->date->toDateString());
        $timesheet->delete();
    }

    /** The hours of a month whose payroll (with this employee in it) is approved are part of what was posted. */
    public function assertOpen(int $employeeId, string $day): void
    {
        $date = Carbon::parse($day);
        $closed = Payroll::withoutGlobalScope('branch')->whereIn('status', ['approved', 'paid'])->where('year', $date->year)->where('month', $date->month)
            ->whereHas('items', fn ($q) => $q->where('employee_id', $employeeId))->exists();
        if ($closed) {
            throw ValidationException::withMessages(['rows' => "مسير رواتب {$date->month}/{$date->year} معتمد؛ ألغِ اعتماده أولاً لتعديل ساعات هذا الشهر."]);
        }
    }

    /**
     * For each payroll item with hours on projects in the payroll's month, its shares:
     * item id => [ ['project_id', 'cost_center_id', 'boq_item_id', 'hours', 'ratio'], ... ] (ratios add up to 1 at most).
     * Read without the branch limit of whoever approves: the hours count wherever the project is.
     *
     * @return array<int, array<int, array>>
     */
    public function shares(Payroll $payroll): array
    {
        $items = $payroll->items->keyBy('employee_id');
        if ($items->isEmpty()) {
            return [];
        }
        $from = Carbon::create($payroll->year, $payroll->month, 1);
        $rows = DB::table('project_timesheets as t')->join('projects as p', 'p.id', '=', 't.project_id')
            ->where('t.company_id', $payroll->company_id)->whereNull('p.deleted_at')
            ->whereBetween('t.date', [$from->toDateString(), $from->copy()->endOfMonth()->toDateString()])
            ->whereIn('t.employee_id', $items->keys()->all())
            ->groupBy('t.employee_id', 't.project_id', 'p.cost_center_id', 't.boq_item_id')
            ->selectRaw('t.employee_id, t.project_id, p.cost_center_id, t.boq_item_id, SUM(t.hours) as hours')
            ->orderBy('t.project_id')->orderBy('t.boq_item_id')->get()->groupBy('employee_id');

        $shares = [];
        foreach ($rows as $employeeId => $lines) {
            $item = $items[$employeeId];
            $logged = (float) $lines->sum('hours');
            $paid = max($logged, (float) $item->days_worked * self::HOURS_PER_DAY);
            if ($paid <= 0) {
                continue;
            }
            $shares[$item->id] = $lines->map(fn ($l) => ['project_id' => (int) $l->project_id, 'cost_center_id' => $l->cost_center_id ? (int) $l->cost_center_id : null,
                'boq_item_id' => $l->boq_item_id ? (int) $l->boq_item_id : null, 'hours' => (float) $l->hours, 'ratio' => (float) $l->hours / $paid])->all();
        }

        return $shares;
    }

    /**
     * Keep the projects' cost registers in step with what the payroll charged them.
     *
     * @param  array<string, array{project_id: int, boq_item_id: int|null, hours: float, amount: float}>  $charges
     */
    public function registerCosts(Payroll $payroll, string $date, array $charges): void
    {
        $this->forgetCosts($payroll);
        foreach ($charges as $charge) {
            if ($charge['amount'] <= 0) {
                continue;
            }
            ProjectCost::create(['project_id' => $charge['project_id'], 'boq_item_id' => $charge['boq_item_id'], 'category' => 'labour', 'source' => 'payroll',
                'reference' => $payroll->payroll_number, 'date' => $date, 'description' => "رواتب {$payroll->month}/{$payroll->year} بساعات العمل ({$charge['hours']} ساعة)",
                'quantity' => $charge['hours'], 'unit_cost' => $charge['hours'] > 0 ? round($charge['amount'] / $charge['hours'], 4) : 0, 'amount' => $charge['amount'], 'created_by' => auth()->id()]);
        }
    }

    public function forgetCosts(Payroll $payroll): void
    {
        ProjectCost::withoutGlobalScope('branch')->where('source', 'payroll')->where('reference', $payroll->payroll_number)->get()->each->delete();
    }
}
