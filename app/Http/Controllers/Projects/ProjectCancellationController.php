<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\ProgressBilling;
use App\Models\Project;
use App\Models\ProjectAdvance;
use App\Models\ProjectCost;
use App\Models\ProjectFinanceEvent;
use App\Models\SubcontractCertificate;
use App\Services\Projects\ProjectCancellation;
use Illuminate\Http\Request;

/**
 * Cancelling posted contracting documents (reversal entry + counters put back), each with a reason.
 * The project is always loaded through its branch scope, so a document of another branch's project is not found.
 */
class ProjectCancellationController extends Controller
{
    public function __construct(protected ProjectCancellation $cancellation) {}

    public function billing(Request $request, Project $project, ProgressBilling $billing)
    {
        abort_unless((int) $billing->project_id === (int) $project->id, 404);
        $note = $this->cancellation->billing($billing, $this->reason($request));

        return back()->with('success', "أُلغي المستخلص {$billing->number} وصدر الإشعار الدائن {$note->credit_note_number}");
    }

    public function advance(Request $request, ProjectAdvance $advance)
    {
        Project::findOrFail($advance->project_id);
        $note = $this->cancellation->advance($advance, $this->reason($request));

        return back()->with('success', "أُلغيت الدفعة المقدمة وصدر الإشعار الدائن {$note->credit_note_number}");
    }

    public function certificate(Request $request, SubcontractCertificate $certificate)
    {
        Project::findOrFail($certificate->subcontract()->firstOrFail()->project_id);
        $this->cancellation->certificate($certificate, $this->reason($request));

        return back()->with('success', "أُلغي مستخلص الباطن {$certificate->number}");
    }

    public function cost(Request $request, ProjectCost $cost)
    {
        Project::findOrFail($cost->project_id);
        $this->cancellation->cost($cost, $this->reason($request));

        return back()->with('success', 'أُلغيت التكلفة وعُكس قيدها');
    }

    public function event(Request $request, ProjectFinanceEvent $event)
    {
        Project::findOrFail($event->project_id);
        $this->cancellation->event($event, $this->reason($request));

        return back()->with('success', 'أُلغيت الحركة وعُكس قيدها');
    }

    protected function reason(Request $request): string
    {
        return $request->validate(['reason' => 'required|string|min:3|max:500'])['reason'];
    }
}
