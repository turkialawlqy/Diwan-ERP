<?php

namespace App\Services\Projects;

use App\Models\Project;
use App\Models\ProjectClaim;
use App\Models\ProjectVariation;
use App\Services\Documents\DocumentNumberService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Claims to the client. A claim changes nothing in the contract by itself: once the client accepts it (in whole or in
 * part) it is turned into a variation order, which goes through the variations' own approval.
 */
class ProjectClaims
{
    public function __construct(protected ProjectService $projects, protected DocumentNumberService $numbers) {}

    public function record(Project $project, array $data): ProjectClaim
    {
        $this->projects->assertNotClosed($project);
        if ((float) ($data['amount'] ?? 0) <= 0 && (int) ($data['time_days'] ?? 0) <= 0) {
            throw ValidationException::withMessages(['amount' => 'أدخل مبلغ المطالبة أو مدة التمديد المطلوبة.']);
        }

        return DB::transaction(fn () => ProjectClaim::create([
            'project_id' => $project->id,
            'number' => $this->numbers->nextWithin('project_claim', $project->code, $project->id),
            'date' => $data['date'], 'title' => $data['title'], 'details' => $data['details'] ?? null,
            'amount' => round((float) ($data['amount'] ?? 0), 2), 'time_days' => (int) ($data['time_days'] ?? 0),
            'status' => 'submitted', 'created_by' => auth()->id(),
        ]));
    }

    /** The client's answer: accepted (what is granted may be less than what was claimed) or rejected. */
    public function decide(ProjectClaim $claim, array $data): void
    {
        DB::transaction(function () use ($claim, $data) {
            $claim = ProjectClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if ($claim->status !== 'submitted') {
                throw ValidationException::withMessages(['claim' => 'سُجّل الرد على هذه المطالبة مسبقًا.']);
            }
            $accepted = $data['status'] === 'accepted';
            $amount = $accepted ? round((float) ($data['approved_amount'] ?? $claim->amount), 2) : 0.0;
            $days = $accepted ? (int) ($data['approved_days'] ?? $claim->time_days) : 0;
            if ($accepted && ($amount > (float) $claim->amount + 0.005 || $days > (int) $claim->time_days)) {
                throw ValidationException::withMessages(['approved_amount' => 'المقبول يتجاوز المطالَب به.']);
            }
            if ($accepted && $amount <= 0 && $days <= 0) {
                throw ValidationException::withMessages(['approved_amount' => 'أدخل المبلغ أو المدة المقبولة، أو سجّل المطالبة مرفوضة.']);
            }
            $claim->update(['status' => $data['status'], 'decided_on' => $data['decided_on'], 'approved_amount' => $amount, 'approved_days' => $days,
                'decision_notes' => $data['decision_notes'] ?? null, 'decided_by' => auth()->id()]);
        });
    }

    /** An accepted claim becomes a draft variation order for what was granted. */
    public function convert(ProjectClaim $claim): ProjectVariation
    {
        return DB::transaction(function () use ($claim) {
            $claim = ProjectClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if ($claim->status !== 'accepted') {
                throw ValidationException::withMessages(['claim' => $claim->status === 'converted' ? 'حُوِّلت المطالبة إلى أمر تغيير مسبقًا.' : 'تُحوَّل المطالبة المقبولة فقط.']);
            }
            $variation = $this->projects->addVariation(Project::findOrFail($claim->project_id), [
                'date' => ($claim->decided_on ?? now())->toDateString(),
                'description' => "مطالبة {$claim->number}: {$claim->title}",
                'amount' => (float) $claim->approved_amount,
                'time_impact_days' => (int) $claim->approved_days,
            ]);
            $claim->update(['status' => 'converted', 'variation_id' => $variation->id]);

            return $variation;
        });
    }
}
