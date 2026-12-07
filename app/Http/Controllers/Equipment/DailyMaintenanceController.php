<?php

namespace App\Http\Controllers\Equipment;

use App\Http\Controllers\Controller;
use App\Models\DailyMaintenanceItem;
use App\Models\Equipment;
use App\Models\EquipmentDailyMaintenance;
use App\Models\EquipmentDailyMaintenanceLine;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * «الصيانة اليومية للمعدات»: for each equipment and day, which items of the company's maintenance list were done
 * (engine oil, filters, greasing...). The list starts with the default items and the company adds its own. The report
 * shows each equipment with its maintenance table: a row per day and a column per item.
 */
class DailyMaintenanceController extends Controller
{
    /** The day's sheet: every working equipment and what was done to it that day. */
    public function index(Request $request)
    {
        DailyMaintenanceItem::ensureDefaults();
        $date = $this->day($request->input('date'));
        $equipment = Equipment::where('status', '!=', 'out_of_service')->orderBy('code')->get(['id', 'code', 'name', 'category', 'status']);
        $done = EquipmentDailyMaintenance::whereDate('date', $date)->with('lines.item:id,name')->get()->keyBy('equipment_id');

        $rows = $equipment->map(fn ($e) => [
            'equipment' => $e,
            'record' => ($r = $done[$e->id] ?? null) ? [
                'id' => $r->id, 'technician' => $r->technician, 'notes' => $r->notes,
                'items' => $r->lines->map(fn ($l) => $l->item?->name)->filter()->values(),
            ] : null,
        ])->values();

        return Inertia::render('Equipment/DailyMaintenance/Index', [
            'date' => $date,
            'rows' => $rows,
            'counts' => ['total' => $rows->count(), 'done' => $rows->whereNotNull('record')->count(), 'missing' => $rows->whereNull('record')->count()],
        ]);
    }

    public function create(Request $request)
    {
        DailyMaintenanceItem::ensureDefaults();

        return Inertia::render('Equipment/DailyMaintenance/Form', [
            'record' => null,
            'equipment' => $this->equipmentList(),
            'items' => $this->itemList(),
            'defaults' => ['equipment_id' => $request->integer('equipment_id') ?: '', 'date' => $this->day($request->input('date'))],
        ]);
    }

    public function store(Request $request)
    {
        [$data, $lines] = $this->validated($request);
        $this->assertFirstOfTheDay($data['equipment_id'], $data['date']);

        $record = DB::transaction(function () use ($data, $lines) {
            $record = EquipmentDailyMaintenance::create($data + ['created_by' => auth()->id()]);
            $record->lines()->createMany($lines);

            return $record;
        });

        return redirect()->route('equipment.daily-maintenance.index', ['date' => $record->date->toDateString()])->with('success', 'تم تسجيل الصيانة اليومية للمعدة');
    }

    public function edit(EquipmentDailyMaintenance $record)
    {
        $record->load('lines');

        return Inertia::render('Equipment/DailyMaintenance/Form', [
            'record' => $record->only(['id', 'equipment_id', 'technician', 'hours_reading', 'km_reading', 'notes']) + [
                'date' => $record->date->toDateString(),
                'lines' => $record->lines->map(fn ($l) => $l->only(['item_id', 'quantity', 'notes']))->values(),
            ],
            'equipment' => $this->equipmentList($record->equipment_id),
            // An item switched off later still shows on the records that used it.
            'items' => $this->itemList($record->lines->pluck('item_id')->all()),
            'defaults' => null,
        ]);
    }

    public function update(Request $request, EquipmentDailyMaintenance $record)
    {
        [$data, $lines] = $this->validated($request);
        if ((int) $data['equipment_id'] !== (int) $record->equipment_id || $data['date'] !== $record->date->toDateString()) {
            $this->assertFirstOfTheDay($data['equipment_id'], $data['date'], $record->id);
        }
        DB::transaction(function () use ($record, $data, $lines) {
            $record->update($data);
            $record->lines()->delete();
            $record->lines()->createMany($lines);
        });

        return redirect()->route('equipment.daily-maintenance.index', ['date' => $record->date->toDateString()])->with('success', 'تم تحديث الصيانة اليومية');
    }

    public function destroy(EquipmentDailyMaintenance $record)
    {
        $date = $record->date->toDateString();
        $record->delete();

        return redirect()->route('equipment.daily-maintenance.index', ['date' => $date])->with('success', 'تم حذف الصيانة اليومية');
    }

