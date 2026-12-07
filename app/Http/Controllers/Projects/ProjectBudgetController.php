<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Services\Projects\ProjectBudgets;
use Illuminate\Http\Request;

/** Revisions of a project's cost budget. The project comes through its branch scope. */
class ProjectBudgetController extends Controller
{
    public function __construct(protected ProjectBudgets $budgets) {}

    public function store(Request $request, Project $project)
    {
        $budget = $this->budgets->draft($project, $this->validated($request));

        return back()->with('success', "حُفظت مراجعة الموازنة رقم {$budget->revision} مسودةً بانتظار الاعتماد");
    }

    public function update(Request $request, Project $project, ProjectBudget $budget)
    {
        abort_unless((int) $budget->project_id === (int) $project->id, 404);
        $this->budgets->update($budget, $this->validated($request));

        return back()->with('success', 'تم تحديث مسودة الموازنة');
    }

    public function approve(Project $project, ProjectBudget $budget)
    {
        abort_unless((int) $budget->project_id === (int) $project->id, 404);
        $this->budgets->approve($budget);

        return back()->with('success', "اعتُمدت مراجعة الموازنة رقم {$budget->revision} وأصبحت السارية");
    }

    public function destroy(Project $project, ProjectBudget $budget)
    {
        abort_unless((int) $budget->project_id === (int) $project->id, 404);
        $this->budgets->delete($budget);

        return back()->with('success', 'حُذفت مسودة الموازنة');
    }

    protected function validated(Request $request): array
    {
        return $request->validate([
            'date' => 'required|date',
            'notes' => 'nullable|string|max:1000',
            'lines' => 'required|array|min:1|max:20',
            'lines.*.category' => 'required|in:'.implode(',', ProjectBudget::CATEGORIES),
            'lines.*.amount' => 'required|numeric|min:0',
            'lines.*.notes' => 'nullable|string|max:500',
        ]);
    }
}
