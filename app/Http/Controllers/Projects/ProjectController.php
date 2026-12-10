<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Employee;
use App\Models\LetterOfGuarantee;
use App\Models\ProgressBilling;
use App\Models\Project;
use App\Models\ProjectAdvance;
use App\Models\ProjectBudget;
use App\Models\ProjectClaim;
use App\Models\ProjectCost;
use App\Models\ProjectDailyReport;
use App\Models\ProjectFinanceEvent;
use App\Models\ProjectTimesheet;
use App\Models\ProjectVariation;
use App\Models\Subcontract;
use App\Models\User;
use App\Models\Warehouse;
use App\Rules\AllowedBranch;
use App\Rules\BranchBox;
use App\Services\Projects\ProjectBudgets;
use App\Services\Projects\ProjectCashFlow;
use App\Services\Projects\ProjectMaterialRequests;
use App\Services\Projects\ProjectReport;
use App\Services\Projects\ProjectSchedule;
use App\Services\Projects\ProjectService;
use App\Services\Projects\ProjectWip;
use App\Services\RecycleBin;
use App\Services\TenantManager;
use App\Support\BranchOptions;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ProjectController extends Controller
{
    public function __construct(protected ProjectService $projects) {}

    public function index(Request $request)
    {
        $filters = $request->validate(['search' => 'nullable|string|max:100', 'status' => 'nullable|in:planning,active,on_hold,completed,closed']);

        return Inertia::render('Projects/Index', [
            'projects' => $this->withFigures(Project::with(['customer:id,name', 'manager:id,name'])
                ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")->orWhere('contract_number', 'like', "%{$s}%")))
                ->orderByDesc('id')->paginate($this->perPage($request))->withQueryString()),
            'expiringGuarantees' => LetterOfGuarantee::with('project:id,code,name')->where('status', 'active')
                ->whereDate('expiry_date', '<=', now()->addDays(30))->orderBy('expiry_date')->limit(20)->get(),
            'filters' => $filters,
        ]);
    }

    /** Billed and cost to date for the projects of one page: two grouped queries, whatever the page size. */
    protected function withFigures($paginator)
    {
        $ids = $paginator->getCollection()->pluck('id');
        $billed = ProgressBilling::whereIn('project_id', $ids)->where('status', 'approved')->groupBy('project_id')->selectRaw('project_id, SUM(current_value) as v')->pluck('v', 'project_id');
        $cost = ProjectCost::whereIn('project_id', $ids)->whereNull('cancelled_on')->groupBy('project_id')->selectRaw('project_id, SUM(amount) as v')->pluck('v', 'project_id');

        return $paginator->through(function (Project $project) use ($billed, $cost) {
            $project->billed_to_date = round((float) ($billed[$project->id] ?? 0), 2);
            $project->cost_to_date = round((float) ($cost[$project->id] ?? 0), 2);
            $project->progress_percent = (float) $project->contract_value > 0 ? round($project->billed_to_date / (float) $project->contract_value * 100, 1) : 0;

            return $project;
        });
    }

    /** The period-end WIP adjustment for every running project at once; a project already adjusted for the date is skipped. */
    public function postWipAll(Request $request, ProjectWip $wip)
    {
        $v = $request->validate(['date' => 'required|date']);
        ['posted' => $posted, 'skipped' => $skipped, 'failed' => $failed] = $wip->postAll($v['date']);

        return back()->with('success', "رُحِّلت تسوية الإيراد بالإنجاز لـ {$posted} مشروعًا، و{$skipped} بلا فرق يُرحَّل.")
            ->with($failed ? ['warning' => 'لم تُرحَّل: '.implode(' — ', array_slice($failed, 0, 10)).(count($failed) > 10 ? ' …' : '')] : []);
    }

    public function create()
    {
        return Inertia::render('Projects/Create', $this->formOptions() + ['suggestedCode' => $this->peekNumber('project')]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'kind' => 'nullable|in:contract,internal',
            'customer_id' => 'nullable|required_unless:kind,internal|tenant_exists:customers,id',
            'jv_partner' => 'nullable|string|max:255',
            'jv_share_percent' => 'nullable|numeric|gt:0|max:100',
            'name' => 'required|string|max:255',
            'contract_number' => 'nullable|string|max:100',
            'manager_id' => 'nullable|tenant_exists:users,id',
            'warehouse_id' => 'nullable|tenant_exists:warehouses,id',
            'branch_id' => ['nullable', 'tenant_exists:branches,id', new AllowedBranch],
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'contract_value' => 'nullable|numeric|min:0',
            'advance_percent' => 'nullable|numeric|min:0|max:100',
            'retention_percent' => 'nullable|numeric|min:0|max:100',
            'overrun_percent' => 'nullable|numeric|min:0|max:100',
            'retention_first_percent' => 'nullable|numeric|min:0|max:100',
            'retention_period_days' => 'nullable|integer|min:0|max:3650',
            'collection_days' => 'nullable|integer|min:0|max:720',
            'revenue_method' => 'nullable|in:output,cost',
            'currency_code' => 'nullable|string|size:3',
            'exchange_rate' => 'nullable|numeric|gt:0|max:100000',
            'location' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:5000',
        ] + $this->boqRules(), [
            'customer_id.required_unless' => 'اختر العميل (المالك) من نتائج البحث.',
            'name.required' => 'أدخل اسم المشروع.',
        ] + $this->boqMessages());

        $this->assertPartner($validated);
        $project = $this->projects->create($validated, $validated['boq'] ?? []);

        return redirect()->route('projects.show', $project->id)->with('success', "تم إنشاء المشروع {$project->code}");
    }

    public function show(Request $request, Project $project, ProjectReport $report)
    {
        $project->load(['customer:id,name,tax_number', 'manager:id,name', 'warehouse:id,name_ar', 'costCenter:id,code']);
        // Each part of the project file needs its own «view» permission; a part the user may not see is not sent at all.
        $sees = fn (string $resource) => $request->user()->can("projects.{$resource}.view");
        $subs = $sees('subcontracts');

        return Inertia::render('Projects/Show', [
            'project' => $project,
            'summary' => $report->summary($project),
            'wip' => app(ProjectWip::class)->figures($project),
            'sections' => ['boq' => $sees('boq'), 'billings' => $sees('billings') && ! $project->isInternal(), 'subcontracts' => $subs, 'costs' => $sees('costs'), 'budget' => $sees('costs'), 'timesheets' => $sees('costs'), 'schedule' => $sees('boq'), 'cashflow' => $sees('costs') && $sees('billings'), 'materials' => $sees('material_requests'), 'guarantees' => $sees('guarantees'), 'daily' => $sees('daily_reports')],
            'boq' => $sees('boq') ? $this->boqWithCost($project, $sees('costs')) : [],
            'schedule' => Inertia::defer(fn () => $sees('boq') ? app(ProjectSchedule::class)->overview($project) : null, 'tabs'),
            'materialRequests' => Inertia::defer(fn () => $sees('material_requests') ? app(ProjectMaterialRequests::class)->forProject($project) : [], 'tabs'),
            // Cash is read by those who see both sides of it: the billing and the cost.
            'cashflow' => Inertia::defer(fn () => $sees('costs') && $sees('billings') ? app(ProjectCashFlow::class)->overview($project) : null, 'tabs'),
            'budget' => Inertia::defer(fn () => $sees('costs') ? [
                'comparison' => app(ProjectBudgets::class)->comparison($project),
                'revisions' => ProjectBudget::where('project_id', $project->id)->with(['lines:id,project_budget_id,category,amount,notes', 'author:id,name'])->orderByDesc('revision')->get(),
            ] : null, 'tabs'),
            // A draft carries its lines and deductions: it is edited in the billing dialog.
            'billings' => $sees('billings') ? ProgressBilling::where('project_id', $project->id)->with('invoice:id,invoice_number,zatca_status,payment_status')->orderBy('sequence')->get()
                ->each(fn ($b) => $b->status === 'draft' ? $b->load(['items:id,progress_billing_id,boq_item_id,current_quantity', 'deductionLines']) : null) : [],
            'variations' => ProjectVariation::where('project_id', $project->id)->with('items.boqItem:id,code')->orderBy('id')->get(),
            'claims' => ProjectClaim::where('project_id', $project->id)->with('variation:id,number,status')->orderBy('id')->get(),
            // The tabs behind the overview arrive in a second request, so the page opens on the figures at once.
            'subcontracts' => Inertia::defer(fn () => $subs ? Subcontract::where('project_id', $project->id)->with(['supplier:id,name', 'certificates.deductionLines', 'addenda'])->get() : [], 'tabs'),
            'costs' => Inertia::defer(fn () => $sees('costs') ? $project->costs()->with('product:id,name_ar')->latest('date')->latest('id')->limit(200)->get() : [], 'tabs'),
            'costsTotal' => Inertia::defer(fn () => $sees('costs') ? $project->costs()->count() : 0, 'tabs'),
            'timesheets' => Inertia::defer(fn () => $sees('costs') ? ProjectTimesheet::where('project_id', $project->id)->with(['employee:id,name,employee_number', 'boqItem:id,code'])->latest('date')->latest('id')->limit(300)->get() : [], 'tabs'),
            'timesheetHours' => Inertia::defer(fn () => $sees('costs') ? round((float) ProjectTimesheet::where('project_id', $project->id)->sum('hours'), 2) : 0, 'tabs'),
            'employees' => Inertia::defer(fn () => $request->user()->can('projects.costs.create') ? Employee::where('status', 'active')->orderBy('name')->get(['id', 'name', 'employee_number']) : [], 'tabs'),
            'guarantees' => Inertia::defer(fn () => $sees('guarantees') ? LetterOfGuarantee::where('project_id', $project->id)->orderBy('expiry_date')->get() : [], 'tabs'),
            'advances' => ProjectAdvance::where('project_id', $project->id)->with('invoice:id,invoice_number')->orderBy('id')->get(),
            'financeEvents' => Inertia::defer(fn () => ProjectFinanceEvent::where('project_id', $project->id)->when(! $subs, fn ($q) => $q->whereNull('subcontract_id'))->latest('id')->limit(200)->get(), 'tabs'),
            'dailyReports' => Inertia::defer(fn () => $sees('daily_reports') ? ProjectDailyReport::where('project_id', $project->id)->with('author:id,name')->latest('date')->limit(60)->get() : [], 'tabs'),
            'bankAccounts' => BankAccount::where('is_active', true)->get(['id', 'name', 'type']),
            'warehouses' => Warehouse::where('is_active', true)->get(['id', 'name_ar']),
        ]);
    }

    /** BOQ lines with the cost recorded against each (one grouped query), for estimate against actual per line. */
    protected function boqWithCost(Project $project, bool $withCost)
    {
        $items = $project->boqItems()->orderBy('sort')->get();
        if ($withCost) {
            $actual = ProjectCost::where('project_id', $project->id)->whereNull('cancelled_on')->whereNotNull('boq_item_id')->groupBy('boq_item_id')->selectRaw('boq_item_id, SUM(amount) as v')->pluck('v', 'boq_item_id');
            $items->each(fn ($item) => $item->setAttribute('actual_cost', round((float) ($actual[$item->id] ?? 0), 2)));
        }

        return $items;
    }

    public function edit(Project $project)
    {
        return Inertia::render('Projects/Edit', ['project' => $project] + $this->formOptions());
    }

    public function update(Request $request, Project $project)
    {
        $closing = $request->input('status') === 'closed' && $project->status !== 'closed';
        if ($closing && ProgressBilling::where('project_id', $project->id)->where('status', 'draft')->exists()) {
            throw ValidationException::withMessages(['status' => 'لا يُغلق مشروع فيه مستخلصات مسودة؛ اعتمدها أو احذفها أولاً.']);
        }
        if ($closing && ProjectVariation::where('project_id', $project->id)->where('status', 'draft')->exists()) {
            throw ValidationException::withMessages(['status' => 'لا يُغلق مشروع فيه أوامر تغيير لم يُبتّ فيها؛ اعتمدها أو ارفضها أولاً.']);
        }
        // A project that already carries documents does not go back to «planning».
        if ($request->input('status') === 'planning' && $project->status !== 'planning'
            && (ProgressBilling::where('project_id', $project->id)->exists() || $project->costs()->exists() || ProjectAdvance::where('project_id', $project->id)->exists())) {
            throw ValidationException::withMessages(['status' => 'المشروع عليه مستخلصات أو تكاليف أو دفعات؛ لا يعود إلى حالة «تخطيط».']);
        }
        $unreleased = round((float) $project->retention_held - (float) $project->retention_released, 2)
            + round((float) Subcontract::where('project_id', $project->id)->sum('retention_held') - (float) Subcontract::where('project_id', $project->id)->sum('retention_released'), 2);

        $this->assertPartner($request->only('jv_partner', 'jv_share_percent'));
        $project->update($request->validate([
            'name' => 'required|string|max:255',
            'jv_partner' => 'sometimes|nullable|string|max:255',
            'jv_share_percent' => 'sometimes|required|numeric|gt:0|max:100',
            'status' => 'required|in:planning,active,on_hold,completed,closed',
            'manager_id' => 'nullable|tenant_exists:users,id',
            'warehouse_id' => 'nullable|tenant_exists:warehouses,id',
            'contract_number' => 'sometimes|nullable|string|max:100',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'advance_percent' => 'required|numeric|min:0|max:100',
            'retention_percent' => 'required|numeric|min:0|max:100',
            'overrun_percent' => 'sometimes|nullable|numeric|min:0|max:100',
            'retention_first_percent' => 'sometimes|nullable|numeric|min:0|max:100',
            'retention_period_days' => 'sometimes|nullable|integer|min:0|max:3650',
            'collection_days' => 'sometimes|nullable|integer|min:0|max:720',
            'handover_date' => 'sometimes|nullable|date',
            'revenue_method' => 'sometimes|in:output,cost',
            'location' => 'nullable|string|max:255',
            'description' => 'sometimes|nullable|string|max:5000',
        ], ['end_date.after_or_equal' => 'تاريخ الانتهاء قبل تاريخ البدء.']));

        $advanceOpen = round((float) $project->advance_received - (float) $project->advance_recovered, 2);
        $warnings = array_filter([
            $closing && $unreleased > 0.004 ? 'محتجزات غير مفرج عنها: '.number_format($unreleased, 2) : null,
            $closing && $advanceOpen > 0.004 ? 'دفعة مقدمة لم تُسترد: '.number_format($advanceOpen, 2) : null,
        ]);

        return redirect()->route('projects.show', $project->id)->with('success', 'تم تحديث بيانات المشروع')
            ->with($warnings ? ['warning' => 'أُغلق المشروع وما زال عليه: '.implode('، ', $warnings)] : []);
    }

    /** A share below the whole contract names the partner who holds the rest. */
    protected function assertPartner(array $data): void
    {
        $share = $data['jv_share_percent'] ?? null;
        if ($share !== null && $share !== '' && (float) $share < 100 && empty($data['jv_partner'])) {
            throw ValidationException::withMessages(['jv_partner' => 'اذكر الشريك في المشروع المشترك ما دامت حصتنا أقل من 100%.']);
        }
    }

    /** A project that carries nothing yet goes to the recycle bin; any other is closed, not deleted. */
    public function destroy(Project $project, RecycleBin $bin)
    {
        $bin->trash($project);

        return redirect()->route('projects.index')->with('success', "نُقل المشروع {$project->code} إلى سلة المحذوفات (يُحفظ ".RecycleBin::RETENTION_DAYS.' يومًا)');
    }

    /** The programme: the stages of the project with their planned and actual dates. */
    public function updateSchedule(Request $request, Project $project, ProjectSchedule $schedule)
    {
        $v = $request->validate([
            'milestones' => 'present|array|max:300',
            'milestones.*.id' => 'nullable|integer',
            'milestones.*.name' => 'required|string|max:255',
            'milestones.*.planned_start' => 'required|date',
            'milestones.*.planned_end' => 'required|date',
            'milestones.*.weight' => 'nullable|numeric|gt:0|max:1000000',
            'milestones.*.actual_start' => 'nullable|date',
            'milestones.*.actual_end' => 'nullable|date',
            'milestones.*.progress_percent' => 'nullable|numeric|min:0|max:100',
            'milestones.*.notes' => 'nullable|string|max:500',
        ], ['milestones.*.planned_end.after_or_equal' => 'نهاية المرحلة المخططة قبل بدايتها.', 'milestones.*.actual_end.after_or_equal' => 'الانتهاء الفعلي قبل البدء الفعلي.', 'milestones.*.name.required' => 'أدخل اسم المرحلة.']);
        $schedule->save($project, $v['milestones']);

        return back()->with('success', 'تم حفظ الجدول الزمني');
    }

    public function updateBoq(Request $request, Project $project)
    {
        $validated = $request->validate($this->boqRules(), $this->boqMessages());
        $this->projects->syncBoq($project, $validated['boq'] ?? []);

        return back()->with('success', 'تم حفظ جدول الكميات');
    }

    /** Executed quantities per BOQ line (work done to date), the basis of revenue by progress. */
    public function updateProgress(Request $request, Project $project, ProjectWip $wip)
    {
        $v = $request->validate(['lines' => 'required|array|max:5000', 'lines.*.boq_item_id' => 'required|integer', 'lines.*.executed_quantity' => 'required|numeric|min:0']);
        $wip->updateProgress($project, $v['lines']);

        return back()->with('success', 'تم تحديث نسب الإنجاز');
    }

    /** Post the contract asset / liability for a period end (reversed the next day). */
    public function postWip(Request $request, Project $project, ProjectWip $wip)
    {
        $v = $request->validate(['date' => 'required|date']);
        $entry = $wip->post($project, $v['date']);

        return back()->with($entry ? 'success' : 'warning', $entry ? 'رُحِّلت تسوية الإيراد بالإنجاز (تُعكس تلقائيًا في اليوم التالي)'.(abs((float) $entry->loss_provision) >= 0.005 ? ' ومخصص الخسائر المتوقعة: '.number_format((float) $entry->loss_provision, 2) : '') : 'لا فرق بين الإيراد بالإنجاز والمفوتر ولا تغيّر في مخصص الخسائر؛ لا قيد مطلوب.');
    }

    public function advance(Request $request, Project $project)
    {
        $validated = $request->validate([
            'date' => 'required|date',
            'amount' => 'required|numeric|gt:0',
            'payment_method' => 'required|in:cash,bank_transfer,cheque',
            'exchange_rate' => 'nullable|numeric|gt:0|max:100000',
            // The advance invoice takes the project's branch.
            'bank_account_id' => ['nullable', BranchBox::of($project->branch_id)],
        ]);
        $invoice = $this->projects->receiveAdvance($project, $validated);

        return back()->with('success', "تم تسجيل الدفعة المقدمة وإصدار الفاتورة الضريبية {$invoice->invoice_number}");
    }

    public function releaseRetention(Request $request, Project $project)
    {
        $validated = $request->validate(['amount' => 'required|numeric|gt:0', 'date' => 'required|date']);
        $this->projects->releaseRetention($project, (float) $validated['amount'], $validated['date']);

        return back()->with('success', 'تم الإفراج عن المحتجزات وإضافتها لذمة العميل');
    }

    public function storeVariation(Request $request, Project $project)
    {
        $this->projects->addVariation($project, $request->validate([
            'date' => 'required|date',
            'description' => 'required|string|max:1000',
            'amount' => 'required_without:items|nullable|numeric',
            'cost_impact' => 'nullable|numeric',
            'items' => 'nullable|array|max:500',
            'items.*.boq_item_id' => 'nullable|integer',
            'items.*.description' => 'nullable|string|max:500',
            'items.*.unit' => 'nullable|string|max:30',
            'items.*.quantity' => 'required|numeric',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'time_impact_days' => 'nullable|integer|min:0|max:3650',
        ]));

        return back()->with('success', 'تم تسجيل أمر التغيير');
    }

    public function approveVariation(Project $project, ProjectVariation $variation)
    {
        abort_unless((int) $variation->project_id === (int) $project->id, 404);
        $this->projects->approveVariation($variation);

        return back()->with('success', 'تم اعتماد أمر التغيير وإضافته للعقد');
    }

    public function rejectVariation(Project $project, ProjectVariation $variation)
    {
        abort_unless((int) $variation->project_id === (int) $project->id && $variation->status === 'draft', 404);
        $variation->update(['status' => 'rejected']);

        return back()->with('success', 'تم رفض أمر التغيير');
    }

    public function storeDailyReport(Request $request, Project $project)
    {
        $validated = $request->validate([
            'date' => 'required|date',
            'weather' => 'nullable|string|max:50',
            'manpower' => 'nullable|integer|min:0|max:100000',
            'equipment' => 'nullable|string|max:1000',
            'work_done' => 'required|string|max:5000',
            'issues' => 'nullable|string|max:5000',
        ]);

        // One report a day: its author may correct it, and so may whoever can edit the project; nobody else overwrites it.
        $report = ProjectDailyReport::where('project_id', $project->id)->whereDate('date', $validated['date'])->first();
        if (! $report) {
            ProjectDailyReport::create($validated + ['project_id' => $project->id, 'created_by' => auth()->id()]);

            return back()->with('success', 'تم حفظ التقرير اليومي');
        }
        if ((int) $report->created_by !== (int) auth()->id() && ! $request->user()->can('projects.projects.edit')) {
            throw ValidationException::withMessages(['date' => 'يوجد تقرير لهذا اليوم سجّله مستخدم آخر؛ لا يعدّله إلا صاحبه أو من له صلاحية تعديل المشروع.']);
        }
        $report->update(collect($validated)->except('date')->all() + ['updated_by' => auth()->id()]);

        return back()->with('success', 'تم تحديث تقرير اليوم');
    }

    protected function boqRules(): array
    {
        return [
            'boq' => 'nullable|array|max:5000',
            'boq.*.code' => 'required|string|max:50|distinct',
            'boq.*.parent_code' => 'nullable|string|max:50',
            'boq.*.description' => 'required|string|max:1000',
            'boq.*.unit' => 'nullable|string|max:30',
            'boq.*.is_group' => 'nullable|boolean',
            'boq.*.quantity' => 'nullable|numeric|min:0',
            'boq.*.unit_price' => 'nullable|numeric|min:0',
            'boq.*.unit_cost' => 'nullable|numeric|min:0',
        ];
    }

    protected function boqMessages(): array
    {
        return [
            'boq.*.code.required' => 'جدول الكميات: السطر :position بدون رمز.',
            'boq.*.code.distinct' => 'جدول الكميات: رمز السطر :position مكرر.',
            'boq.*.description.required' => 'جدول الكميات: السطر :position بدون وصف.',
            'boq.*.quantity.numeric' => 'جدول الكميات: كمية السطر :position ليست رقماً.',
            'boq.*.unit_price.numeric' => 'جدول الكميات: سعر السطر :position ليس رقماً.',
            'boq.*.unit_cost.numeric' => 'جدول الكميات: تكلفة السطر :position ليست رقماً.',
        ];
    }

    protected function formOptions(): array
    {
        return [
            'managers' => User::where('company_id', app(TenantManager::class)->getTenantId())->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'warehouses' => Warehouse::where('is_active', true)->get(['id', 'name_ar']),
            ...BranchOptions::forUser(),
        ];
    }
}
