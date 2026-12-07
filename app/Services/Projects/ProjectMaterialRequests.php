<?php

namespace App\Services\Projects;

use App\Models\Product;
use App\Models\Project;
use App\Models\ProjectMaterialRequest;
use App\Models\ProjectMaterialRequestItem;
use App\Models\PurchaseRequest;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockService;
use App\Services\Purchases\PurchaseCycleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What the site asks for. A request waits for approval; once approved its lines are served from the project's
 * warehouse (a material issue, charged to the project as any other) and what the warehouse does not hold goes to
 * purchasing as a purchase request tagged with the project. It is fulfilled when every line was issued in full.
 */
class ProjectMaterialRequests
{
    public const STATUSES = ['pending', 'approved', 'rejected', 'fulfilled', 'closed'];

    public function __construct(
        protected ProjectService $projects,
        protected DocumentNumberService $numbers,
        protected StockService $stock,
        protected PurchaseCycleService $purchases,
    ) {}

    public function record(Project $project, array $data): ProjectMaterialRequest
    {
        $this->projects->assertNotClosed($project);

        return DB::transaction(function () use ($project, $data) {
            $request = ProjectMaterialRequest::create([
                'project_id' => $project->id,
                'number' => $this->numbers->nextWithin('project_material_request', $project->code, $project->id),
                'date' => $data['date'], 'required_date' => $data['required_date'] ?? null, 'notes' => $data['notes'] ?? null,
                'status' => 'pending', 'requested_by' => auth()->id(),
            ]);
            // The same material asked for twice on one request is one line.
            $lines = [];
            foreach ($data['lines'] as $line) {
                $key = $line['product_id'].'-'.($line['boq_item_id'] ?? '');
                $lines[$key] ??= ['product_id' => (int) $line['product_id'], 'boq_item_id' => $line['boq_item_id'] ?? null, 'quantity' => 0.0, 'notes' => $line['notes'] ?? null];
                $lines[$key]['quantity'] += (float) $line['quantity'];
            }
            foreach ($lines as $line) {
                $request->items()->create($line);
            }

            return $request;
        });
    }

