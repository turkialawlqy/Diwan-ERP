<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Jobs\RunMrp;
use App\Models\MrpRun;
use App\Models\MrpSuggestion;
use App\Models\Product;
use App\Services\Manufacturing\CapacityPlanner;
use App\Services\Manufacturing\FiniteScheduler;
use App\Services\Manufacturing\MrpService;
use App\Support\ListSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class MrpController extends Controller
{
    /** How long a run waits for a queue worker before the page works it out itself. */
    public const QUEUE_GRACE_SECONDS = 75;

    public function __construct(protected MrpService $mrp) {}

    public function index(Request $request): Response
    {
        $run = $request->query('run') ? MrpRun::find($request->query('run')) : MrpRun::latest('id')->first();

        // Each list a page at a time (its own page number): a run over a large item file suggests thousands of lines.
        $list = fn (?string $type, string $page) => $run?->suggestions()->with('product:id,name_ar,sku')
            ->when($type, fn ($q) => $q->where('type', $type)->where('action', 'new'), fn ($q) => $q->where('action', 'expedite'))
            ->orderBy('need_date')->orderBy('id')->paginate($this->perPage($request, 50), ['*'], $page)->withQueryString();

        return Inertia::render('Manufacturing/Mrp/Index', [
            'run' => $run,
            'manufacture' => $list('manufacture', 'mp'),
            'purchases' => $list('purchase', 'pp'),
            // Supply already ordered that arrives after it is needed: to be brought forward, not ordered again.
            'expedite' => $list(null, 'ep'),
            'runs' => MrpRun::latest('id')->limit(10)->get(['id', 'run_date', 'horizon_days']),
            'warehouseId' => $this->mrp->defaultWarehouseId(),
        ]);
    }

    public function run(Request $request)
    {
        $data = $request->validate(['horizon_days' => 'required|integer|min:1|max:365', 'bucket' => 'nullable|in:day,week']);
        // One run at a time: a second press joins the run already under way.
        if ($active = $this->mrp->active()) {
            return redirect()->route('manufacturing.mrp.index', ['run' => $active->id])->with('success', 'تخطيط الاحتياجات يعمل الآن، وتظهر نتائجه هنا عند اكتماله.');
        }
        // Worked out in the background: a large plant takes longer than a page does.
        $run = $this->mrp->start((int) $data['horizon_days'], null, $data['bucket'] ?? 'week');
        RunMrp::dispatch($run->id, (int) $run->company_id);
        $run->refresh();

        return redirect()->route('manufacturing.mrp.index', ['run' => $run->id])->with('success', $run->status === 'done'
            ? 'اكتمل تشغيل تخطيط الاحتياجات: '.$run->suggestions()->where('action', 'new')->count().' اقتراحاً.'
            : 'بدأ تشغيل تخطيط الاحتياجات في الخلفية، وتظهر نتائجه هنا عند اكتماله.');
    }

    /** The projected balance of a run: every planned item, period by period. */
    public function projection(Request $request, MrpRun $run): Response
    {
        $filters = $request->validate(['search' => 'nullable|string|max:100', 'product_id' => 'nullable|integer', 'only' => 'nullable|in:short,planned']);
        $cells = fn () => DB::table('mrp_periods')->where('mrp_run_id', $run->id);
        $items = ListSearch::paginate(
            Product::query()->whereIn('id', $cells()
                ->when(($filters['only'] ?? null) === 'short', fn ($q) => $q->where('balance', '<', 0))
                ->when(($filters['only'] ?? null) === 'planned', fn ($q) => $q->where('planned', '>', 0))->select('product_id'))
                ->when($filters['product_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
                ->orderBy('name_ar')->orderBy('id')->select(['id', 'name_ar', 'sku', 'reorder_level', 'lead_time_days']),
            $filters['search'] ?? null,
            fn ($q, $pattern) => $q->where('name_ar', 'like', $pattern)->orWhere('sku', 'like', $pattern),
            $this->perPage($request, 20),
        );
        $rows = $cells()->whereIn('product_id', $items->pluck('id'))->orderBy('period')->get()->groupBy('product_id');
        $columns = $rows->flatten(1)->map(fn ($r) => substr((string) $r->period, 0, 10))->unique()->sort()->values();

        return Inertia::render('Manufacturing/Mrp/Projection', [
            'run' => $run->only(['id', 'run_date', 'horizon_days', 'bucket', 'status']),
            'columns' => $columns,
            'items' => $items->through(function ($p) use ($rows) {
                $own = $rows->get($p->id, collect());
                $first = $own->first();

                return [
                    'id' => $p->id, 'name' => $p->name_ar, 'sku' => $p->sku, 'reorder_level' => (float) $p->reorder_level, 'lead_time_days' => (int) $p->lead_time_days,
                    // Stock when the run was worked out: the first period's balance with its movements taken back.
                    'opening' => $first ? round((float) $first->balance - (float) $first->receipts - (float) $first->planned + (float) $first->demand, 4) : 0.0,
                    'periods' => $own->mapWithKeys(fn ($r) => [substr((string) $r->period, 0, 10) => [
                        'demand' => (float) $r->demand, 'receipts' => (float) $r->receipts, 'planned' => (float) $r->planned, 'release' => (float) $r->planned_release, 'balance' => (float) $r->balance,
                    ]]),
                ];
            }),
            'filters' => $filters,
            'hasGrid' => $cells()->exists(),
        ]);
    }

    /** Where a run stands; the page asks while it waits. */
    public function status(MrpRun $run)
    {
        // No queue worker picked it up (a small install without one): it is worked out here instead.
        if ($run->status === 'queued' && $run->created_at->lt(now()->subSeconds(self::QUEUE_GRACE_SECONDS))) {
            @set_time_limit(1800);
            try {
                $this->mrp->execute($run);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $run = $this->mrp->expire($run);

        return response()->json(['status' => $run->status, 'error' => $run->error, 'suggestions' => $run->status === 'done' ? $run->suggestions()->where('action', 'new')->count() : null]);
    }

    public function convertPurchase(Request $request)
    {
        $data = $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer']);
        $pr = $this->mrp->convertToPurchaseRequest($data['ids']);

        return redirect()->route('purchases.requests.show', $pr->id)->with('success', "أُنشئ طلب الشراء {$pr->request_number}");
    }

    public function convertProduction(Request $request, MrpSuggestion $suggestion)
    {
        $data = $request->validate(['warehouse_id' => 'required|tenant_exists:warehouses,id']);
        $order = $this->mrp->convertToProductionOrder($suggestion, (int) $data['warehouse_id']);

        return redirect()->route('manufacturing.orders.show', $order)->with('success', "أُنشئ أمر الإنتاج {$order->order_number}");
    }

    public function dismiss(MrpSuggestion $suggestion)
    {
        // Only a suggestion nothing was made from: a converted one keeps the link to its document.
        MrpSuggestion::whereKey($suggestion->id)->where('status', 'new')->update(['status' => 'dismissed']);

        return back();
    }

    public function capacity(Request $request, CapacityPlanner $planner): Response
    {
        $scheduler = app(FiniteScheduler::class);

        return Inertia::render('Manufacturing/Capacity/Index', ['rows' => $planner->load(8), 'late' => $scheduler->late(), 'scheduledAt' => $scheduler->lastRun()]);
    }

    /** Lay every open operation on its work centre's free time, the most urgent orders first. */
    public function schedule(FiniteScheduler $scheduler)
    {
        @set_time_limit(600);
        $done = $scheduler->run();

        return back()->with('success', "جُدولت {$done['operations']} عملية في {$done['orders']} أمر إنتاج: {$done['late']} أمر ينتهي بعد موعده، و{$done['unscheduled']} عملية لم تُجدول");
    }
}
