<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Models\GoodsReceiptItem;
use App\Models\Product;
use App\Models\ProductionOrderOperation;
use App\Models\ProductionReceipt;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\WorkCenter;
use App\Services\Documents\DocumentNumberService;
use App\Services\Manufacturing\QualityService;
use App\Support\PickerOptions;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class QcInspectionController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate(['result' => 'nullable|in:pending,pass,fail,partial', 'source' => 'nullable|in:production,purchase']);
        $types = ['production' => (new ProductionReceipt)->getMorphClass(), 'purchase' => (new GoodsReceiptItem)->getMorphClass()];

        return Inertia::render('Manufacturing/Quality/Inspections/Index', [
            'inspections' => QcInspection::with('product:id,name_ar')->when($filters['result'] ?? null, fn ($q, $v) => $q->where('result', $v))
                ->when($filters['source'] ?? null, fn ($q, $v) => $q->where('source_type', $types[$v]))->orderByDesc('id')->paginate($this->perPage($request, 15))->withQueryString(),
            'filters' => $filters,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Manufacturing/Quality/Inspections/Create', [
            'products' => PickerOptions::from(Product::where('is_active', true)->orderBy('name_ar'), ['id', 'name_ar', 'sku']),
            'plans' => QcPlan::where('is_active', true)->get(['id', 'name', 'product_id', 'applies_to']),
        ]);
    }

    public function store(Request $request, DocumentNumberService $numbers)
    {
        $data = $request->validate(['product_id' => 'required|tenant_exists:products,id', 'qc_plan_id' => 'nullable|tenant_exists:qc_plans,id', 'inspected_quantity' => 'required|numeric|min:0.0001', 'notes' => 'nullable|string|max:1000']);
        $inspection = QcInspection::create($data + [
            'inspection_number' => $numbers->next('qc_inspection', now()), 'inspection_date' => now()->toDateString(),
            'accepted_quantity' => 0, 'rejected_quantity' => 0, 'rework_quantity' => 0, 'result' => 'pending', 'disposition' => 'accept', 'inspector_id' => auth()->id(),
        ]);

        return redirect()->route('manufacturing.inspections.show', $inspection)->with('success', 'فُتح الفحص.');
    }

    public function show(QcInspection $inspection): Response
    {
        $inspection->load(['plan', 'product:id,name_ar,sku']);

        $kind = app(QualityService::class)->kind($inspection);
        $source = $inspection->source;
        $from = null;
        $serials = [];
        if ($source instanceof ProductionReceipt && $source->order) {
            $from = ['number' => $source->order->order_number, 'url' => route('manufacturing.orders.show', $source->order->id)];
        } elseif ($source instanceof GoodsReceiptItem && $source->receipt) {
            $from = ['number' => $source->receipt->receipt_number, 'url' => route('purchases.receipts.show', $source->receipt->id), 'supplier' => $source->receipt->supplier?->name,
                'open' => round((float) $source->quantity - (float) $source->invoiced_quantity - (float) $source->returned_quantity, 4)];
            $serials = array_values((array) ($source->serials ?? []));
        }
        $operation = $inspection->rework_operation_id ? ProductionOrderOperation::with('workCenter:id,name')->find($inspection->rework_operation_id) : null;

        return Inertia::render('Manufacturing/Quality/Inspections/Show', [
            'inspection' => $inspection, 'kind' => $kind, 'from' => $from, 'serials' => $serials,
            'workCenters' => $kind === 'production' && $inspection->result === 'pending' ? WorkCenter::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']) : [],
            'reworkOperation' => $operation ? ['id' => $operation->id, 'name' => $operation->name, 'work_center' => ['name' => $operation->workCenter?->name]] : null,
        ]);
    }

    public function complete(Request $request, QcInspection $inspection, QualityService $quality)
    {
        $data = $request->validate([
            'accepted' => 'required|numeric|min:0', 'rejected' => 'required|numeric|min:0', 'rework' => 'nullable|numeric|min:0',
            'disposition' => 'nullable|in:accept,scrap,rework,return', 'values' => 'nullable|array', 'notes' => 'nullable|string|max:1000',
            'rework_work_center_id' => 'nullable|tenant_exists:work_centers,id', 'rework_minutes' => 'nullable|numeric|min:0|max:1000000',
            'serials' => 'nullable|array|max:5000', 'serials.*' => 'string|max:100',
        ]);
        $results = $inspection->plan ? $quality->evaluate($inspection->plan->checks ?? [], $data['values'] ?? []) : null;
        $quality->complete($inspection, ['accepted' => $data['accepted'], 'rejected' => $data['rejected'], 'rework' => $data['rework'] ?? 0, 'disposition' => $data['disposition'] ?? null, 'results' => $results, 'notes' => $data['notes'] ?? null,
            'rework_work_center_id' => $data['rework_work_center_id'] ?? null, 'rework_minutes' => $data['rework_minutes'] ?? 0, 'serials' => $data['serials'] ?? []]);

        return redirect()->route('manufacturing.inspections.show', $inspection)->with('success', 'اكتمل الفحص.');
    }
}
