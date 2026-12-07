<?php

namespace App\Services\Manufacturing;

use App\Models\Bom;
use App\Models\InventoryStock;
use App\Models\MrpRun;
use App\Models\MrpSuggestion;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\PurchaseRequest;
use App\Models\Warehouse;
use App\Services\Purchases\PurchaseCycleService;
use App\Services\TenantManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Material requirements planning. Demand (open sales orders, materials still
 * to be drawn by open production orders, reorder levels) is netted against
 * supply (stock, open purchase orders, open production and subcontract
 * orders). A shortage of a manufactured item becomes a production suggestion
 * and pushes its components' demand down the bill of materials; a shortage of
 * anything else becomes a purchase suggestion.
 */
class MrpService
{
    public function __construct(protected ProductionService $production, protected PurchaseCycleService $purchases) {}

    /** Plan now and return the finished run. */
    public function run(int $horizonDays = 30, ?string $notes = null, string $bucket = 'week'): MrpRun
    {
        return $this->execute($this->start($horizonDays, $notes, $bucket));
    }

    /** A run waiting to be worked out (in the background by RunMrp, or at once by execute). */
    public function start(int $horizonDays = 30, ?string $notes = null, string $bucket = 'week'): MrpRun
    {
        return MrpRun::create(['run_date' => Carbon::today()->toDateString(), 'horizon_days' => $horizonDays, 'bucket' => $bucket === 'day' ? 'day' : 'week', 'status' => 'queued', 'notes' => $notes, 'created_by' => auth()->id()]);
    }

    /** The planning run nobody finished yet, if there is one: a second is not started beside it. */
    public function active(): ?MrpRun
    {
        return MrpRun::whereIn('status', ['queued', 'running'])->latest('id')->first();
    }

    /**
     * Work out a waiting run. It is claimed by its status first, so a run asked for twice (a job delivered
     * again, the page stepping in for a queue that is not running) is planned once.
     */
    public function execute(MrpRun $run): MrpRun
    {
        if (MrpRun::whereKey($run->id)->where('status', 'queued')->update(['status' => 'running', 'started_at' => now(), 'error' => null]) === 0) {
            return $run->refresh();
        }
        try {
            DB::transaction(fn () => $this->plan($run));
        } catch (Throwable $e) {
            MrpRun::whereKey($run->id)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => now()]);

