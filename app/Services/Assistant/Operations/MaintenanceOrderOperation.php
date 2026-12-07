<?php

namespace App\Services\Assistant\Operations;

use App\Models\AssistantMessage;
use App\Models\Equipment;
use App\Models\User;
use App\Services\Equipment\MaintenanceService;

/** An equipment maintenance order, opened (no parts issued): the workshop completes it on its screen. */
class MaintenanceOrderOperation extends Operation
{
    public function key(): string
    {
        return 'maintenance_order';
    }

    public function label(): string
    {
        return 'أمر صيانة معدة';
    }

    public function permission(): string
    {
        return 'equipment.maintenance.create';
    }

    public function lookups(): array
    {
        return ['equipment'];
    }

    public function description(): string
    {
        return 'Open a maintenance order for a piece of equipment (a breakdown report or a planned service). It is saved open; parts are issued later on screen. '
            .'Resolve the equipment to an id with the lookup tool. type is corrective for a fault or breakdown, preventive for planned service. Put the described fault in notes.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'required' => ['equipment_id', 'type'], 'properties' => [
            'equipment_id' => ['type' => 'integer'],
            'type' => ['type' => 'string', 'enum' => ['corrective', 'preventive']],
            'date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD, today when not said'],
            'hours_reading' => ['type' => ['number', 'null'], 'description' => 'Hour-meter reading if the sender gave it'],
            'km_reading' => ['type' => ['number', 'null'], 'description' => 'Odometer reading if the sender gave it'],
            'technician' => ['type' => ['string', 'null']],
            'notes' => ['type' => ['string', 'null']],
        ]];
    }

    protected function rules(): array
    {
        return [
            'equipment_id' => 'required|integer|tenant_exists:equipment,id',
            'type' => 'required|in:preventive,corrective',
            'date' => 'nullable|date',
            'hours_reading' => 'nullable|numeric|min:0',
            'km_reading' => 'nullable|numeric|min:0',
            'technician' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:2000',
        ];
    }

    protected function record(array $input, AssistantMessage $message, User $user): array
    {
        $data = ['date' => $input['date'] ?? $this->today()] + array_filter($input, fn ($v) => $v !== null);
        $order = app(MaintenanceService::class)->open(Equipment::findOrFail($input['equipment_id']), $data);

        return ['label' => $this->label(), 'number' => $order->number, 'url' => route('equipment.maintenance.show', $order->id, false), 'note' => 'Saved as an open order.'];
    }
}