    public function decide(ProjectMaterialRequest $request, bool $approve, ?string $reason = null): void
    {
        DB::transaction(function () use ($request, $approve, $reason) {
            $request = ProjectMaterialRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== 'pending') {
                throw ValidationException::withMessages(['request' => 'هذا الطلب بُتَّ فيه من قبل.']);
            }
            $user = auth()->user();
            if ($approve && $user && (int) $request->requested_by === (int) $user->id && ! $user->isCompanyOwner()) {
                throw ValidationException::withMessages(['request' => 'لا يمكنك اعتماد طلب مواد قمت بإنشائه؛ يعتمده مستخدم آخر له الصلاحية.']);
            }
            if (! $approve && ! $reason) {
                throw ValidationException::withMessages(['reason' => 'اذكر سبب الرفض.']);
            }
            $request->update(['status' => $approve ? 'approved' : 'rejected', 'approved_by' => auth()->id(), 'approved_at' => now(), 'decision_notes' => $reason]);
        });
    }

    /**
     * Serve lines from the warehouse: each quantity is issued to the project (stock, cost and entry as a material issue).
     *
     * @param  array<int, array{item_id: int, quantity: float|string}>  $lines
     */
    public function issue(ProjectMaterialRequest $request, array $data, array $lines): float
    {
        return DB::transaction(function () use ($request, $data, $lines) {
            $request = ProjectMaterialRequest::with('items', 'project')->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== 'approved') {
                throw ValidationException::withMessages(['request' => 'يُصرف للطلب المعتمد فقط.']);
            }
            $issue = [];
            foreach ($lines as $line) {
                $quantity = round((float) $line['quantity'], 4);
                if ($quantity <= 0) {
                    continue;
                }
                $item = $request->items->firstWhere('id', (int) $line['item_id']) ?? throw ValidationException::withMessages(['lines' => 'سطر لا يخص هذا الطلب.']);
                $left = round((float) $item->quantity - (float) $item->issued_quantity, 4);
                if ($quantity > $left + 0.0001) {
                    $name = Product::whereKey($item->product_id)->value('name_ar');
                    throw ValidationException::withMessages(['lines' => "الكمية المصروفة من «{$name}» أكبر من المتبقي في الطلب ({$left})."]);
                }
                $issue[] = ['product_id' => $item->product_id, 'quantity' => $quantity, 'boq_item_id' => $item->boq_item_id];
                $item->update(['issued_quantity' => round((float) $item->issued_quantity + $quantity, 4)]);
            }
            if (! $issue) {
                throw ValidationException::withMessages(['lines' => 'أدخل كمية لسطر واحد على الأقل.']);
            }
            $value = $this->projects->moveMaterials($request->project, ['date' => $data['date'], 'warehouse_id' => $data['warehouse_id'] ?? null, 'reference' => $request->number], $issue);
            if ($request->items()->whereColumn('issued_quantity', '<', 'quantity')->doesntExist()) {
                $request->update(['status' => 'fulfilled']);
            }

            return $value;
        });
    }

    /** Send what is neither issued nor already on order to purchasing, as one purchase request for the project. */
    public function toPurchase(ProjectMaterialRequest $request): PurchaseRequest
    {
        return DB::transaction(function () use ($request) {
            $request = ProjectMaterialRequest::with('items.product:id,name_ar,purchase_price', 'project')->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== 'approved') {
                throw ValidationException::withMessages(['request' => 'يُحوَّل إلى الشراء الطلب المعتمد فقط.']);
            }
            $lines = [];
            foreach ($request->items as $item) {
                $short = round((float) $item->quantity - (float) $item->issued_quantity - (float) $item->ordered_quantity, 4);
                if ($short <= 0) {
                    continue;
                }
                $lines[] = ['product_id' => $item->product_id, 'item_name' => $item->product?->name_ar ?? '—', 'quantity' => $short, 'estimated_price' => (float) ($item->product?->purchase_price ?? 0)];
                $item->update(['ordered_quantity' => round((float) $item->ordered_quantity + $short, 4)]);
            }
            if (! $lines) {
                throw ValidationException::withMessages(['request' => 'كل كميات الطلب صُرفت أو طُلب شراؤها.']);
            }
            $purchase = $this->purchases->createRequest([
                'branch_id' => $request->project->branch_id, 'request_date' => now()->toDateString(), 'required_date' => $request->required_date?->toDateString(),
                'project_id' => $request->project_id, 'notes' => "طلب مواد الموقع {$request->number} — مشروع {$request->project->code}",
            ], $lines);
            $request->update(['purchase_request_id' => $purchase->id]);

            return $purchase;
        });
    }

    /** Stop serving a request (what was not issued is no longer wanted). */
    public function close(ProjectMaterialRequest $request): void
    {
        DB::transaction(function () use ($request) {
            $request = ProjectMaterialRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! in_array($request->status, ['pending', 'approved'], true)) {
                throw ValidationException::withMessages(['request' => 'هذا الطلب منتهٍ.']);
            }
            $request->update(['status' => 'closed']);
        });
    }

    /** The requests of a project with what its warehouse holds of each line today. */
    public function forProject(Project $project)
    {
        $requests = ProjectMaterialRequest::where('project_id', $project->id)
            ->with(['items.product:id,name_ar,sku', 'items.boqItem:id,code', 'requester:id,name', 'approver:id,name', 'purchaseRequest:id,request_number,status'])
            ->orderByDesc('id')->limit(200)->get();
        $onHand = [];
        foreach ($requests->whereIn('status', ['pending', 'approved'])->flatMap->items->pluck('product_id')->unique() as $productId) {
            $onHand[$productId] = round($this->stock->onHand((int) $productId, $project->warehouse_id), 4);
        }
        $requests->each(fn ($r) => $r->items->each(fn (ProjectMaterialRequestItem $i) => $i->setAttribute('on_hand', $onHand[$i->product_id] ?? null)));

        return $requests;
    }
}