            throw $e;
        }
        MrpRun::whereKey($run->id)->update(['status' => 'done', 'finished_at' => now()]);

        return $run->refresh();
    }

    /** A run left "running" by a worker that died is closed as failed so that planning can be asked for again. */
    public function expire(MrpRun $run, int $minutes = 30): MrpRun
    {
        MrpRun::whereKey($run->id)->where('status', 'running')->where('started_at', '<', now()->subMinutes($minutes))
            ->update(['status' => 'failed', 'error' => 'توقف التشغيل قبل اكتماله. أعد تشغيل التخطيط.', 'finished_at' => now()]);

        return $run->refresh();
    }

    protected function plan(MrpRun $run): void
    {
        $today = Carbon::today()->toDateString();
        $horizon = Carbon::today()->addDays((int) $run->horizon_days)->toDateString();
        $company = $this->companyId();

        // Plain rows, not models: a plant has tens of thousands of BOM lines. The default wins (last).
        $boms = Bom::where('is_active', true)->orderBy('is_default')->orderBy('id')->toBase()->get(['id', 'product_id', 'output_quantity', 'scrap_percent'])->keyBy('product_id');
        $lines = [];
        foreach ($boms->pluck('id')->chunk(1000) as $ids) {
            foreach (DB::table('bom_items')->whereIn('bom_id', $ids)->orderBy('id')->get(['bom_id', 'component_id', 'quantity', 'scrap_percent']) as $line) {
                $lines[$line->bom_id][] = $line;
            }
        }
        foreach ($boms as $bom) {
            $bom->items = $lines[$bom->id] ?? [];
        }
        unset($lines);

        // Everything is dated: what is needed on a day, what arrives on a day. Overdue counts as today.
        $day = fn ($date) => max($today, substr((string) ($date ?: $today), 0, 10));
        $demand = []; // product => [day => quantity]
        $supply = []; // product => [[date, qty, ref], ...]
        $need = function (int $productId, float $qty, string $date) use (&$demand) {
            $demand[$productId][$date] = ($demand[$productId][$date] ?? 0) + $qty;
        };
        $receipt = function (int $productId, float $qty, string $date, ?string $ref) use (&$supply) {
            if ($qty > 0) {
                $supply[$productId][] = ['date' => $date, 'qty' => $qty, 'ref' => $ref];
            }
        };

        // 1. open sales orders, on their delivery date
        foreach (DB::table('sales_order_items as i')->join('sales_orders as o', 'o.id', '=', 'i.sales_order_id')
            ->where('o.company_id', $company)->whereIn('o.status', ['confirmed', 'partially_delivered'])->whereNotNull('i.product_id')
            ->whereRaw('i.quantity > i.delivered_quantity')
            ->get(['i.product_id', 'i.quantity', 'i.delivered_quantity', 'o.delivery_date', 'o.order_date']) as $i) {
            $date = $day($i->delivery_date ?? $i->order_date);
            if ($date <= $horizon) {
                $need((int) $i->product_id, (float) $i->quantity - (float) $i->delivered_quantity, $date);
            }
        }
        // 2. materials still to be drawn by open production orders, when each order starts
        foreach (DB::table('production_order_materials as m')->join('production_orders as o', 'o.id', '=', 'm.production_order_id')
            ->where('o.company_id', $company)->whereIn('o.status', ['released', 'in_progress'])
            ->get(['m.product_id', 'm.planned_quantity', 'm.issued_quantity', 'm.returned_quantity', 'o.planned_start']) as $m) {
            $left = (float) $m->planned_quantity - ((float) $m->issued_quantity - (float) $m->returned_quantity);
            $date = $day($m->planned_start);
            // The horizon bounds every demand, not only sales orders.
            if ($left > 0 && $date <= $horizon) {
                $need((int) $m->product_id, $left, $date);
            }
        }

        // supply on its way, each on the day it is expected (of the whole company, as demand and stock are)
        foreach (DB::table('purchase_order_items as i')->join('purchase_orders as o', 'o.id', '=', 'i.purchase_order_id')
            ->where('o.company_id', $company)->whereIn('o.status', ['approved', 'pending', 'partially_received', 'partially_invoiced'])->whereNotNull('i.product_id')
            ->get(['i.product_id', 'i.quantity', 'i.received_quantity', 'o.expected_delivery_date', 'o.order_number']) as $i) {
            $receipt((int) $i->product_id, (float) $i->quantity - (float) $i->received_quantity, $day($i->expected_delivery_date), $i->order_number);
        }
        foreach (DB::table('production_orders')->where('company_id', $company)->whereIn('status', ['released', 'in_progress'])
            ->get(['product_id', 'quantity', 'received_quantity', 'planned_end', 'planned_start', 'scheduled_end', 'order_number']) as $o) {
            // The finite schedule knows better than the due date when the order will really be finished.
            $receipt((int) $o->product_id, (float) $o->quantity - (float) $o->received_quantity, $day($o->scheduled_end ?? $o->planned_end ?? $o->planned_start), $o->order_number);
        }
        foreach (DB::table('subcontract_orders')->where('company_id', $company)->whereIn('status', ['sent', 'partially_received'])
            ->get(['product_id', 'quantity', 'received_quantity', 'expected_date', 'order_number']) as $o) {
            $receipt((int) $o->product_id, (float) $o->quantity - (float) $o->received_quantity, $day($o->expected_date), $o->order_number);
        }
        // What an earlier run already became and is still on its way (a draft production order, a purchase
        // request not ordered yet) is supply too: running again does not ask for the same shortage twice.
        $converted = DB::table('mrp_suggestions')->where('company_id', $company)->where('status', 'converted');
        $drafts = DB::table('production_orders')->where('company_id', $company)->where('status', 'draft')
            ->whereIn('id', (clone $converted)->where('converted_type', 'production_order')->pluck('converted_id'))->get(['id', 'product_id', 'quantity', 'planned_start', 'planned_end', 'order_number'])->keyBy('id');
        foreach ($drafts as $o) {
            $receipt((int) $o->product_id, (float) $o->quantity, $day($o->planned_end ?? $o->planned_start), $o->order_number);
        }
        foreach (DB::table('production_order_materials')->whereIn('production_order_id', $drafts->keys())->get(['production_order_id', 'product_id', 'planned_quantity']) as $m) {
            $need((int) $m->product_id, (float) $m->planned_quantity, $day($drafts[$m->production_order_id]->planned_start));
        }
        foreach (DB::table('mrp_suggestions as s')->join('purchase_requests as r', 'r.id', '=', 's.converted_id')
            ->where('s.company_id', $company)->where('s.status', 'converted')->where('s.converted_type', 'purchase_request')->whereIn('r.status', ['draft', 'pending', 'approved'])
            ->get(['s.product_id', 's.quantity', 's.due_date', 'r.required_date', 'r.request_number']) as $r) {
            $receipt((int) $r->product_id, (float) $r->quantity, $day($r->due_date ?? $r->required_date), $r->request_number);
        }

        // top-down: an item's level is deeper than every item that uses it
        // (settled pass by pass until nothing moves, however deep the structure is; a loop of BOMs, which the BOM
        // screen refuses, stops after as many passes as there are BOMs instead of running for ever)
        $level = [];
        for ($pass = 0, $moved = true; $moved && $pass <= $boms->count(); $pass++) {
            $moved = false;
            foreach ($boms as $pid => $bom) {
                foreach ($bom->items as $item) {
                    if (($level[$item->component_id] ?? 0) < ($level[$pid] ?? 0) + 1) {
                        $level[$item->component_id] = ($level[$pid] ?? 0) + 1;
                        $moved = true;
                    }
                }
            }
        }
        // Only the items planning can touch: demanded, made, a component, or kept above a reorder level;
        // the rest of a large item file is never read.
        $ids = array_fill_keys(array_keys($demand), true) + array_fill_keys($boms->keys()->all(), true);
        foreach ($boms as $bom) {
            foreach ($bom->items as $item) {
                $ids[$item->component_id] = true;
            }
        }
        $columns = ['id', 'reorder_level', 'reorder_quantity', 'lead_time_days', 'type'];
        $products = Product::where('is_active', true)->where('reorder_level', '>', 0)->toBase()->get($columns)->keyBy('id')->all();
        foreach (array_chunk(array_keys($ids), 1000) as $chunk) {
            $products += Product::where('is_active', true)->whereIn('id', $chunk)->toBase()->get($columns)->keyBy('id')->all();
        }
        $ids = array_keys($ids + $products);
        usort($ids, fn ($a, $b) => ($level[$a] ?? 0) <=> ($level[$b] ?? 0) ?: $a <=> $b);

        $onHand = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $onHand += InventoryStock::select('product_id', DB::raw('SUM(quantity) as q'))->whereIn('product_id', $chunk)->groupBy('product_id')->pluck('q', 'product_id')->map(fn ($v) => (float) $v)->all();
        }

        // The period a day falls in: the day itself, or its week (from Saturday); never before today.
        $weekly = $run->bucket !== 'day';
        $periodOf = [];
        $period = function (string $date) use (&$periodOf, $weekly, $today) {
            return $periodOf[$date] ??= $weekly ? max($today, Carbon::parse($date)->startOfWeek(Carbon::SATURDAY)->toDateString()) : $date;
        };

        $rows = [];
        $grid = []; // the projected balance, item by item and period by period
        $stamp = now();
        foreach ($ids as $pid) {
            $p = $products[$pid] ?? null;
            if (! $p || $p->type === 'service') {
                continue;
            }
            $safety = (float) ($p->reorder_level ?? 0);
            $lot = (float) ($p->reorder_quantity ?? 0);
            $lead = (int) $p->lead_time_days;
            $bom = $boms->get($pid);
            $base = ['company_id' => $run->company_id, 'mrp_run_id' => $run->id, 'product_id' => $pid, 'type' => $bom ? 'manufacture' : 'purchase', 'status' => 'new', 'created_at' => $stamp, 'updated_at' => $stamp];

            // What is needed, period by period; each period is due on its first day of demand.
            $periods = $safety > 0 ? [$period($today) => ['date' => null, 'qty' => 0.0]] : [];
            $days = $demand[$pid] ?? [];
            ksort($days);
            foreach ($days as $date => $qty) {
                $key = $period($date);
                $periods[$key] ??= ['date' => null, 'qty' => 0.0];
                $periods[$key]['date'] ??= $date;
                $periods[$key]['qty'] += $qty;
            }
            ksort($periods);
            $receipts = $supply[$pid] ?? [];
            usort($receipts, fn ($a, $b) => $a['date'] <=> $b['date']);
            $pending = array_sum(array_column($receipts, 'qty'));
            // The projected balance shows supply where it stands today, not where the run asks to bring it.
            $cells = [];
            foreach ($periods as $key => $slot) {
                $cells[$key]['demand'] = $slot['qty'];
            }
            foreach ($receipts as $r) {
                $cells[$period($r['date'])]['receipts'] = ($cells[$period($r['date'])]['receipts'] ?? 0) + $r['qty'];
            }

            $stock = $onHand[$pid] ?? 0.0;
            $balance = $stock;   // projected: stock and what arrived, less what was needed so far, plus what was planned
            $arrived = 0.0;
            $next = 0;
            foreach ($periods as $key => $slot) {
                $slot['date'] ??= $today; // nothing demanded: the reorder level alone, wanted now
                for (; $next < count($receipts) && $period($receipts[$next]['date']) <= $key; $next++) {
                    $balance += $receipts[$next]['qty'];
                    $arrived += $receipts[$next]['qty'];
                    $pending -= $receipts[$next]['qty'];
                }
                $before = $balance;
                $balance -= $slot['qty'];
                if (round($safety - $balance, 4) <= 0.00005) {
                    continue;
                }
                $figures = ['gross_demand' => $slot['qty'], 'on_hand' => round($before - $arrived, 4), 'supply' => round($arrived + $pending, 4)];
                // Stock would run out and a supply already ordered comes later: bring that forward before ordering more.
                for ($i = $next; $i < count($receipts) && $balance < -0.00005; $i++) {
                    $take = round(min($receipts[$i]['qty'], -$balance), 4);
                    if ($take <= 0) {
                        continue;
                    }
                    $rows[] = $base + $figures + ['action' => 'expedite', 'quantity' => $take, 'need_date' => $receipts[$i]['date'], 'due_date' => $slot['date'], 'is_late' => false, 'reference' => $receipts[$i]['ref']];
                    $receipts[$i]['qty'] -= $take;
                    $balance += $take;
                    $arrived += $take;
                    $pending -= $take;
                }
                // Supply still to come keeps the reorder level; what it does not cover is ordered or made.
                $net = round($safety - $balance - max(0.0, $pending), 4);
                if ($net <= 0.00005) {
                    continue;
                }
                $net = max($net, $lot);
                // To be in stock on the due date it is ordered (or started) its lead time earlier; too late already: today.
                $start = Carbon::parse($slot['date'])->subDays($lead)->toDateString();
                $rows[] = $base + $figures + ['action' => 'new', 'quantity' => $net, 'need_date' => max($start, $today), 'due_date' => $slot['date'], 'is_late' => $start < $today, 'reference' => null];
                $balance += $net;
                $cells[$key]['planned'] = ($cells[$key]['planned'] ?? 0) + $net;
                $release = $period(max($start, $today));
                $cells[$release]['planned_release'] = ($cells[$release]['planned_release'] ?? 0) + $net;
                if ($bom) {
                    // Its components are needed the day it starts.
                    $runs = $net / max(0.0001, (float) $bom->output_quantity);
                    foreach ($bom->items as $item) {
                        $need((int) $item->component_id, round((float) $item->quantity * $runs * (1 + (float) $item->scrap_percent / 100) * (1 + (float) $bom->scrap_percent / 100), 4), max($start, $today));
                    }
                }
            }
            // Stock left at the end of each period: what there was, plus what arrives and is planned, less what is needed.
            ksort($cells);
            $left = $stock;
            foreach ($cells as $key => $cell) {
                $cell += ['demand' => 0.0, 'receipts' => 0.0, 'planned' => 0.0, 'planned_release' => 0.0];
                $left += $cell['receipts'] + $cell['planned'] - $cell['demand'];
                if ($cell['demand'] || $cell['receipts'] || $cell['planned'] || $cell['planned_release']) {
                    $grid[] = ['company_id' => $run->company_id, 'mrp_run_id' => $run->id, 'product_id' => $pid, 'period' => $key, 'demand' => round($cell['demand'], 4),
                        'receipts' => round($cell['receipts'], 4), 'planned' => round($cell['planned'], 4), 'planned_release' => round($cell['planned_release'], 4), 'balance' => round($left, 4)];
                }
            }
            if (count($grid) >= 500) {
                DB::table('mrp_periods')->insert($grid);
                $grid = [];
            }
        }
        if ($grid) {
            DB::table('mrp_periods')->insert($grid);
        }
        // Written in batches, not one statement per suggestion.
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('mrp_suggestions')->insert($chunk);
        }
    }

    /** Turn the chosen purchase suggestions into one purchase request. */
    public function convertToPurchaseRequest(array $suggestionIds): ?PurchaseRequest
    {
        return DB::transaction(function () use ($suggestionIds) {
            // Read under lock: a second click finds them converted.
            $rows = MrpSuggestion::with('product:id,name_ar,purchase_price')->whereIn('id', $suggestionIds)->where('type', 'purchase')->where('action', 'new')->where('status', 'new')->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['ids' => 'اختر اقتراحات شراء جديدة.']);
            }
            // The request asks for the goods by the earliest day any of them must be in stock.
            $needBy = $rows->min(fn ($s) => $s->due_date ?? $s->need_date);
            $request = $this->purchases->createRequest(
                ['request_date' => now()->toDateString(), 'required_date' => $needBy?->toDateString(), 'notes' => 'من تخطيط الاحتياجات (MRP)'],
                $rows->map(fn ($s) => ['product_id' => $s->product_id, 'item_name' => $s->product?->name_ar ?? '—', 'quantity' => $s->quantity, 'estimated_price' => $s->product?->purchase_price ?? 0])->all(),
            );
            MrpSuggestion::whereIn('id', $rows->pluck('id'))->update(['status' => 'converted', 'converted_type' => 'purchase_request', 'converted_id' => $request->id]);

            return $request;
        });
    }

    public function convertToProductionOrder(MrpSuggestion $suggestion, int $warehouseId): ProductionOrder
    {
        return DB::transaction(function () use ($suggestion, $warehouseId) {
            $suggestion = MrpSuggestion::whereKey($suggestion->id)->lockForUpdate()->firstOrFail();
            if ($suggestion->type !== 'manufacture' || $suggestion->action !== 'new' || $suggestion->status !== 'new') {
                throw ValidationException::withMessages(['id' => 'الاقتراح ليس أمر إنتاج جديداً.']);
            }
            $order = $this->production->create([
                'product_id' => $suggestion->product_id, 'quantity' => $suggestion->quantity, 'warehouse_id' => $warehouseId,
                'planned_start' => $suggestion->need_date?->toDateString(), 'planned_end' => ($suggestion->due_date ?? $suggestion->need_date)?->toDateString(), 'notes' => 'من تخطيط الاحتياجات (MRP)',
            ]);
            $suggestion->update(['status' => 'converted', 'converted_type' => 'production_order', 'converted_id' => $order->id]);

            return $order;
        });
    }

    public function defaultWarehouseId(): ?int
    {
        return Warehouse::where('is_active', true)->orderByDesc('is_main')->value('id');
    }

    protected function companyId(): int
    {
        return (int) app(TenantManager::class)->getTenantId();
    }
}
