<?php

namespace App\Services\Equipment;

use App\Models\Equipment;
use App\Models\EquipmentRental;
use App\Models\EquipmentRentalContract;
use App\Services\Documents\DocumentNumberService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** One contract for a group of equipment: the header (party, site, dates) and a rental line per equipment. */
class RentalContracts
{
    public function __construct(protected DocumentNumberService $numbers) {}

    /**
     * @param  array  $header  type, customer_id|project_id, start_date, end_date?, site?, notes?
     * @param  array  $lines  [equipment_id, billing_basis, rate, min_hours_per_day?, with_operator?, tax_rate?, start_date?, end_date?]
     */
    public function create(array $header, array $lines): EquipmentRentalContract
    {
        return DB::transaction(function () use ($header, $lines) {
            $contract = EquipmentRentalContract::create($header + [
                'number' => $this->numbers->next('equipment_contract', Carbon::parse($header['start_date'])),
                'status' => 'active',
                'created_by' => auth()->id(),
            ]);
            foreach ($lines as $i => $line) {
                $this->addLine($contract, $line, "lines.{$i}.equipment_id");
            }

            return $contract;
        });
    }

    /** A line of its own price and basis; its dates default to the contract's. */
    public function addLine(EquipmentRentalContract $contract, array $line, string $errorKey = 'equipment_id'): EquipmentRental
    {
        if ($contract->status !== 'active') {
            throw ValidationException::withMessages([$errorKey => 'العقد منتهٍ؛ لا يمكن إضافة معدة إليه.']);
        }
        $data = $line + [
            'start_date' => $contract->start_date->toDateString(),
            'end_date' => $contract->end_date?->toDateString(),
        ];
        $data['start_date'] = $data['start_date'] ?: $contract->start_date->toDateString();
        $data['end_date'] = $data['end_date'] ?: $contract->end_date?->toDateString();
        if ($contract->lines()->where('equipment_id', $data['equipment_id'])->where('status', 'active')->exists()) {
            throw ValidationException::withMessages([$errorKey => 'المعدة مضافة إلى هذا العقد مسبقاً.']);
        }
        $this->assertFree($data, $errorKey);

        $rental = EquipmentRental::create([
            'contract_id' => $contract->id,
            'type' => $contract->type,
            'customer_id' => $contract->customer_id,
            'project_id' => $contract->project_id,
            'site' => $contract->site,
            'equipment_id' => $data['equipment_id'],
            'billing_basis' => $data['billing_basis'],
            'rate' => $data['rate'],
            'min_hours_per_day' => ($data['min_hours_per_day'] ?? '') === '' ? null : $data['min_hours_per_day'],
            'with_operator' => (bool) ($data['with_operator'] ?? false),
            'tax_rate' => $contract->type === 'customer' ? (float) ($data['tax_rate'] ?? 0) : 0,
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'] ?: null,
            'number' => $this->numbers->next('equipment_rental', Carbon::parse($data['start_date'])),
            'status' => 'active',
            'created_by' => auth()->id(),
        ]);
        $rental->equipment->syncStatus();

        return $rental;
    }

    /** Ends the contract and every active line of it at that date. */
    public function close(EquipmentRentalContract $contract, string $endDate): array
    {
        return DB::transaction(function () use ($contract, $endDate) {
            $unbilled = [];
            foreach ($contract->lines()->where('status', 'active')->get() as $rental) {
                // A line that ended earlier keeps its own end date.
                $end = $rental->end_date && $rental->end_date->lt($endDate) ? $rental->end_date->toDateString() : $endDate;
                $rental->update(['status' => 'closed', 'end_date' => $end]);
                $rental->equipment->syncStatus();
                if (! $rental->billed_until || $rental->billed_until->lt($end)) {
                    $unbilled[] = $rental->number;
                }
            }
            $contract->update(['status' => 'closed', 'end_date' => $endDate]);

            return $unbilled;
        });
    }

    /** One active contract at a time per equipment for overlapping dates. */
    public function assertFree(array $data, string $errorKey = 'equipment_id'): void
    {
        $equipment = Equipment::findOrFail($data['equipment_id']);
        if ($equipment->status === 'out_of_service') {
            throw ValidationException::withMessages([$errorKey => 'المعدة خارج الخدمة.']);
        }
        $clash = EquipmentRental::where('equipment_id', $equipment->id)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $data['start_date']))
            ->when($data['end_date'] ?? null, fn ($q, $end) => $q->whereDate('start_date', '<=', $end))
            ->first();
        if ($clash) {
            throw ValidationException::withMessages([$errorKey => "المعدة مرتبطة بعقد نشط ({$clash->number}) في نفس الفترة؛ أنهِ العقد أولاً."]);
        }
    }
}
