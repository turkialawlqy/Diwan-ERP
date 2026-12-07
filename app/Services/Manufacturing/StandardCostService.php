<?php

namespace App\Services\Manufacturing;

use App\Models\Bom;
use App\Models\Product;
use App\Models\ProductionOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Standard costing of manufactured items. An item kept at standard has a cost per unit rolled up from its bill
 * of materials and routing; its production orders put finished goods in stock at that cost, and what the order
 * really cost beyond (or below) it is a variance, split by cause when the order closes.
 */
class StandardCostService
{
    /**
     * Work out the standard of every item kept at standard that has an active bill of materials, deepest level
     * first so that a sub-assembly's new standard is what its parents are costed with.
     *
     * @return int how many items were updated
     */
    public function rollUp(): int
    {
        return DB::transaction(function () {
            // Plain rows: the default list of each product wins (last).
            $boms = Bom::where('is_active', true)->orderBy('is_default')->orderBy('id')->toBase()->get(['id', 'product_id', 'output_quantity', 'scrap_percent', 'routing_id'])->keyBy('product_id');
            if ($boms->isEmpty()) {
                return 0;
            }
            $lines = [];
            foreach ($boms->pluck('id')->chunk(1000) as $ids) {
                foreach (DB::table('bom_items')->whereIn('bom_id', $ids)->orderBy('id')->get(['bom_id', 'component_id', 'quantity', 'scrap_percent']) as $line) {
                    $lines[$line->bom_id][] = $line;
                }
            }
            // An item is deeper than every item that uses it.
            $level = [];
            for ($pass = 0, $moved = true; $moved && $pass <= $boms->count(); $pass++) {
                $moved = false;
                foreach ($boms as $pid => $bom) {
                    foreach ($lines[$bom->id] ?? [] as $item) {
                        if (($level[$item->component_id] ?? 0) < ($level[$pid] ?? 0) + 1) {
                            $level[$item->component_id] = ($level[$pid] ?? 0) + 1;
                            $moved = true;
                        }
                    }
                }
            }
            $ids = $boms->keys()->all();
            foreach ($lines as $items) {
                foreach ($items as $item) {
                    $ids[] = (int) $item->component_id;
                }
            }
            $products = [];
            foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
                $products += Product::whereIn('id', $chunk)->toBase()->get(['id', 'costing_method', 'standard_cost', 'average_cost', 'purchase_price'])->keyBy('id')->all();
            }
            // Minutes of each routing at the work centre's rates: run time only, a unit at a time.
            $conversion = [];
            foreach (DB::table('routing_operations as o')->join('work_centers as w', 'w.id', '=', 'o.work_center_id')->whereIn('o.routing_id', $boms->pluck('routing_id')->filter()->unique())
                ->get(['o.routing_id', 'o.run_minutes', 'w.efficiency', 'w.labour_rate_per_hour', 'w.overhead_rate_per_hour']) as $op) {
                $hours = (float) $op->run_minutes / (max(1.0, (float) $op->efficiency) / 100) / 60;
                $conversion[$op->routing_id]['labour'] = ($conversion[$op->routing_id]['labour'] ?? 0) + $hours * (float) $op->labour_rate_per_hour;
                $conversion[$op->routing_id]['overhead'] = ($conversion[$op->routing_id]['overhead'] ?? 0) + $hours * (float) $op->overhead_rate_per_hour;
            }

            $made = $boms->keys()->all();
            usort($made, fn ($a, $b) => ($level[$b] ?? 0) <=> ($level[$a] ?? 0) ?: $a <=> $b);
            $updated = 0;
            $stamp = now();
            foreach ($made as $pid) {
                $product = $products[$pid] ?? null;
                if (! $product || $product->costing_method !== 'standard') {
                    continue;
                }
                $bom = $boms[$pid];
                $material = 0.0;
                foreach ($lines[$bom->id] ?? [] as $item) {
                    $material += (float) $item->quantity * (1 + (float) $item->scrap_percent / 100) * self::componentCost($products[$item->component_id] ?? null);
                }
                $material = round($material * (1 + (float) $bom->scrap_percent / 100) / max(0.0001, (float) $bom->output_quantity), 4);
                $labour = round((float) ($conversion[$bom->routing_id]['labour'] ?? 0), 4);
                $overhead = round((float) ($conversion[$bom->routing_id]['overhead'] ?? 0), 4);
                $total = round($material + $labour + $overhead, 4);
                DB::table('products')->where('id', $pid)->update([
                    'standard_material_cost' => $material, 'standard_labour_cost' => $labour, 'standard_overhead_cost' => $overhead,
                    'standard_cost' => $total, 'standard_cost_at' => $stamp, 'updated_at' => $stamp,
                ]);
                $product->standard_cost = $total; // its parents, coming next, are costed with it
                $updated++;
            }

            return $updated;
        });
    }

    /** What a component counts for in a standard: its own standard when it is kept at one, else what it costs now. */
    public static function componentCost(?object $product): float
    {
        if (! $product) {
            return 0.0;
        }
        if ($product->costing_method === 'standard' && (float) $product->standard_cost > 0) {
            return (float) $product->standard_cost;
        }

        return (float) $product->average_cost ?: (float) $product->purchase_price;
    }

    /** An order of an item kept at standard takes the standard as it is the day it is released. */
    public function freeze(ProductionOrder $order): void
    {
        $product = Product::findOrFail($order->product_id);
        if ($product->costing_method !== 'standard') {
            return;
        }
        if ((float) $product->standard_cost <= 0) {
            throw ValidationException::withMessages(['order' => 'المنتج يُكلَّف بالتكلفة المعيارية ولا تكلفة معيارية له بعد. احتسبها من قوائم المواد أو أدخلها في بطاقة الصنف.']);
        }
        $order->update([
            'standard_unit_cost' => $product->standard_cost,
            'standard_conversion_unit_cost' => round((float) $product->standard_labour_cost + (float) $product->standard_overhead_cost, 4),
        ]);
        foreach ($order->materials()->with('product:id,costing_method,standard_cost,average_cost,purchase_price')->get() as $material) {
            $material->update(['standard_unit_cost' => round(self::componentCost($material->product), 4)]);
        }
    }

    /**
     * Why an order kept at standard cost more (positive) or less than its standard, adding up to the amount
     * left in work in progress: the price of the materials, how much of them was used, the labour and overhead,
     * and what none of these explains (the standard having changed since, rounding).
     *
     * @return array{material_price: float, material_usage: float, conversion: float, other: float}
     */
    public function analyse(ProductionOrder $order, float $total): array
    {
        // Units costed at standard: the good ones and those written off as abnormal scrap.
        $units = (float) $order->received_quantity + (float) $order->receipts()->where('status', 'posted')->where('scrap_abnormal', true)->sum('scrap_quantity');
        $share = (float) $order->quantity > 0 ? $units / (float) $order->quantity : 0.0;
        $price = 0.0;
        $usage = 0.0;
        foreach ($order->materials()->get() as $m) {
            $standard = (float) $m->standard_unit_cost;
            $used = $m->netIssued();
            $price += (float) $m->cost - $used * $standard;
            $usage += ($used - (float) $m->planned_quantity * $share) * $standard;
        }
        $price = round($price, 2);
        $usage = round($usage, 2);
        $conversion = round((float) $order->labour_cost + (float) $order->overhead_cost - $units * (float) $order->standard_conversion_unit_cost, 2);

        return ['material_price' => $price, 'material_usage' => $usage, 'conversion' => $conversion, 'other' => round($total - $price - $usage - $conversion, 2)];
    }
}
