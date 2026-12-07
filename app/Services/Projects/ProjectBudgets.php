<?php

namespace App\Services\Projects;

use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectCost;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The cost budget of a project by type of cost. A revision is drafted (starting from the one in force), approved by
 * somebody other than its author, and from then on it is the budget the actual cost is measured against.
 */
class ProjectBudgets
{
    /** @param  array  $data  date, notes?, lines: [category => amount] or [[category, amount, notes?]] */
    public function draft(Project $project, array $data): ProjectBudget
    {
        return DB::transaction(function () use ($project, $data) {
            Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            if (ProjectBudget::where('project_id', $project->id)->where('status', 'draft')->exists()) {
                throw ValidationException::withMessages(['budget' => 'توجد مراجعة موازنة مسودة لهذا المشروع؛ اعتمدها أو احذفها أولاً.']);
            }
            $budget = ProjectBudget::create([
                'project_id' => $project->id,
                'revision' => (int) ProjectBudget::where('project_id', $project->id)->max('revision') + 1,
                'date' => $data['date'], 'status' => 'draft', 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            $this->writeLines($budget, $data['lines'] ?? []);

            return $budget->fresh('lines');
        });
    }

    public function update(ProjectBudget $budget, array $data): ProjectBudget
    {
        return DB::transaction(function () use ($budget, $data) {
            $budget = ProjectBudget::whereKey($budget->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($budget);
            $budget->update(['date' => $data['date'], 'notes' => $data['notes'] ?? null]);
            $budget->lines()->delete();
            $this->writeLines($budget, $data['lines'] ?? []);

            return $budget->fresh('lines');
        });
    }

    public function approve(ProjectBudget $budget): void
    {
        DB::transaction(function () use ($budget) {
            $budget = ProjectBudget::whereKey($budget->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($budget);
            $user = auth()->user();
            if ($user && $budget->created_by && (int) $budget->created_by === (int) $user->id && ! $user->isCompanyOwner()) {
                throw ValidationException::withMessages(['approval' => 'لا يمكنك اعتماد مراجعة موازنة قمت بإعدادها؛ يعتمدها مستخدم آخر له الصلاحية.']);
            }
            if ((float) $budget->total <= 0) {
                throw ValidationException::withMessages(['budget' => 'الموازنة بلا مبالغ.']);
            }
            $budget->update(['status' => 'approved', 'approved_by' => auth()->id(), 'approved_at' => now()]);
        });
    }

    public function delete(ProjectBudget $budget): void
    {
        DB::transaction(function () use ($budget) {
            $budget = ProjectBudget::whereKey($budget->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($budget);
            $budget->lines()->delete();
            $budget->delete();
        });
    }

    /** The budget in force: the approved revision with the highest number. */
    public function current(Project $project): ?ProjectBudget
    {
        return ProjectBudget::with('lines')->where('project_id', $project->id)->where('status', 'approved')->orderByDesc('revision')->first();
    }

    /**
     * Budget against the recorded cost, per type of cost.
     *
     * @return array{revision: int|null, total_budget: float, total_actual: float, rows: array<int, array>}
     */
    public function comparison(Project $project): array
    {
        $current = $this->current($project);
        $budget = $current ? $current->lines->pluck('amount', 'category')->map(fn ($v) => (float) $v) : collect();
        $actual = ProjectCost::where('project_id', $project->id)->whereNull('cancelled_on')->groupBy('category')
            ->selectRaw('category, SUM(amount) as v')->pluck('v', 'category')->map(fn ($v) => (float) $v);

        $rows = [];
        foreach (array_unique([...ProjectBudget::CATEGORIES, ...$actual->keys()->all()]) as $category) {
            $b = round((float) ($budget[$category] ?? 0), 2);
            $a = round((float) ($actual[$category] ?? 0), 2);
            $rows[] = ['category' => $category, 'budget' => $b, 'actual' => $a, 'variance' => round($b - $a, 2), 'used_percent' => $b > 0 ? round($a / $b * 100, 1) : null];
        }

        return ['revision' => $current?->revision, 'total_budget' => round((float) $budget->sum(), 2), 'total_actual' => round((float) $actual->sum(), 2), 'rows' => $rows];
    }

    protected function writeLines(ProjectBudget $budget, array $lines): void
    {
        $total = 0.0;
        foreach ($lines as $key => $line) {
            $category = is_array($line) ? ($line['category'] ?? $key) : $key;
            $amount = round((float) (is_array($line) ? ($line['amount'] ?? 0) : $line), 2);
            if (! in_array($category, ProjectBudget::CATEGORIES, true) || $amount <= 0) {
                continue;
            }
            $budget->lines()->updateOrCreate(['category' => $category], ['amount' => $amount, 'notes' => is_array($line) ? ($line['notes'] ?? null) : null]);
            $total += $amount;
        }
        $budget->update(['total' => round((float) $budget->lines()->sum('amount'), 2)]);
    }

    protected function assertDraft(ProjectBudget $budget): void
    {
        if ($budget->status !== 'draft') {
            throw ValidationException::withMessages(['budget' => 'المراجعة معتمدة؛ أي تغيير يكون بمراجعة جديدة.']);
        }
    }
}
