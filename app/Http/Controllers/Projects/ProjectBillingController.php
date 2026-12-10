<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\ProgressBilling;
use App\Models\Project;
use App\Services\Projects\ProjectService;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ProjectBillingController extends Controller
{
    public function __construct(protected ProjectService $projects) {}

    public function store(Request $request, Project $project)
    {
        $validated = $this->validated($request);
        $billing = $this->projects->draftBilling($project, $validated, $validated['lines'] ?? []);

        return redirect()->route('projects.billings.show', [$project->id, $billing->id])->with('success', "تم إعداد المستخلص {$billing->number} كمسودة");
    }

    /** A draft is written again with new quantities, deductions and dates; it keeps its number. */
    public function update(Request $request, Project $project, ProgressBilling $billing)
    {
        abort_unless((int) $billing->project_id === (int) $project->id, 404);
        $validated = $this->validated($request);
        $this->projects->draftBilling($project, $validated, $validated['lines'] ?? [], $billing);

        return redirect()->route('projects.billings.show', [$project->id, $billing->id])->with('success', 'تم تعديل مسودة المستخلص');
    }

    protected function validated(Request $request): array
    {
        return $request->validate([
            'billing_date' => 'required|date',
            'exchange_rate' => 'nullable|numeric|gt:0|max:100000',
            'period_from' => 'nullable|date',
            'period_to' => 'nullable|date|after_or_equal:period_from',
            'notes' => 'nullable|string|max:2000',
            'materials_on_site' => 'nullable|numeric|min:0',
            'is_final' => 'nullable|boolean',
            'deductions' => 'nullable|array|max:20',
            'deductions.*.kind' => 'required|in:penalty,other',
            'deductions.*.description' => 'required|string|max:255',
            'deductions.*.amount' => 'required|numeric|gt:0',
            'lines' => 'nullable|array|max:5000',
            'lines.*.boq_item_id' => 'required|integer',
            'lines.*.current_quantity' => 'required|numeric|min:0',
        ]);
    }

    public function show(Project $project, ProgressBilling $billing)
    {
        abort_unless((int) $billing->project_id === (int) $project->id, 404);

        return Inertia::render('Projects/Billing', [
            'project' => $project->load('customer:id,name,tax_number'),
            'billing' => $billing->load(['deductionLines', 'items.boqItem', 'invoice:id,invoice_number,zatca_status,zatca_qr,total']),
            'company' => app(TenantManager::class)->getCompany()?->only(['name', 'tax_number']),
        ]);
    }

    public function approve(Project $project, ProgressBilling $billing)
    {
        abort_unless((int) $billing->project_id === (int) $project->id, 404);
        $invoice = $this->projects->approveBilling($billing);

        return back()->with('success', "تم اعتماد المستخلص وإصدار الفاتورة الضريبية {$invoice->invoice_number}");
    }

    public function destroy(Project $project, ProgressBilling $billing)
    {
        abort_unless((int) $billing->project_id === (int) $project->id && $billing->status === 'draft', 404);
        $billing->items()->delete();
        $billing->delete();

        return redirect()->route('projects.show', $project->id)->with('success', 'تم حذف مسودة المستخلص');
    }
}
