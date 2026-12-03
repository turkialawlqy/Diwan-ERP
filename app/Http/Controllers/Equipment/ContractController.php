<?php

namespace App\Http\Controllers\Equipment;

use App\Http\Controllers\Controller;
use App\Models\Equipment;
use App\Models\EquipmentBilling;
use App\Models\EquipmentRentalContract;
use App\Models\Project;
use App\Services\Equipment\RentalBilling;
use App\Services\Equipment\RentalContracts;
use App\Services\Tax\TaxProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

/** One rental contract for a group of equipment (each with its own price), billed on one invoice. */
class ContractController extends Controller
{
    public function create(Request $request)
    {
        return Inertia::render('Equipment/Contracts/Create', $this->formData() + ['prefillEquipment' => $request->integer('equipment') ?: null]);
    }

    public function store(Request $request, RentalContracts $contracts)
    {
        $data = $request->validate([
            'type' => 'required|in:customer,project',
            'customer_id' => 'required_if:type,customer|nullable|tenant_exists:customers,id',
            'project_id' => 'required_if:type,project|nullable|tenant_exists:projects,id',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'site' => 'nullable|string|max:191',
            'notes' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1|max:100',
            'lines.*.equipment_id' => 'required|distinct|tenant_exists:equipment,id',
            ...$this->lineRules('lines.*.'),
        ], [
            'customer_id.required_if' => 'اختر العميل المستأجر.',
            'project_id.required_if' => 'اختر المشروع.',
            'lines.required' => 'أضف معدة واحدة على الأقل إلى العقد.',
            'lines.*.equipment_id.distinct' => 'المعدة مكررة في العقد.',
        ], $this->attributes());

        $header = collect($data)->only(['type', 'customer_id', 'project_id', 'start_date', 'end_date', 'site', 'notes'])->all();
        $header = $header['type'] === 'customer' ? $header + ['project_id' => null] : array_merge($header, ['customer_id' => null]);
        $contract = $contracts->create($header, $this->lines($data['lines'], $header['type']));

        return redirect()->route('equipment.contracts.show', $contract)->with('success', "تم إنشاء العقد {$contract->number}");
    }

    public function show(EquipmentRentalContract $contract)
    {
        $contract->load(['customer:id,name,tax_number', 'project:id,code,name', 'lines.equipment:id,code,name,status']);
        $lineIds = $contract->lines->pluck('id');
        $billings = EquipmentBilling::with('invoice:id,invoice_number,total,payment_status')->whereIn('rental_id', $lineIds)->where('direction', 'out')->get();
        $suggestFrom = $contract->lines->where('status', 'active')->map(fn ($l) => $l->billed_until ? $l->billed_until->copy()->addDay() : $l->start_date->copy())->min()
            ?? $contract->start_date->copy();
        $suggestTo = $suggestFrom->copy()->endOfMonth();
        if ($contract->end_date && $suggestTo->gt($contract->end_date)) {
            $suggestTo = $contract->end_date->copy();
        }

        return Inertia::render('Equipment/Contracts/Show', [
            'contract' => $contract,
            'summary' => [
                'billed' => round((float) $billings->sum('amount'), 2),
                'invoices' => $billings->pluck('invoice')->filter()->unique('id')->values(),
            ],
            'suggest' => ['from' => $suggestFrom->toDateString(), 'to' => $suggestTo->toDateString()],
            'bases' => Equipment::BASES,
        ] + $this->formData());
    }

    public function preview(Request $request, EquipmentRentalContract $contract, RentalBilling $billing)
    {
        $data = $request->validate(['period_from' => 'required|date', 'period_to' => 'required|date|after_or_equal:period_from']);

        return response()->json($billing->previewContract($contract, Carbon::parse($data['period_from'])->startOfDay(), Carbon::parse($data['period_to'])->startOfDay()));
    }

