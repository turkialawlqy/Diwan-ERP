<?php

namespace App\Services\Manufacturing;

use App\Models\ProductionOrder;
use App\Models\ProductionTimeLog;
use App\Models\WorkCenter;
use App\Services\TenantManager;
use App\Support\DateRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ManufacturingReports
{
    /** Planned against actual cost of one production order. */
    public function costSheet(ProductionOrder $order): array
    {
        $order->loadMissing(['product:id,name_ar,sku', 'materials.product:id,name_ar,sku,average_cost', 'operations.workCenter']);
        $materials = $order->materials->map(fn ($m) => [
            'product' => $m->product?->name_ar, 'planned' => (float) $m->planned_quantity, 'issued' => $m->netIssued(),
            'cost' => (float) $m->cost, 'planned_cost' => round((float) $m->planned_quantity * (float) ($m->product?->average_cost ?? 0), 2),
        ])->values()->all();
        $operations = $order->operations->map(function ($o) {
            $rate = (float) ($o->workCenter?->hourlyCost() ?? 0);

            return [
                'name' => $o->name, 'work_center' => $o->workCenter?->name, 'planned_minutes' => (float) $o->planned_minutes, 'actual_minutes' => (float) $o->actual_minutes,
                'cost' => round((float) $o->labour_cost + (float) $o->overhead_cost, 2), 'planned_cost' => round((float) $o->planned_minutes / 60 * $rate, 2),
            ];
        })->values()->all();

        $plannedMaterial = array_sum(array_column($materials, 'planned_cost'));
        $plannedConversion = array_sum(array_column($operations, 'planned_cost'));
        $received = (float) $order->received_quantity;

        return [
            'materials' => $materials, 'operations' => $operations,
            'planned' => ['material' => round($plannedMaterial, 2), 'conversion' => round($plannedConversion, 2), 'total' => round($plannedMaterial + $plannedConversion, 2)],
            'actual' => ['material' => (float) $order->material_cost, 'labour' => (float) $order->labour_cost, 'overhead' => (float) $order->overhead_cost, 'total' => $order->accumulatedCost()],
            'unit_cost' => $received > 0 ? round((float) $order->transferred_cost / $received, 4) : null,
            'variance' => (float) $order->variance,
            // An order kept at standard: its standard, and why it cost more or less once it is closed.
            'standard' => $order->atStandard() ? [
                'unit_cost' => (float) $order->standard_unit_cost,
                'material_price' => (float) $order->variance_material_price, 'material_usage' => (float) $order->variance_material_usage,
                'conversion' => (float) $order->variance_conversion, 'other' => (float) $order->variance_other,
            ] : null,
        ];
    }

    /** Cost still in work in progress, as the database works it out (the same sum as ProductionOrder::wipBalance). */
    protected const WIP = 'ROUND(material_cost + labour_cost + overhead_cost - transferred_cost - variance, 2)';

    /** Open orders and what each still holds in work in progress, the largest first; the database filters and sorts. */
    public function wip(?int $limit = null): array
    {
        return $this->wipOrders()->with('product:id,name_ar')->orderByRaw(self::WIP.' DESC')->orderBy('id')->when($limit, fn ($q) => $q->limit($limit))
            ->get(['id', 'order_number', 'product_id', 'status', 'material_cost', 'labour_cost', 'overhead_cost', 'transferred_cost', 'variance', 'actual_start'])
            ->map(fn ($o) => [
                'id' => $o->id, 'number' => $o->order_number, 'product' => $o->product?->name_ar, 'status' => $o->status,
                'wip' => $o->wipBalance(), 'material' => (float) $o->material_cost, 'labour' => (float) $o->labour_cost, 'overhead' => (float) $o->overhead_cost,
                'age_days' => $o->actual_start ? (int) $o->actual_start->diffInDays(now()) : 0,
            ])->all();
    }

    /** All the cost sitting in work in progress: one sum, no order is loaded. */
    public function wipTotal(): float
    {
        return round((float) $this->wipOrders()->sum(DB::raw(self::WIP)), 2);
    }

    protected function wipOrders(): Builder
    {
        return ProductionOrder::whereIn('status', ['released', 'in_progress', 'completed'])->whereRaw(self::WIP.' <> 0');
    }

    /** Finished orders of the period by product: grouped by the database, whatever their number. */
    public function summary(Carbon $from, Carbon $to): array
    {
        $rows = ProductionOrder::join('products as p', 'p.id', '=', 'production_orders.product_id')
            ->whereIn('production_orders.status', ['completed', 'closed'])->tap(fn ($q) => DateRange::apply($q, 'production_orders.actual_end', $from, $to))
            ->groupBy('production_orders.product_id', 'p.name_ar')->orderBy('p.name_ar')
            ->selectRaw('p.name_ar as product, COUNT(*) as orders, SUM(production_orders.received_quantity) as quantity, SUM(production_orders.scrap_quantity) as scrap, SUM(production_orders.transferred_cost) as cost, SUM(production_orders.variance) as variance')
            ->toBase()->get();
        $byProduct = $rows->map(fn ($r) => [
            'product' => $r->product, 'orders' => (int) $r->orders, 'quantity' => round((float) $r->quantity, 4),
            'scrap' => round((float) $r->scrap, 4), 'cost' => round((float) $r->cost, 2), 'variance' => round((float) $r->variance, 2),
        ])->all();

        return ['orders' => (int) $rows->sum('orders'), 'by_product' => $byProduct, 'totals' => [
            'quantity' => round(array_sum(array_column($byProduct, 'quantity')), 4), 'scrap' => round(array_sum(array_column($byProduct, 'scrap')), 4),
            'cost' => round(array_sum(array_column($byProduct, 'cost')), 2), 'variance' => round(array_sum(array_column($byProduct, 'variance')), 2),
        ]];
    }

    /** Closed orders kept at standard, by product: output at standard against what it cost, and the variance by cause. */
    public function variances(Carbon $from, Carbon $to): array
    {
        $o = 'production_orders.';
        $rows = ProductionOrder::join('products as p', 'p.id', '=', $o.'product_id')
            ->where($o.'status', 'closed')->whereNotNull($o.'standard_unit_cost')->tap(fn ($q) => DateRange::apply($q, $o.'actual_end', $from, $to))
            ->groupBy($o.'product_id', 'p.name_ar')->orderBy('p.name_ar')
            ->selectRaw("p.name_ar as product, COUNT(*) as orders, SUM({$o}received_quantity) as quantity, SUM({$o}transferred_cost) as standard, SUM({$o}material_cost + {$o}labour_cost + {$o}overhead_cost) as actual, SUM({$o}variance_material_price) as material_price, SUM({$o}variance_material_usage) as material_usage, SUM({$o}variance_conversion) as conversion, SUM({$o}variance_other) as other, SUM({$o}variance) as variance")
            ->toBase()->get();

        return $rows->map(fn ($r) => [
            'product' => $r->product, 'orders' => (int) $r->orders, 'quantity' => round((float) $r->quantity, 4), 'standard' => round((float) $r->standard, 2), 'actual' => round((float) $r->actual, 2),
            'material_price' => round((float) $r->material_price, 2), 'material_usage' => round((float) $r->material_usage, 2), 'conversion' => round((float) $r->conversion, 2),
            'other' => round((float) $r->other, 2), 'variance' => round((float) $r->variance, 2),
        ])->all();
    }

    /** Planned against consumed quantities by material, over closed orders. */
    public function materialUsage(Carbon $from, Carbon $to): array
    {
        return DB::table('production_order_materials as m')->join('production_orders as o', 'o.id', '=', 'm.production_order_id')->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('o.company_id', app(TenantManager::class)->getTenantId())->tap(fn ($q) => DateRange::apply($q, 'o.planned_start', $from, $to))->where('o.status', '!=', 'cancelled')
            ->groupBy('m.product_id', 'p.name_ar')->selectRaw('m.product_id, p.name_ar as product, SUM(m.planned_quantity) as planned, SUM(m.issued_quantity - m.returned_quantity) as used, SUM(m.cost) as cost')
            ->get()->map(fn ($r) => ['product' => $r->product, 'planned' => (float) $r->planned, 'used' => (float) $r->used, 'cost' => round((float) $r->cost, 2), 'variance_qty' => round((float) $r->used - (float) $r->planned, 4)])->all();
    }

    /** Hours worked against capacity per work centre. */
    public function utilization(Carbon $from, Carbon $to): array
    {
        $days = max(1, $from->diffInWeekdays($to) + 1);

        // One grouped read for every work centre, not one per centre.
        $worked = DateRange::apply(ProductionTimeLog::query(), 'date', $from, $to)->groupBy('work_center_id')
            ->selectRaw('work_center_id, SUM(minutes) as minutes')->toBase()->pluck('minutes', 'work_center_id');

        return WorkCenter::where('is_active', true)->orderBy('code')->get()->map(function ($wc) use ($worked, $days) {
            $minutes = (float) ($worked[$wc->id] ?? 0);
            $capacity = $wc->dailyMinutes() * $days;

            return ['code' => $wc->code, 'name' => $wc->name, 'minutes' => $minutes, 'capacity_minutes' => round($capacity, 2), 'pct' => $capacity > 0 ? round($minutes / $capacity * 100, 1) : 0];
        })->all();
    }
}
