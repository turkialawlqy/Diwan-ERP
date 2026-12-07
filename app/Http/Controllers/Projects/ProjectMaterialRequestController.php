<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectMaterialRequest;
use App\Services\Projects\ProjectMaterialRequests;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Site material requests of a project: raise, approve or reject, issue from the warehouse, send to purchasing, close. */
class ProjectMaterialRequestController extends Controller
{
    public function __construct(protected ProjectMaterialRequests $requests) {}

    public function store(Request $request, Project $project)
    {
        $created = $this->requests->record($project, $request->validate([
            'date' => 'required|date',
            'required_date' => 'nullable|date|after_or_equal:date',
            'notes' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1|max:500',
            'lines.*.product_id' => 'required|tenant_exists:products,id',
            'lines.*.quantity' => 'required|numeric|gt:0',
            // A billable line of this project's own BOQ.
            'lines.*.boq_item_id' => ['nullable', 'integer', Rule::exists('project_boq_items', 'id')->where(fn ($q) => $q->where('project_id', $project->id)->where('is_group', false))],
            'lines.*.notes' => 'nullable|string|max:500',
        ]));

        return back()->with('success', "سُجّل طلب المواد {$created->number}");
    }

    public function decide(Request $request, Project $project, ProjectMaterialRequest $materialRequest)
    {
        $this->own($project, $materialRequest);
        $v = $request->validate(['decision' => 'required|in:approve,reject', 'reason' => 'nullable|string|max:1000']);
        $this->requests->decide($materialRequest, $v['decision'] === 'approve', $v['reason'] ?? null);

        return back()->with('success', $v['decision'] === 'approve' ? 'اعتُمد طلب المواد' : 'رُفض طلب المواد');
    }

    public function issue(Request $request, Project $project, ProjectMaterialRequest $materialRequest)
    {
        $this->own($project, $materialRequest);
        $v = $request->validate([
            'date' => 'required|date',
            'warehouse_id' => 'nullable|tenant_exists:warehouses,id',
            'lines' => 'required|array|min:1|max:500',
            'lines.*.item_id' => 'required|integer',
            'lines.*.quantity' => 'required|numeric|min:0',
        ]);
        $value = $this->requests->issue($materialRequest, $v, $v['lines']);

        return back()->with('success', 'صُرفت مواد بقيمة '.number_format($value, 2));
    }

    public function purchase(Project $project, ProjectMaterialRequest $materialRequest)
    {
        $this->own($project, $materialRequest);
        $purchase = $this->requests->toPurchase($materialRequest);

        return back()->with('success', "أُنشئ طلب الشراء {$purchase->request_number} بالكميات الناقصة");
    }

    public function close(Project $project, ProjectMaterialRequest $materialRequest)
    {
        $this->own($project, $materialRequest);
        $this->requests->close($materialRequest);

        return back()->with('success', 'أُغلق طلب المواد');
    }

    protected function own(Project $project, ProjectMaterialRequest $materialRequest): void
    {
        abort_unless((int) $materialRequest->project_id === (int) $project->id, 404);
    }
}
