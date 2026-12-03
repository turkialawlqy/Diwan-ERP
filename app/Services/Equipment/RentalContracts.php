<?php

namespace App\Services\Equipment;

use App\Models\Equipment;
use App\Models\EquipmentBilling;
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

    /**
     * A contract of one equipment (made before group contracts) becomes the first line of a group contract, so that
     * more equipment can be added to it: the party, site and dates move up to the contract header.
     */
    public function wrap(EquipmentRental $rental): EquipmentRentalContract
    {
        return DB::transaction(function () use ($rental) {
            $rental = EquipmentRental::lockForUpdate()->findOrFail($rental->id);
            if ($rental->contract_id) {
                return $rental->contract;
            }
            if ($rental->status !== 'active') {
                throw ValidationException::withMessages(['rental' => 'العقد منتهٍ؛ لا يمكن إضافة معدات إليه.']);
            }
            $contract = EquipmentRentalContract::create([
                'number' => $this->numbers->next('equipment_contract', $rental->start_date),
                'type' => $rental->type,
                'customer_id' => $rental->customer_id,
                'project_id' => $rental->project_id,
                'start_date' => $rental->start_date,
                'end_date' => $rental->end_date,
                'site' => $rental->site,
                'status' => 'active',
                'notes' => $rental->notes,
                'created_by' => auth()->id(),
            ]);
            $rental->update(['contract_id' => $contract->id]);

            return $contract;
        });
    }

    /**
     * The contract's own dates, site and notes. A line that began (or ends) with the contract moves with it; a line with
     * its own dates keeps them. Nothing can move across a period that was already billed.
     *
     * @param  array  $data  start_date, end_date?, site?, notes?
     */
    public function update(EquipmentRentalContract $contract, array $data): EquipmentRentalContract
    {
        return DB::transaction(function () use ($contract, $data) {
            $contract = EquipmentRentalContract::lockForUpdate()->findOrFail($contract->id);
            $start = Carbon::parse($data['start_date'])->startOfDay();
            $end = ($data['end_date'] ?? null) ? Carbon::parse($data['end_date'])->startOfDay() : null;
            if ($contract->status === 'closed' && ! $end) {
                throw ValidationException::withMessages(['end_date' => 'العقد منتهٍ؛ حدد تاريخ نهايته.']);
            }
            $oldStart = $contract->start_date->toDateString();
            $oldEnd = $contract->end_date?->toDateString();

            foreach ($contract->lines()->get() as $rental) {
                $lineStart = $rental->start_date->toDateString() === $oldStart ? $start : $rental->start_date->copy();
                $lineEnd = $rental->end_date?->toDateString() === $oldEnd ? $end : $rental->end_date?->copy();
                $this->assertDatesFit($rental, $lineStart, $lineEnd);
                $rental->update(['start_date' => $lineStart->toDateString(), 'end_date' => $lineEnd?->toDateString(), 'site' => $data['site'] ?? null]);
            }
            $contract->update(['start_date' => $start->toDateString(), 'end_date' => $end?->toDateString(), 'site' => $data['site'] ?? null, 'notes' => $data['notes'] ?? null]);

            return $contract;
        });
    }

    /** New dates of a rental: no billed period may fall outside them, and its equipment must be free in them. */
    public function assertDatesFit(EquipmentRental $rental, Carbon $start, ?Carbon $end): void
    {
        if ($end && $end->lt($start)) {
            throw ValidationException::withMessages(['end_date' => 'نهاية العقد قبل بدايته.']);
        }
        $billed = EquipmentBilling::where('rental_id', $rental->id)->where('direction', 'out');
        if ($first = (clone $billed)->min('period_from')) {
            if ($start->gt(Carbon::parse($first)->startOfDay())) {
                throw ValidationException::withMessages(['start_date' => "لا يمكن جعل البداية بعد فترة مفوترة (تبدأ {$this->day($first)}) في {$rental->number}."]);
            }
        }
        if ($end && ($last = (clone $billed)->max('period_to')) && $end->lt(Carbon::parse($last)->startOfDay())) {
            throw ValidationException::withMessages(['end_date' => "لا يمكن جعل النهاية قبل آخر فترة مفوترة (حتى {$this->day($last)}) في {$rental->number}."]);
        }
        if ($rental->status === 'active') {
            $this->assertFree(['equipment_id' => $rental->equipment_id, 'start_date' => $start->toDateString(), 'end_date' => $end?->toDateString()], 'end_date', $rental->id);
        }
    }

    protected function day(mixed $value): string
    {
        return Carbon::parse($value)->toDateString();
    }

    /** One active contract at a time per equipment for overlapping dates. */
    public function assertFree(array $data, string $errorKey = 'equipment_id', ?int $ignoreRentalId = null): void
    {
        $equipment = Equipment::findOrFail($data['equipment_id']);
        if ($equipment->status === 'out_of_service') {
            throw ValidationException::withMessages([$errorKey => 'المعدة خارج الخدمة.']);
        }
        $clash = EquipmentRental::where('equipment_id', $equipment->id)->where('status', 'active')
            ->when($ignoreRentalId, fn ($q) => $q->where('id', '!=', $ignoreRentalId))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $data['start_date']))
            ->when($data['end_date'] ?? null, fn ($q, $end) => $q->whereDate('start_date', '<=', $end))
            ->first();
        if ($clash) {
            throw ValidationException::withMessages([$errorKey => "المعدة مرتبطة بعقد نشط ({$clash->number}) في نفس الفترة؛ أنهِ العقد أولاً."]);
        }
    }
}
