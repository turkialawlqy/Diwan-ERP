<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectClaim;
use App\Services\Projects\ProjectClaims;
use Illuminate\Http\Request;

class ProjectClaimController extends Controller
{
    public function __construct(protected ProjectClaims $claims) {}

    public function store(Request $request, Project $project)
    {
        $claim = $this->claims->record($project, $request->validate([
            'date' => 'required|date',
            'title' => 'required|string|max:255',
            'details' => 'nullable|string|max:5000',
            'amount' => 'nullable|numeric|min:0',
            'time_days' => 'nullable|integer|min:0|max:3650',
        ]));

        return back()->with('success', "سُجّلت المطالبة {$claim->number}");
    }

    public function decide(Request $request, Project $project, ProjectClaim $claim)
    {
        abort_unless((int) $claim->project_id === (int) $project->id, 404);
        $this->claims->decide($claim, $request->validate([
            'status' => 'required|in:accepted,rejected',
            'decided_on' => 'required|date',
            'approved_amount' => 'nullable|numeric|min:0',
            'approved_days' => 'nullable|integer|min:0|max:3650',
            'decision_notes' => 'nullable|string|max:1000',
        ]));

        return back()->with('success', 'سُجّل رد العميل على المطالبة');
    }

    public function convert(Project $project, ProjectClaim $claim)
    {
        abort_unless((int) $claim->project_id === (int) $project->id, 404);
        $variation = $this->claims->convert($claim);

        return back()->with('success', "حُوِّلت المطالبة إلى أمر التغيير {$variation->number} (مسودة بانتظار الاعتماد)");
    }
}
