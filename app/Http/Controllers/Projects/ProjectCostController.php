<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Subcontract;
use App\Models\SubcontractCertificate;
use App\Models\SubcontractCertificateDeduction;
use App\Rules\BranchBox;
use App\Services\Projects\ProjectService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Materials, direct costs and subcontracts of a project.
 */
class ProjectCostController extends Controller
{
    public function __construct(protected ProjectService $projects) {}

    public function materials(Request $request, Project $project)
    {
        $validated = $request->validate([
            'direction' => 'required|in:issue,return',
            'date' => 'required|date',
            'warehouse_id' => 'nullable|tenant_exists:warehouses,id',
            'reference' => 'nullable|string|max:50',
            'lines' => 'required|array|min:1|max:500',
            'lines.*.product_id' => 'required|tenant_exists:products,id',
            'lines.*.quantity' => 'required|numeric|gt:0',
            'lines.*.boq_item_id' => ['nullable', 'integer', $this->boqItemOf($project)],
        ]);

        $value = $this->projects->moveMaterials($project, $validated, $validated['lines'], $validated['direction'] === 'return');

        return back()->with('success', ($validated['direction'] === 'return' ? 'تم إرجاع مواد بقيمة ' : 'تم صرف مواد بقيمة ').number_format($value, 2));
    }

    public function store(Request $request, Project $project)
    {
        $this->projects->recordCost($project, $request->validate([
            'date' => 'required|date',
            'category' => 'required|in:labour,equipment,other',
            'description' => 'required|string|max:500',
            'amount' => 'required|numeric|gt:0',
            'vat_amount' => 'nullable|numeric|min:0',
            'quantity' => 'nullable|numeric|min:0',
            'unit_cost' => 'nullable|numeric|min:0',
            'paid_from' => 'required|in:cash,bank_transfer,payables,accrued',
            'supplier_id' => 'nullable|required_if:paid_from,payables|tenant_exists:suppliers,id',
            'bank_account_id' => ['nullable', BranchBox::of($project->branch_id)],
            'fixed_asset_id' => 'nullable|tenant_exists:fixed_assets,id',
            'boq_item_id' => ['nullable', 'integer', $this->boqItemOf($project)],
            'reference' => 'nullable|string|max:50',
        ]));

        return back()->with('success', 'تم تسجيل التكلفة على المشروع');
    }

    /** A cost is charged to a billable line of this project's own BOQ, never another project's. */
    protected function boqItemOf(Project $project): Exists
    {
        return Rule::exists('project_boq_items', 'id')->where(fn ($q) => $q->where('project_id', $project->id)->where('is_group', false));
    }

    public function storeSubcontract(Request $request, Project $project)
    {
        $subcontract = $this->projects->createSubcontract($project, $request->validate([
            'supplier_id' => 'required|tenant_exists:suppliers,id',
            'scope' => 'required|string|max:1000',
            'contract_value' => 'required|numeric|gt:0',
            'retention_percent' => 'nullable|numeric|min:0|max:100',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
        ]));

        return back()->with('success', "تم تسجيل عقد الباطن {$subcontract->number}");
    }

    public function updateSubcontract(Request $request, Subcontract $subcontract)
    {
        $this->projects->updateSubcontract($subcontract, $request->validate([
            'scope' => 'required|string|max:1000',
            'retention_percent' => 'nullable|numeric|min:0|max:100',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]));

        return back()->with('success', 'تم تحديث عقد الباطن');
    }

    public function subcontractAddendum(Request $request, Subcontract $subcontract)
    {
        $addendum = $this->projects->addSubcontractAddendum($subcontract, $request->validate([
            'date' => 'required|date',
            'description' => 'required|string|max:1000',
            'amount' => 'required|numeric',
            'new_end_date' => 'nullable|date',
        ]));

        return back()->with('success', "سُجّل الملحق رقم {$addendum->sequence} وأصبحت قيمة العقد ".number_format((float) $subcontract->fresh()->contract_value, 2));
    }

    public function terminateSubcontract(Request $request, Subcontract $subcontract)
    {
        $v = $request->validate(['date' => 'required|date', 'reason' => 'required|string|min:3|max:500', 'status' => 'required|in:completed,terminated']);
        $this->projects->terminateSubcontract($subcontract, $v['date'], $v['reason'], $v['status']);

        return back()->with('success', $v['status'] === 'completed' ? 'أُقفل عقد الباطن كمكتمل' : 'أُنهي عقد الباطن');
    }

    public function subcontractAdvance(Request $request, Subcontract $subcontract)
    {
        $this->projects->paySubcontractAdvance($subcontract, $request->validate([
            'date' => 'required|date',
            'amount' => 'required|numeric|gt:0',
            'payment_method' => 'required|in:cash,bank_transfer,cheque',
            'bank_account_id' => ['nullable', BranchBox::of(fn () => $subcontract->project?->branch_id)],
        ]));

        return back()->with('success', 'تم صرف الدفعة المقدمة لمقاول الباطن');
    }

    public function certify(Request $request, Subcontract $subcontract)
    {
        $certificate = $this->projects->draftCertificate($subcontract, $request->validate([
            'date' => 'required|date',
            'cumulative_value' => 'required|numeric|gt:0',
            'vat_rate' => 'nullable|numeric|min:0|max:100',
            'supplier_invoice_number' => 'nullable|string|max:50',
            'deductions' => 'nullable|array|max:30',
            'deductions.*.kind' => 'required|in:'.implode(',', SubcontractCertificateDeduction::KINDS),
            'deductions.*.description' => 'required|string|max:500',
            'deductions.*.amount' => 'required|numeric|gt:0',
        ], ['deductions.*.description.required' => 'اكتب بيان كل استقطاع.', 'deductions.*.amount.gt' => 'مبلغ الاستقطاع يجب أن يكون أكبر من صفر.']));

        return back()->with('success', "حُفظ مستخلص الباطن {$certificate->number} مسودةً بصافي ".number_format((float) $certificate->net_payable, 2).' بانتظار الاعتماد');
    }

    public function approveCertificate(SubcontractCertificate $certificate)
    {
        // Through its subcontract, so a certificate of another branch's project is not found.
        $certificate->subcontract()->firstOrFail();
        $certificate = $this->projects->approveCertificate($certificate);

        return back()->with('success', "تم اعتماد مستخلص الباطن {$certificate->number} بصافي ".number_format((float) $certificate->net_payable, 2));
    }

    public function destroyCertificate(SubcontractCertificate $certificate)
    {
        $certificate->subcontract()->firstOrFail();
        $this->projects->deleteCertificateDraft($certificate);

        return back()->with('success', 'حُذفت مسودة المستخلص');
    }

    public function releaseSubcontractRetention(Request $request, Subcontract $subcontract)
    {
        $v = $request->validate(['date' => 'required|date', 'amount' => 'required|numeric|gt:0']);
        $this->projects->releaseSubcontractRetention($subcontract, (float) $v['amount'], $v['date']);

        return back()->with('success', 'أُفرج عن المحتجزات وأُضيفت لحساب المقاول');
    }
}
