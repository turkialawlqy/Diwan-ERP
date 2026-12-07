<?php

namespace App\Services\Manufacturing;

use App\Http\Controllers\InventoryReportController;
use App\Models\ProductBatch;
use App\Models\ProductionOrder;
use App\Models\ProductSerial;
use App\Services\TenantManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where a lot came from and where it went. A lot is a batch (the same number of the same item, in whatever
 * warehouse) or one serial number. Backwards: the document that made it and the lots that document consumed,
 * and so on down to the purchases. Forwards: the documents that consumed it and the lots they made, and so on
 * up to the sales. Read from the stock movements (batches) and the serial events; nothing is stored for it.
 */
class TraceabilityService
{
    /** Movement types by which a document takes materials in, gives some back, and puts its product in stock. */
    public const CONSUMED = ['production_out', 'subcontract_out', 'process_out', 'assembly_out'];

    public const RETURNED = ['production_return'];

    public const MADE = ['production_in', 'subcontract_in', 'process_in', 'assembly_in'];

    /** Moves between warehouses and corrections of a document: not part of a lot's story. */
    protected const IGNORED = ['transfer_in', 'transfer_out', 'revaluation'];

    protected const DEPTH = 8;

    protected const CHILDREN = 200;

    /** Lots whose number is, or starts with, the text. */
    public function search(string $term, int $limit = 30): array
    {
        $term = trim($term);
        if ($term === '') {
            return [];
        }
        $find = function (string $pattern) use ($limit) {
            $batches = ProductBatch::with('product:id,name_ar,sku')->where('batch_number', 'like', $pattern)->orderBy('id')->limit($limit * 3)->get()
                ->unique(fn ($b) => $b->product_id.'|'.$b->batch_number)->take($limit)->map(fn ($b) => $this->batchLot($b));
            $serials = ProductSerial::with('product:id,name_ar,sku')->where('serial_number', 'like', $pattern)->orderBy('id')->limit($limit)->get()->map(fn ($s) => $this->serialLot($s));

            return $batches->concat($serials)->values()->all();
        };

        // The exact number first, then what starts with the text.
        return $find($term) ?: $find($term.'%');
    }

    /** @return array{lot: array, origin: array, usage: array}|null */
    public function trace(string $kind, int $id): ?array
    {
        $lot = $kind === 'serial'
            ? (($s = ProductSerial::with('product:id,name_ar,sku')->find($id)) ? $this->serialLot($s) : null)
            : (($b = ProductBatch::with('product:id,name_ar,sku')->find($id)) ? $this->batchLot($b) : null);
        if (! $lot) {
            return null;
        }
        $seenBack = [];
        $seenForward = [];

        return ['lot' => $lot, 'origin' => $this->origin($lot, 0, $seenBack), 'usage' => $this->usage($lot, 0, $seenForward)];
    }

    // ------------------------------------------------------------------ the two directions

    /** The documents that put the lot in stock; one that made it lists what it consumed. */
    protected function origin(array $lot, int $depth, array &$seen): array
    {
        if ($depth >= self::DEPTH || isset($seen[$lot['key']])) {
            return [];
        }
        $seen[$lot['key']] = true;
        $nodes = [];
        foreach ($this->events($lot)->filter(fn ($e) => (float) $e->quantity > 0 && ! in_array($e->type, self::RETURNED, true)) as $event) {
            $node = $this->document($event);
            if (in_array($event->type, self::MADE, true)) {
                $node['children'] = array_map(fn ($input) => $input + ['children' => $input['lot'] ? $this->origin($input['lot'], $depth + 1, $seen) : []], $this->lotsOf($event, self::CONSUMED));
            }
            $nodes[] = $node;
        }

        return $nodes;
    }

    /** The documents that took the lot out of stock; one that consumed it lists what it made. */
    protected function usage(array $lot, int $depth, array &$seen): array
    {
        if ($depth >= self::DEPTH || isset($seen[$lot['key']])) {
            return [];
        }
        $seen[$lot['key']] = true;
        $nodes = [];
        foreach ($this->events($lot)->filter(fn ($e) => (float) $e->quantity < 0) as $event) {
            $node = $this->document($event);
            if (in_array($event->type, self::CONSUMED, true)) {
                $node['children'] = array_map(fn ($output) => $output + ['children' => $output['lot'] ? $this->usage($output['lot'], $depth + 1, $seen) : []], $this->lotsOf($event, self::MADE));
            }
            $nodes[] = $node;
        }

        return $nodes;
    }

    // ------------------------------------------------------------------ reading

    /** A lot's own movements, one line per document and type (signed quantity, oldest first). */
    protected function events(array $lot): Collection
    {
        if ($lot['kind'] === 'serial') {
            $rows = DB::table('product_serial_events')->where('company_id', $this->companyId())->where('product_serial_id', $lot['id'])
                ->orderBy('id')->get(['type', 'direction', 'source_type', 'source_id', 'reference', 'date'])
                ->map(fn ($e) => (object) ['type' => $e->type, 'quantity' => $e->direction === 'in' ? 1.0 : -1.0, 'source_type' => $e->source_type, 'source_id' => $e->source_id, 'reference' => $e->reference, 'date' => $e->date]);
        } else {
            $rows = DB::table('stock_movements')->where('company_id', $this->companyId())->whereIn('batch_id', $lot['batch_ids'])
                ->groupBy('type', 'source_type', 'source_id')->orderByRaw('MIN(id)')
                ->selectRaw('type, source_type, source_id, MAX(reference) as reference, MIN(date) as date, SUM(quantity) as quantity')->get();
        }

        // What a document gave back is taken off what it took: a material issued and returned whole was not used.
        $taken = $rows->filter(fn ($e) => in_array($e->type, self::CONSUMED, true))->keyBy(fn ($e) => $e->source_type.'|'.$e->source_id);
        foreach ($rows as $e) {
            $took = in_array($e->type, self::RETURNED, true) ? ($taken[$e->source_type.'|'.$e->source_id] ?? null) : null;
            if ($took) {
                $took->quantity = (float) $took->quantity + (float) $e->quantity;
                $e->quantity = 0;
            }
        }

        return $rows->reject(fn ($e) => in_array($e->type, self::IGNORED, true) || abs((float) $e->quantity) < 0.00005)->take(self::CHILDREN)->values();
    }

