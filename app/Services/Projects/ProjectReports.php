<?php

namespace App\Services\Projects;

use App\Models\ProgressBilling;
use App\Models\Project;
use App\Models\ProjectBoqItem;
use App\Models\ProjectBudget;
use App\Models\ProjectClaim;
use App\Models\ProjectCost;
use App\Models\ProjectMilestone;
use App\Models\ProjectVariation;
use App\Models\Subcontract;
use App\Services\Accounting\AccountMap;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reports across the projects of the company (the figures of one project are on its own page): each gives rows and a
 * totals row, shown on «تقارير المقاولات» and exported through the report catalog.
 */
class ProjectReports
{
    /** type => [title, hint, uses the period, columns: key => [label, kind]] — kind: text, money, number, percent, date */
    public const TYPES = [
        'portfolio' => ['ملخص المشاريع', 'العقد والمفوتر والتكلفة والربح الحالي والمتوقع لكل مشروع', false, [
            'code' => ['الرمز', 'text'], 'name' => ['المشروع', 'text'], 'customer' => ['العميل', 'text'], 'status' => ['الحالة', 'text'],
            'contract' => ['قيمة العقد', 'money'], 'billed' => ['المفوتر', 'money'], 'progress' => ['الإنجاز %', 'percent'], 'revenue' => ['الإيراد', 'money'],
            'cost' => ['التكلفة الفعلية', 'money'], 'profit' => ['مجمل الربح', 'money'], 'margin' => ['الهامش %', 'percent'], 'budget' => ['التكلفة التقديرية', 'money'],
            'commitments' => ['الالتزامات', 'money'], 'forecast' => ['التكلفة عند الإنجاز', 'money'], 'expected_profit' => ['الربح المتوقع', 'money'],
            'share' => ['حصتنا %', 'percent'], 'our_profit' => ['حصتنا من الربح المتوقع', 'money'],
        ]],
        'billings' => ['سجل المستخلصات', 'مستخلصات العملاء في الفترة بحسمياتها وما حُصِّل منها', true, [
            'code' => ['المشروع', 'text'], 'number' => ['المستخلص', 'text'], 'date' => ['التاريخ', 'date'], 'status' => ['الحالة', 'text'], 'value' => ['قيمة الأعمال', 'money'],
            'advance_recovery' => ['استرداد الدفعة', 'money'], 'retention' => ['المحتجز', 'money'], 'deductions' => ['غرامات وحسميات', 'money'], 'vat' => ['الضريبة', 'money'],
            'net' => ['الصافي المستحق', 'money'], 'invoice' => ['الفاتورة', 'text'], 'collected' => ['المحصَّل', 'money'], 'outstanding' => ['المتبقي', 'money'],
        ]],
        'costs' => ['التكاليف حسب النوع', 'تكاليف كل مشروع في الفترة موزعة على أنواعها', true, [
            'code' => ['الرمز', 'text'], 'name' => ['المشروع', 'text'], 'material' => ['مواد', 'money'], 'labour' => ['عمالة', 'money'], 'equipment' => ['معدات', 'money'],
            'subcontract' => ['مقاولو باطن', 'money'], 'overhead' => ['غير مباشرة', 'money'], 'other' => ['أخرى', 'money'], 'total' => ['الإجمالي', 'money'],
        ]],
        'subcontracts' => ['موقف مقاولي الباطن', 'قيمة كل عقد باطن وما اعتُمد منه وما بقي والدفعات والمحتجزات', false, [
            'code' => ['المشروع', 'text'], 'number' => ['العقد', 'text'], 'supplier' => ['مقاول الباطن', 'text'], 'status' => ['الحالة', 'text'], 'value' => ['قيمة العقد', 'money'],
            'certified' => ['المعتمد', 'money'], 'remaining' => ['المتبقي', 'money'], 'certified_percent' => ['المعتمد %', 'percent'], 'advance_open' => ['دفعة مقدمة لم تُسترد', 'money'],
            'retention' => ['محتجزات قائمة', 'money'],
        ]],
        'retention' => ['المحتجزات والدفعات المقدمة', 'ما احتجزه العملاء وما أُفرج عنه، والدفعات المقدمة التي لم تُسترد', false, [
            'code' => ['الرمز', 'text'], 'name' => ['المشروع', 'text'], 'customer' => ['العميل', 'text'], 'held' => ['المحتجز', 'money'], 'released' => ['المفرج عنه', 'money'],
            'balance' => ['رصيد المحتجزات', 'money'], 'handover' => ['تاريخ التسليم', 'date'], 'due' => ['استحقاق الإفراج النهائي', 'date'], 'advance_received' => ['الدفعة المقدمة', 'money'],
            'advance_recovered' => ['المسترد منها', 'money'], 'advance_open' => ['رصيد الدفعة', 'money'],
        ]],
        'variations' => ['أوامر التغيير', 'أوامر التغيير في الفترة بأثرها على العقد والتكلفة والمدة', true, [
            'code' => ['المشروع', 'text'], 'number' => ['الأمر', 'text'], 'date' => ['التاريخ', 'date'], 'description' => ['البيان', 'text'], 'status' => ['الحالة', 'text'],
            'amount' => ['القيمة', 'money'], 'cost' => ['أثر التكلفة', 'money'], 'days' => ['أثر المدة (يوم)', 'number'],
        ]],
        'claims' => ['المطالبات', 'مطالبات المقاول في الفترة وما قُبل منها', true, [
            'code' => ['المشروع', 'text'], 'number' => ['المطالبة', 'text'], 'date' => ['التاريخ', 'date'], 'title' => ['الموضوع', 'text'], 'status' => ['الحالة', 'text'],
            'amount' => ['المطلوب', 'money'], 'approved' => ['المقبول', 'money'], 'days' => ['الأيام المطلوبة', 'number'], 'approved_days' => ['الأيام المقبولة', 'number'],
        ]],
        'progress' => ['الإنجاز والجدول الزمني', 'الإنجاز المخطط مقابل الفعلي ومؤشرا الجدول والتكلفة للمشاريع التي لها جدول زمني', false, [
            'code' => ['الرمز', 'text'], 'name' => ['المشروع', 'text'], 'end' => ['نهاية الأعمال', 'date'], 'planned' => ['المخطط %', 'percent'], 'actual' => ['الفعلي %', 'percent'],
            'spi' => ['مؤشر الجدول SPI', 'number'], 'cpi' => ['مؤشر التكلفة CPI', 'number'], 'delayed' => ['مراحل متأخرة', 'number'],
        ]],
        'cashflow' => ['الموقف النقدي', 'المقبوض والمدفوع والمتوقع وأقصى تمويل يحتاجه كل مشروع جارٍ', false, [
            'code' => ['الرمز', 'text'], 'name' => ['المشروع', 'text'], 'received' => ['المقبوض', 'money'], 'paid' => ['المدفوع', 'money'], 'position' => ['الموقف الحالي', 'money'],
            'expected_in' => ['مقبوضات متوقعة', 'money'], 'expected_out' => ['مدفوعات متوقعة', 'money'], 'final' => ['الصافي عند الانتهاء', 'money'], 'peak_need' => ['أقصى تمويل مطلوب', 'money'],
            'peak_month' => ['شهره', 'text'],
        ]],
    ];