    /** The report: each equipment with its maintenance table over the period (a row per day, a column per item). */
    public function report(Request $request)
    {
        DailyMaintenanceItem::ensureDefaults();
        $from = $this->day($request->input('from'), now()->startOfMonth()->toDateString());
        $to = $this->day($request->input('to'));
        $equipmentId = $request->integer('equipment_id') ?: null;

        $records = EquipmentDailyMaintenance::whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->when($equipmentId, fn ($q) => $q->where('equipment_id', $equipmentId))
            ->with(['lines', 'equipment' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name', 'category', 'plate_number')])
            ->orderBy('date')->get();

        // Columns: the active items, plus any switched-off item that was done in the period.
        $used = $records->flatMap(fn ($r) => $r->lines->pluck('item_id'))->unique()->all();
        $items = $this->itemList($used);

        $groups = $records->filter(fn ($r) => $r->equipment)->groupBy('equipment_id')->map(function ($rows) {
            return [
                'equipment' => $rows->first()->equipment->only(['id', 'code', 'name', 'category', 'plate_number']),
                'rows' => $rows->map(fn ($r) => [
                    'id' => $r->id, 'date' => $r->date->toDateString(), 'technician' => $r->technician,
                    'hours_reading' => $r->hours_reading, 'km_reading' => $r->km_reading, 'notes' => $r->notes,
                    'lines' => $r->lines->mapWithKeys(fn ($l) => [$l->item_id => ['quantity' => $l->quantity, 'notes' => $l->notes]]),
                ])->values(),
                // How many times each item was done in the period.
                'totals' => $rows->flatMap(fn ($r) => $r->lines->pluck('item_id'))->countBy(),
            ];
        })->sortBy('equipment.code')->values();

        return Inertia::render('Equipment/DailyMaintenance/Report', [
            'filters' => ['from' => $from, 'to' => $to, 'equipment_id' => $equipmentId ?: ''],
            'equipment' => Equipment::orderBy('code')->get(['id', 'code', 'name']),
            'items' => $items,
            'groups' => $groups,
        ]);
    }

    /** «بنود الصيانة»: the company's list, where new items are added. */
    public function items()
    {
        DailyMaintenanceItem::ensureDefaults();
        $usage = EquipmentDailyMaintenanceLine::whereIn('item_id', DailyMaintenanceItem::pluck('id'))->selectRaw('item_id, count(*) as n')->groupBy('item_id')->pluck('n', 'item_id');

        return Inertia::render('Equipment/DailyMaintenance/Items', [
            'items' => DailyMaintenanceItem::orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'sort_order', 'is_active'])
                ->map(fn ($i) => $i->toArray() + ['used' => (int) ($usage[$i->id] ?? 0)]),
        ]);
    }

    public function storeItem(Request $request)
    {
        DailyMaintenanceItem::ensureDefaults();
        $data = $request->validate(['name' => ['required', 'string', 'max:120', $this->uniqueName()]], ['name.unique' => 'هذا البند موجود في قائمة بنود الصيانة.']);
        $item = DailyMaintenanceItem::create(['name' => trim($data['name']), 'sort_order' => (int) DailyMaintenanceItem::max('sort_order') + 1, 'is_active' => true]);

        // The entry form adds an item without leaving the page.
        if ($request->wantsJson()) {
            return response()->json(['item' => $item->only(['id', 'name', 'is_active'])], 201);
        }

        return back()->with('success', 'تمت إضافة بند الصيانة');
    }

    public function updateItem(Request $request, DailyMaintenanceItem $item)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', $this->uniqueName($item->id)],
            'is_active' => 'required|boolean',
        ], ['name.unique' => 'هذا البند موجود في قائمة بنود الصيانة.']);
        $item->update(['name' => trim($data['name']), 'is_active' => (bool) $data['is_active']]);

        return back()->with('success', 'تم تحديث بند الصيانة');
    }

    public function destroyItem(DailyMaintenanceItem $item)
    {
        if (EquipmentDailyMaintenanceLine::where('item_id', $item->id)->exists()) {
            throw ValidationException::withMessages(['item' => 'هذا البند مسجَّل في صيانة سابقة فلا يُحذف؛ أوقفه ليختفي من الإدخال الجديد.']);
        }
        $item->delete();

        return back()->with('success', 'تم حذف بند الصيانة');
    }

    protected function day(?string $value, ?string $default = null): string
    {
        try {
            return $value ? Carbon::parse($value)->toDateString() : ($default ?? now()->toDateString());
        } catch (\Throwable) {
            return $default ?? now()->toDateString();
        }
    }

    protected function equipmentList(?int $include = null)
    {
        return Equipment::where(fn ($q) => $q->where('status', '!=', 'out_of_service')->when($include, fn ($q) => $q->orWhere('id', $include)))
            ->orderBy('code')->get(['id', 'code', 'name', 'meter_type', 'current_hours', 'current_km']);
    }

    protected function itemList(array $include = [])
    {
        return DailyMaintenanceItem::where(fn ($q) => $q->where('is_active', true)->when($include, fn ($q) => $q->orWhereIn('id', $include)))
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'is_active']);
    }

    protected function uniqueName(?int $except = null)
    {
        return Rule::unique('equipment_daily_maintenance_items', 'name')->where('company_id', app(TenantManager::class)->getTenantId())->ignore($except);
    }

    /** @return array{0: array, 1: array} the record's fields and the lines of the items done */
    protected function validated(Request $request): array
    {
        $data = $request->validate([
            'equipment_id' => 'required|tenant_exists:equipment,id',
            'date' => 'required|date|before_or_equal:today',
            'technician' => 'nullable|string|max:120',
            'hours_reading' => 'nullable|numeric|min:0',
            'km_reading' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1',
            'lines.*.item_id' => 'required|distinct|tenant_exists:equipment_daily_maintenance_items,id',
            'lines.*.quantity' => 'nullable|numeric|min:0',
            'lines.*.notes' => 'nullable|string|max:255',
        ], ['lines.required' => 'حدّد بند صيانة واحدًا على الأقل.', 'lines.min' => 'حدّد بند صيانة واحدًا على الأقل.']);

        $lines = collect($data['lines'])->map(fn ($l) => [
            'item_id' => (int) $l['item_id'],
            'quantity' => ($l['quantity'] ?? '') === '' ? null : (float) $l['quantity'],
            'notes' => ($l['notes'] ?? '') ?: null,
        ])->values()->all();
        unset($data['lines']);
        $data['date'] = Carbon::parse($data['date'])->toDateString();

        return [$data, $lines];
    }

    protected function assertFirstOfTheDay(int|string $equipmentId, string $date, ?int $except = null): void
    {
        $exists = EquipmentDailyMaintenance::where('equipment_id', $equipmentId)->whereDate('date', $date)->when($except, fn ($q) => $q->whereKeyNot($except))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['equipment_id' => 'لهذه المعدة صيانة يومية مسجَّلة في هذا اليوم؛ عدّلها بدل إضافة أخرى.']);
        }
    }
}