    public function bill(Request $request, EquipmentRentalContract $contract, RentalBilling $billing)
    {
        $data = $request->validate([
            'period_from' => 'required|date',
            'period_to' => 'required|date|after_or_equal:period_from',
            'date' => 'nullable|date',
            'quantities' => 'nullable|array',
            'quantities.*' => 'nullable|numeric|min:0',
        ], [], ['period_from' => 'بداية الفترة', 'period_to' => 'نهاية الفترة', 'quantities.*' => 'الكمية']);
        $result = $billing->billContract($contract, $data);

        return back()->with('success', $result['invoice']
            ? "تم إصدار الفاتورة {$result['invoice']->invoice_number} بمبلغ ".number_format($result['invoice']->total, 2).' لبنود العقد'
            : 'تم تحميل '.number_format(collect($result['billings'])->sum('amount'), 2).' على المشروع');
    }

    public function update(Request $request, EquipmentRentalContract $contract, RentalContracts $contracts)
    {
        $data = $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'site' => 'nullable|string|max:191',
            'notes' => 'nullable|string|max:2000',
        ], [], $this->attributes());
        $contracts->update($contract, $data);

        return back()->with('success', 'تم تحديث العقد');
    }

    public function close(Request $request, EquipmentRentalContract $contract, RentalContracts $contracts)
    {
        $data = $request->validate(['end_date' => 'required|date|after_or_equal:'.$contract->start_date->toDateString()]);
        $unbilled = $contracts->close($contract, $data['end_date']);

        return back()->with($unbilled ? 'error' : 'success', $unbilled
            ? 'تم إنهاء العقد. تنبيه: توجد فترة غير مفوترة حتى '.$data['end_date'].' في: '.implode('، ', $unbilled).'؛ أصدر فاتورتها من هذه الصفحة.'
            : 'تم إنهاء العقد وإعادة معداته إلى المتاحة');
    }

    public function addLine(Request $request, EquipmentRentalContract $contract, RentalContracts $contracts)
    {
        $data = $request->validate(['equipment_id' => 'required|tenant_exists:equipment,id', ...$this->lineRules('')], [], $this->attributes());
        $contracts->addLine($contract, $this->lines([$data], $contract->type)[0]);

        return back()->with('success', 'تمت إضافة المعدة إلى العقد');
    }

    protected function lineRules(string $prefix): array
    {
        return [
            $prefix.'billing_basis' => 'required|in:hourly,daily,monthly',
            $prefix.'rate' => 'required|numeric|min:0',
            $prefix.'min_hours_per_day' => 'nullable|numeric|min:0|max:24',
            $prefix.'with_operator' => 'boolean',
            $prefix.'tax_rate' => ['nullable', 'numeric', TaxProfile::rateRule()],
            $prefix.'start_date' => 'nullable|date',
            $prefix.'end_date' => 'nullable|date|after_or_equal:'.$prefix.'start_date',
        ];
    }

    protected function attributes(): array
    {
        return ['lines.*.equipment_id' => 'المعدة', 'lines.*.rate' => 'السعر', 'lines.*.billing_basis' => 'أساس الفوترة', 'equipment_id' => 'المعدة', 'rate' => 'السعر',
            'start_date' => 'تاريخ البداية', 'end_date' => 'تاريخ النهاية'];
    }

    /** Lines as the service takes them: the default tax rate where none is given, none for an internal project. */
    protected function lines(array $lines, string $type): array
    {
        return collect($lines)->map(fn ($l) => $l + ['tax_rate' => $type === 'customer' ? (float) ($l['tax_rate'] ?? TaxProfile::rate()) : 0])->all();
    }

    protected function formData(): array
    {
        return [
            'equipment' => Equipment::where('status', '!=', 'out_of_service')->orderBy('code')
                ->get(['id', 'code', 'name', 'status', 'hourly_rate', 'daily_rate', 'monthly_rate', 'internal_hourly_cost']),
            'projects' => Project::whereNotIn('status', ['completed', 'closed', 'cancelled'])->orderBy('code')->get(['id', 'code', 'name']),
        ];
    }
}
