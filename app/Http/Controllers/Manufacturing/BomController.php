<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Models\Bom;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Routing;
use App\Models\SubcontractOrder;
use App\Services\Manufacturing\StandardCostService;
use App\Services\TenantManager;
use App\Support\ListSearch;
use App\Support\PickerOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BomController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate(['search' => 'nullable|string|max:100']);
        $boms = ListSearch::paginate(
            Bom::with('product:id,name_ar,sku')->withCount('items')->orderBy('product_id')->orderByDesc('is_default')->orderBy('id'),
            $filters['search'] ?? null,
            fn ($q, $pattern) => $q->where('name', 'like', $pattern)->orWhere('code', 'like', $pattern)->orWhereIn('product_id', ListSearch::productIds($pattern)),
            $this->perPage($request, 25),
        );
        // Material cost of the lists on this page only, summed by the database: no line is loaded.
        $costs = DB::table('bom_items as i')->join('products as p', 'p.id', '=', 'i.component_id')->whereIn('i.bom_id', $boms->pluck('id'))->groupBy('i.bom_id')
            ->selectRaw('i.bom_id, SUM(i.quantity * (1 + i.scrap_percent / 100.0) * COALESCE(p.average_cost, 0)) as cost')->pluck('cost', 'bom_id');

        return Inertia::render('Manufacturing/Boms/Index', ['filters' => $filters, 'boms' => $boms->through(fn (Bom $b) => [
            'id' => $b->id, 'code' => $b->code, 'name' => $b->name, 'version' => $b->version, 'is_default' => $b->is_default, 'is_active' => $b->is_active,
            'product' => $b->product?->name_ar, 'items_count' => $b->items_count, 'output_quantity' => (float) $b->output_quantity,
            // One unit at the components' average cost, with scrap allowances.
            'unit_cost' => round((float) ($costs[$b->id] ?? 0) * (1 + (float) $b->scrap_percent / 100) / max(0.0001, (float) $b->output_quantity), 4),
        ])]);
    }

    /** Work out the standard cost of every item kept at standard from its list and routing. */
    public function standardCosts(StandardCostService $standards)
    {
        $updated = $standards->rollUp();

        return back()->with('success', "حُدّثت التكلفة المعيارية لعدد {$updated} من المنتجات المكلَّفة معياريًا.");
    }

    public function create(): Response
    {
        return $this->form(new Bom(['output_quantity' => 1, 'scrap_percent' => 0, 'version' => '1', 'is_default' => true, 'is_active' => true]));
    }

    public function edit(Bom $bom): Response
    {
        return $this->form($bom->load('items'));
    }

    protected function form(Bom $bom): Response
    {
        return Inertia::render('Manufacturing/Boms/Form', [
            'bom' => $bom,
            'products' => PickerOptions::from(Product::where('is_active', true)->where('type', '!=', 'service')->orderBy('name_ar'), ['id', 'name_ar', 'sku', 'average_cost'], [$bom->product_id, ...$bom->items->pluck('component_id')->all()]),
            'routings' => Routing::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        $bom = DB::transaction(fn () => $this->save(new Bom, $request));

        return redirect()->route('manufacturing.boms.index')->with('success', "تم حفظ قائمة المواد «{$bom->name}».");
    }

    public function update(Request $request, Bom $bom)
    {
        DB::transaction(fn () => $this->save($bom, $request));

        return redirect()->route('manufacturing.boms.index')->with('success', 'تم تحديث قائمة المواد.');
    }

    public function destroy(Bom $bom)
    {
        if (ProductionOrder::where('bom_id', $bom->id)->exists() || SubcontractOrder::where('bom_id', $bom->id)->exists() || DB::table('assembly_orders')->where('bom_id', $bom->id)->exists()) {
            $bom->update(['is_active' => false, 'is_default' => false]);

            return back()->with('success', 'القائمة مستعملة في أوامر فأُوقفت ولم تُحذف.');
        }
        $bom->items()->delete();
        $bom->delete();

        return back()->with('success', 'تم حذف قائمة المواد.');
    }

    protected function save(Bom $bom, Request $request): Bom
    {
        $data = $request->validate([
            'product_id' => 'required|tenant_exists:products,id',
            'code' => 'nullable|string|max:30',
            'name' => 'required|string|max:255',
            'version' => 'required|string|max:20',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'output_quantity' => 'required|numeric|min:0.0001',
            'scrap_percent' => 'required|numeric|min:0|max:100',
            'routing_id' => 'nullable|tenant_exists:routings,id',
            'notes' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1|max:2000',
            'items.*.component_id' => 'required|integer|different:product_id',
            'items.*.quantity' => 'required|numeric|min:0.0001',
            'items.*.scrap_percent' => 'nullable|numeric|min:0|max:100',
        ]);
        $components = collect($data['items'])->pluck('component_id')->map(fn ($i) => (int) $i)->all();
        // The company's own items, checked in one read whatever the number of lines.
        if (Product::whereIn('id', array_unique($components))->count() !== count(array_unique($components))) {
            throw ValidationException::withMessages(['items' => 'أحد مكونات القائمة غير موجود في الأصناف.']);
        }
        $this->guardCycle((int) $data['product_id'], $components, $bom->id);

        $bom->fill(collect($data)->except('items')->all() + ['is_default' => $request->boolean('is_default'), 'is_active' => $request->boolean('is_active', true)])->save();
        if ($bom->is_default) {
            Bom::where('product_id', $bom->product_id)->whereKeyNot($bom->id)->update(['is_default' => false]);
        }
        $bom->items()->delete();
        $stamp = now();
        $rows = array_map(fn ($item) => [
            'company_id' => $bom->company_id, 'bom_id' => $bom->id, 'component_id' => $item['component_id'], 'quantity' => $item['quantity'],
            'scrap_percent' => $item['scrap_percent'] ?? 0, 'created_at' => $stamp, 'updated_at' => $stamp,
        ], $data['items']);
        // Written in batches: a list of two thousand lines is a handful of statements.
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('bom_items')->insert($chunk);
        }

        return $bom;
    }

    /** A product cannot end up among its own components, however deep. */
    protected function guardCycle(int $productId, array $componentIds, ?int $ignoreBomId): void
    {
        // Level by level: one read per depth of the structure, not one per component.
        $seen = [];
        $level = array_values(array_unique($componentIds));
        while ($level) {
            if (in_array($productId, $level, true)) {
                throw ValidationException::withMessages(['items' => 'القائمة تحتوي المنتج نفسه ضمن مكوناتها (حلقة مغلقة).']);
            }
            $seen += array_fill_keys($level, true);
            $next = [];
            foreach (array_chunk($level, 1000) as $chunk) {
                $ids = DB::table('bom_items as i')->join('boms as b', 'b.id', '=', 'i.bom_id')->where('b.company_id', $this->companyId())->where('b.is_active', true)
                    ->whereIn('b.product_id', $chunk)->when($ignoreBomId, fn ($q) => $q->where('b.id', '!=', $ignoreBomId))->distinct()->pluck('i.component_id');
                foreach ($ids as $id) {
                    $next[(int) $id] = true;
                }
            }
            $level = array_keys(array_diff_key($next, $seen));
        }
    }

    protected function companyId(): int
    {
        return (int) app(TenantManager::class)->getTenantId();
    }
}
