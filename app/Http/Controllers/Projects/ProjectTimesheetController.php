<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectTimesheet;
use App\Services\Projects\ProjectTimesheets;
use Illuminate\Http\Request;

class ProjectTimesheetController extends Controller
{
    public function __construct(protected ProjectTimesheets $timesheets) {}

    public function store(Request $request, Project $project)
    {
        $v = $request->validate([
            'date' => 'required|date',
            'rows' => 'required|array|min:1|max:500',
            'rows.*.employee_id' => 'required|distinct|tenant_exists:employees,id',
            'rows.*.hours' => 'required|numeric|gt:0|max:24',
            'rows.*.boq_item_id' => 'nullable|integer',
            'rows.*.notes' => 'nullable|string|max:255',
        ], ['rows.*.employee_id.distinct' => 'الموظف مكرر في القائمة.', 'rows.*.employee_id.required' => 'اختر الموظف.']);
        $saved = $this->timesheets->record($project, $v['date'], $v['rows']);

        return back()->with('success', "سُجّلت ساعات {$saved} موظفًا على المشروع");
    }

    public function destroy(Project $project, ProjectTimesheet $timesheet)
    {
        abort_unless((int) $timesheet->project_id === (int) $project->id, 404);
        $this->timesheets->delete($timesheet);

        return back()->with('success', 'حُذف سجل الساعات');
    }
}
