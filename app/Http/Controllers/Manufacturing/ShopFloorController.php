<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderOperation;
use App\Services\Manufacturing\ProductionService;
use App\Support\ListSearch;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The workshop's screen: what is open to work on, and a quick way to report time and output. */
class ShopFloorController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate(['search' => 'nullable|string|max:100']);
        // A page at a time: a large plant has thousands of open operations.
        $open = fn () => ProductionOrder::whereIn('status', ['released', 'in_progress']);
        $operations = ListSearch::paginate(
            ProductionOrderOperation::with(['order:id,order_number,product_id,quantity', 'order.product:id,name_ar', 'workCenter:id,code,name'])
                ->whereIn('production_order_id', $open()->select('id'))
                ->where('status', '!=', 'done')->orderBy('planned_date')->orderBy('seq')->orderBy('id'),
            $filters['search'] ?? null,
            fn ($q, $pattern) => $q->whereIn('production_order_id', $open()->where('order_number', 'like', $pattern)->select('id')),
            $this->perPage($request, 30),
        )->through(fn ($o) => [
            'id' => $o->id, 'seq' => $o->seq, 'name' => $o->name, 'status' => $o->status, 'planned_minutes' => (float) $o->planned_minutes, 'actual_minutes' => (float) $o->actual_minutes,
            'completed' => (float) $o->completed_quantity, 'planned_date' => $o->planned_date?->toDateString(), 'work_center' => $o->workCenter?->name, 'work_center_id' => $o->work_center_id,
            'order_id' => $o->production_order_id, 'order_number' => $o->order?->order_number, 'product' => $o->order?->product?->name_ar, 'quantity' => (float) $o->order?->quantity,
        ]);

        return Inertia::render('Manufacturing/ShopFloor/Index', [
            'operations' => $operations, 'filters' => $filters,
            'employees' => Employee::where('status', '!=', 'terminated')->orderBy('name')->limit(300)->get(['id', 'name']),
        ]);
    }

    public function log(Request $request, ProductionService $production)
    {
        $data = $request->validate([
            'operation_id' => 'required|integer', 'minutes' => 'required|numeric|min:0.01', 'quantity' => 'nullable|numeric|min:0', 'employee_id' => 'nullable|tenant_exists:employees,id',
        ]);
        $op = ProductionOrderOperation::findOrFail($data['operation_id']);
        $order = ProductionOrder::findOrFail($op->production_order_id);
        $production->logTime($order, $data + ['work_center_id' => $op->work_center_id, 'date' => now()->toDateString()]);

        return back()->with('success', 'سُجّل الوقت والإنتاج.');
    }
}