    /**
     * The lots a document took in (CONSUMED, less what it gave back) or put out (MADE): batches from its
     * movements, serials from their events, and items without tracking by their name alone.
     *
     * @return array<int, array{product: string, quantity: float, lot: ?array}>
     */
    protected function lotsOf(object $event, array $types): array
    {
        if (! $event->source_type || ! $event->source_id) {
            return [];
        }
        $consumed = $types === self::CONSUMED;
        $rows = DB::table('stock_movements as m')->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('m.company_id', $this->companyId())->where('m.source_type', $event->source_type)->where('m.source_id', $event->source_id)
            ->whereIn('m.type', $consumed ? [...self::CONSUMED, ...self::RETURNED] : self::MADE)
            ->groupBy('m.product_id', 'm.batch_id', 'p.name_ar', 'p.tracking')->orderByRaw('MIN(m.id)')
            ->selectRaw('m.product_id, m.batch_id, p.name_ar, p.tracking, SUM(m.quantity) as quantity')->limit(self::CHILDREN)->get();

        $batches = ProductBatch::with('product:id,name_ar,sku')->whereIn('id', $rows->pluck('batch_id')->filter())->get()->keyBy('id');
        $lots = [];
        foreach ($rows as $row) {
            $quantity = round(abs((float) $row->quantity), 4);
            if ($quantity < 0.00005 || $row->tracking === 'serial') {
                continue;
            }
            $lots[] = ['product' => $row->name_ar, 'quantity' => $quantity, 'lot' => $row->batch_id && isset($batches[$row->batch_id]) ? $this->batchLot($batches[$row->batch_id]) : null];
        }
        // Serial-tracked items: each unit the document took or made.
        $serials = ProductSerial::with('product:id,name_ar,sku')->whereIn('id', DB::table('product_serial_events')->where('company_id', $this->companyId())
            ->where('source_type', $event->source_type)->where('source_id', $event->source_id)->where('direction', $consumed ? 'out' : 'in')
            ->when(! $consumed, fn ($q) => $q->whereIn('type', self::MADE))->select('product_serial_id'))
            // A unit the document took and gave back was not consumed.
            ->when($consumed, fn ($q) => $q->whereNotIn('id', DB::table('product_serial_events')->where('company_id', $this->companyId())
                ->where('source_type', $event->source_type)->where('source_id', $event->source_id)->where('direction', 'in')->whereIn('type', self::RETURNED)->select('product_serial_id')))
            ->limit(self::CHILDREN)->get();
        foreach ($serials as $serial) {
            $lots[] = ['product' => (string) $serial->product?->name_ar, 'quantity' => 1.0, 'lot' => $this->serialLot($serial)];
        }

        return $lots;
    }

    // ------------------------------------------------------------------ shapes

    protected function batchLot(ProductBatch $batch): array
    {
        // The same number of the same item is one lot, whatever warehouse holds it.
        $rows = ProductBatch::where('product_id', $batch->product_id)->where('batch_number', $batch->batch_number)->get(['id', 'quantity']);

        return [
            'kind' => 'batch', 'id' => $batch->id, 'key' => "batch:{$batch->product_id}:{$batch->batch_number}", 'number' => $batch->batch_number,
            'product' => $batch->product?->name_ar, 'sku' => $batch->product?->sku, 'on_hand' => round((float) $rows->sum('quantity'), 4),
            'expiry_date' => $batch->expiry_date?->toDateString(), 'batch_ids' => $rows->pluck('id')->all(),
        ];
    }

    protected function serialLot(ProductSerial $serial): array
    {
        return [
            'kind' => 'serial', 'id' => $serial->id, 'key' => "serial:{$serial->id}", 'number' => $serial->serial_number,
            'product' => $serial->product?->name_ar, 'sku' => $serial->product?->sku, 'status' => $serial->status,
        ];
    }

    /** A document of a lot's story: what it is, its number and date, whom it was with, and where to open it. */
    protected function document(object $event): array
    {
        $source = $event->source_type && $event->source_id && class_exists($event->source_type) && is_subclass_of($event->source_type, Model::class)
            ? $event->source_type::find($event->source_id) : null;
        $party = null;
        foreach (['customer', 'supplier'] as $relation) {
            if ($source && method_exists($source, $relation)) {
                $party = $source->{$relation}?->name ?? $source->{$relation}?->name_ar ?? $party;
            }
        }

        return [
            'type' => $event->type, 'label' => InventoryReportController::MOVEMENT_LABELS[$event->type] ?? ($event->type ?: 'حركة مخزون'),
            'reference' => $event->reference ?: ($source?->order_number ?? $source?->invoice_number ?? null),
            'date' => $event->date ? substr((string) $event->date, 0, 10) : null, 'quantity' => round(abs((float) $event->quantity), 4), 'party' => $party,
            'url' => $source instanceof ProductionOrder ? route('manufacturing.orders.show', $source->id) : null,
            'children' => [],
        ];
    }

    protected function companyId(): int
    {
        return (int) app(TenantManager::class)->getTenantId();
    }
}