    public const STATUSES = ['planning' => 'تخطيط', 'active' => 'جارٍ', 'on_hold' => 'متوقف', 'completed' => 'منجز', 'closed' => 'مغلق', 'cancelled' => 'ملغى'];

    protected const DOCUMENT_STATUSES = ['draft' => 'مسودة', 'pending' => 'بانتظار الاعتماد', 'approved' => 'معتمد', 'rejected' => 'مرفوض', 'cancelled' => 'ملغى', 'active' => 'سارٍ',
        'completed' => 'منجز', 'terminated' => 'مفسوخ', 'submitted' => 'مقدَّمة', 'accepted' => 'مقبولة', 'converted' => 'حُوِّلت إلى أمر تغيير'];

    /** Reports that run a calculation per project stop here; the report says so. */
    public const HEAVY_LIMIT = 300;

    public function __construct(protected ProjectReport $report, protected AccountMap $accounts) {}

    /**
     * @param  array{project_id?: int|null, status?: string|null}  $filters
     * @return array{rows: array<int, array>, totals: array<string, float>|null, note: string|null}
     */
    public function run(string $type, Carbon $from, Carbon $to, array $filters = []): array
    {
        $projects = Project::query()->with('customer:id,name')
            ->when($filters['project_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderBy('code')->get();
        $rows = $projects->isEmpty() ? [] : $this->{$type}($projects, $from, $to);
        $note = null;
        if (in_array($type, ['progress', 'cashflow'], true) && $projects->count() > self::HEAVY_LIMIT) {
            $note = 'عُرضت أول '.self::HEAVY_LIMIT.' مشروع؛ حدِّد الحالة أو المشروع لتضييق التقرير.';
        }

        return ['rows' => $rows, 'totals' => $rows ? $this->totals($type, $rows) : null, 'note' => $note];
    }

    /** The sum of each money column (percentages and indicators are not added up). */
    protected function totals(string $type, array $rows): ?array
    {
        $totals = [];
        foreach (self::TYPES[$type][3] as $key => [$label, $kind]) {
            if ($kind === 'money') {
                $totals[$key] = round(array_sum(array_column($rows, $key)), 2);
            }
        }
        if ($type === 'portfolio') {
            $totals['margin'] = $totals['revenue'] > 0 ? round($totals['profit'] / $totals['revenue'] * 100, 1) : null;
            $totals['progress'] = $totals['contract'] > 0 ? round($totals['billed'] / $totals['contract'] * 100, 1) : null;
        }

        return $totals ?: null;
    }

    protected function portfolio($projects, Carbon $from, Carbon $to): array
    {
        $ids = $projects->pluck('id');
        $company = $projects->first()->company_id;
        $billed = ProgressBilling::whereIn('project_id', $ids)->where('status', 'approved')->groupBy('project_id')
            ->selectRaw('project_id, SUM(current_value * (CASE WHEN exchange_rate > 0 THEN exchange_rate ELSE 1 END)) as v')->pluck('v', 'project_id');

        // The ledger of every project in one query: lines tagged with the project, or sitting on its cost centre.
        $loss = $this->accounts->find('contract_loss_expense', $company);
        $ledger = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->leftJoin('projects as pc', fn ($j) => $j->on('pc.cost_center_id', '=', 'l.cost_center_id')->where('pc.company_id', $company))
            ->where('e.company_id', $company)->whereIn('e.status', ['posted', 'reversed'])->whereIn('a.type', ['revenue', 'expense'])
            ->when($loss, fn ($q) => $q->where('a.id', '!=', $loss))
            ->where(fn ($q) => $q->whereNotNull('l.project_id')->orWhereNotNull('pc.id'))
            ->groupByRaw('COALESCE(l.project_id, pc.id), a.type')
            ->selectRaw('COALESCE(l.project_id, pc.id) as project_id, a.type, SUM(l.debit - l.credit) as v')->get()->groupBy('project_id');

        $budgets = ProjectBudget::whereIn('project_id', $ids)->where('status', 'approved')->orderBy('revision')->get(['project_id', 'total'])->keyBy('project_id');
        $estimates = ProjectBoqItem::whereIn('project_id', $ids)->where('is_group', false)->groupBy('project_id')->selectRaw('project_id, SUM(quantity * unit_cost) as v')->pluck('v', 'project_id');
        $orders = DB::table('purchase_order_items as i')->join('purchase_orders as o', 'o.id', '=', 'i.purchase_order_id')
            ->where('o.company_id', $company)->whereIn('o.project_id', $ids)->whereNull('o.deleted_at')
            ->whereNotIn('o.status', ['draft', 'pending', 'pending_approval', 'rejected', 'cancelled'])->whereRaw('i.quantity > i.invoiced_quantity')
            ->groupBy('o.project_id')
            ->selectRaw('o.project_id, SUM((i.quantity - i.invoiced_quantity) * (i.unit_price - (CASE WHEN i.quantity > 0 THEN i.discount / i.quantity ELSE 0 END))) as v')->pluck('v', 'project_id');
        $subcontracts = Subcontract::whereIn('project_id', $ids)->where('status', 'active')->groupBy('project_id')->selectRaw('project_id, SUM(contract_value - certified_to_date) as v')->pluck('v', 'project_id');

        return $projects->map(function (Project $p) use ($billed, $ledger, $budgets, $estimates, $orders, $subcontracts) {
            $lines = $ledger->get($p->id, collect())->keyBy('type');
            $revenue = -(float) ($lines['revenue']->v ?? 0);
            $cost = (float) ($lines['expense']->v ?? 0);
            $rate = $p->currency_code ? $this->report->rate($p) : 1.0;
            $contract = (float) $p->contract_value * $rate;
            $billedBase = (float) ($billed[$p->id] ?? 0);
            $budget = (float) ($budgets[$p->id]->total ?? 0) ?: (float) ($estimates[$p->id] ?? 0);
            $commitments = max((float) ($orders[$p->id] ?? 0), 0) + max((float) ($subcontracts[$p->id] ?? 0), 0);
            $forecast = max($budget, $cost + $commitments);

            return [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'customer' => $p->customer?->name, 'status' => self::STATUSES[$p->status] ?? $p->status,
                'contract' => round($contract, 2), 'billed' => round($billedBase, 2), 'progress' => $contract > 0 ? round($billedBase / $contract * 100, 1) : 0.0,
                'revenue' => round($revenue, 2), 'cost' => round($cost, 2), 'profit' => round($revenue - $cost, 2), 'margin' => $revenue > 0 ? round(($revenue - $cost) / $revenue * 100, 1) : null,
                'budget' => round($budget, 2), 'commitments' => round($commitments, 2), 'forecast' => round($forecast, 2), 'expected_profit' => round($contract - $forecast, 2),
                'share' => round($p->share() * 100, 2), 'our_profit' => round(($contract - $forecast) * $p->share(), 2),
            ];
        })->all();
    }

    protected function billings($projects, Carbon $from, Carbon $to): array
    {
        return ProgressBilling::whereIn('project_id', $projects->pluck('id'))->whereDate('billing_date', '>=', $from)->whereDate('billing_date', '<=', $to)
            ->with('invoice:id,invoice_number,total,paid_amount,remaining_amount')->orderBy('billing_date')->orderBy('id')->limit(20000)->get()
            ->map(fn (ProgressBilling $b) => [
                'id' => $b->project_id, 'code' => $projects->firstWhere('id', $b->project_id)?->code, 'number' => $b->number, 'date' => $b->billing_date?->toDateString(),
                'status' => self::DOCUMENT_STATUSES[$b->status] ?? $b->status,
                'value' => (float) $b->current_value, 'advance_recovery' => (float) $b->advance_recovery, 'retention' => (float) $b->retention, 'deductions' => (float) $b->deductions,
                'vat' => (float) $b->vat_amount, 'net' => (float) $b->net_payable, 'invoice' => $b->invoice?->invoice_number,
                'collected' => (float) ($b->invoice?->paid_amount ?? 0), 'outstanding' => (float) ($b->invoice?->remaining_amount ?? 0),
            ])->all();
    }

    protected function costs($projects, Carbon $from, Carbon $to): array
    {
        $sums = ProjectCost::whereIn('project_id', $projects->pluck('id'))->whereNull('cancelled_on')->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->groupBy('project_id', 'category')->selectRaw('project_id, category, SUM(amount) as v')->get()->groupBy('project_id');

        return $projects->filter(fn ($p) => $sums->has($p->id))->map(function (Project $p) use ($sums) {
            $by = $sums[$p->id]->pluck('v', 'category')->map(fn ($v) => (float) $v);
            $row = ['id' => $p->id, 'code' => $p->code, 'name' => $p->name];
            foreach (ProjectBudget::CATEGORIES as $category) {
                $row[$category] = round((float) ($by[$category] ?? 0), 2);
            }
            // A category outside the list is not lost: it goes with «أخرى».
            $row['other'] = round($row['other'] + (float) $by->except(ProjectBudget::CATEGORIES)->sum(), 2);

            return $row + ['total' => round((float) $by->sum(), 2)];
        })->values()->all();
    }

    protected function subcontracts($projects, Carbon $from, Carbon $to): array
    {
        return Subcontract::whereIn('project_id', $projects->pluck('id'))->with('supplier:id,name')->orderBy('project_id')->orderBy('id')->limit(20000)->get()
            ->map(fn (Subcontract $s) => [
                'id' => $s->project_id, 'code' => $projects->firstWhere('id', $s->project_id)?->code, 'number' => $s->number, 'supplier' => $s->supplier?->name,
                'status' => self::DOCUMENT_STATUSES[$s->status] ?? $s->status, 'value' => (float) $s->contract_value, 'certified' => (float) $s->certified_to_date,
                'remaining' => round((float) $s->contract_value - (float) $s->certified_to_date, 2),
                'certified_percent' => (float) $s->contract_value > 0 ? round((float) $s->certified_to_date / (float) $s->contract_value * 100, 1) : 0.0,
                'advance_open' => round((float) $s->advance_paid - (float) $s->advance_recovered, 2), 'retention' => round((float) $s->retention_held - (float) $s->retention_released, 2),
            ])->all();
    }

    protected function retention($projects, Carbon $from, Carbon $to): array
    {
        return $projects->filter(fn ($p) => (float) $p->retention_held > 0 || (float) $p->advance_received > 0)->map(fn (Project $p) => [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'customer' => $p->customer?->name,
            'held' => (float) $p->retention_held, 'released' => (float) $p->retention_released, 'balance' => round((float) $p->retention_held - (float) $p->retention_released, 2),
            'handover' => $p->handover_date?->toDateString(),
            'due' => $p->handover_date ? $p->handover_date->copy()->addDays((int) $p->retention_period_days)->toDateString() : null,
            'advance_received' => (float) $p->advance_received, 'advance_recovered' => (float) $p->advance_recovered,
            'advance_open' => round((float) $p->advance_received - (float) $p->advance_recovered, 2),
        ])->values()->all();
    }

    protected function variations($projects, Carbon $from, Carbon $to): array
    {
        return ProjectVariation::whereIn('project_id', $projects->pluck('id'))->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->orderBy('date')->orderBy('id')->limit(20000)->get()
            ->map(fn (ProjectVariation $v) => [
                'id' => $v->project_id, 'code' => $projects->firstWhere('id', $v->project_id)?->code, 'number' => $v->number, 'date' => substr((string) $v->date, 0, 10),
                'description' => $v->description, 'status' => self::DOCUMENT_STATUSES[$v->status] ?? $v->status,
                'amount' => (float) $v->amount, 'cost' => (float) $v->cost_impact, 'days' => (int) $v->time_impact_days,
            ])->all();
    }

    protected function claims($projects, Carbon $from, Carbon $to): array
    {
        return ProjectClaim::whereIn('project_id', $projects->pluck('id'))->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->orderBy('date')->orderBy('id')->limit(20000)->get()
            ->map(fn (ProjectClaim $c) => [
                'id' => $c->project_id, 'code' => $projects->firstWhere('id', $c->project_id)?->code, 'number' => $c->number, 'date' => substr((string) $c->date, 0, 10),
                'title' => $c->title, 'status' => self::DOCUMENT_STATUSES[$c->status] ?? $c->status,
                'amount' => (float) $c->amount, 'approved' => (float) $c->approved_amount, 'days' => (int) $c->time_days, 'approved_days' => (int) $c->approved_days,
            ])->all();
    }

    protected function progress($projects, Carbon $from, Carbon $to): array
    {
        $with = ProjectMilestone::whereIn('project_id', $projects->pluck('id'))->distinct()->pluck('project_id')->flip();
        $schedule = app(ProjectSchedule::class);

        return $projects->filter(fn ($p) => $with->has($p->id))->take(self::HEAVY_LIMIT)->map(function (Project $p) use ($schedule) {
            $o = $schedule->overview($p);

            return ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'end' => $o['milestones']->max('planned_end')?->toDateString(),
                'planned' => $o['planned_percent'], 'actual' => $o['actual_percent'], 'spi' => $o['spi'], 'cpi' => $o['cpi'], 'delayed' => $o['delayed']];
        })->values()->all();
    }

    protected function cashflow($projects, Carbon $from, Carbon $to): array
    {
        $flow = app(ProjectCashFlow::class);

        return $projects->take(self::HEAVY_LIMIT)->map(function (Project $p) use ($flow) {
            $t = $flow->overview($p)['totals'];

            return ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'received' => $t['received'], 'paid' => $t['paid'], 'position' => $t['position'],
                'expected_in' => $t['expected_in'], 'expected_out' => $t['expected_out'], 'final' => $t['final'], 'peak_need' => $t['peak_need'], 'peak_month' => $t['peak_month']];
        })->filter(fn ($row) => $row['received'] || $row['paid'] || $row['expected_in'] || $row['expected_out'])->values()->all();
    }
}
