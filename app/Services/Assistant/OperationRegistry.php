<?php

namespace App\Services\Assistant;

use App\Services\Assistant\Operations\AttendanceOperation;
use App\Services\Assistant\Operations\EquipmentPreparationOperation;
use App\Services\Assistant\Operations\MaintenanceOrderOperation;
use App\Services\Assistant\Operations\MaterialRequestOperation;
use App\Services\Assistant\Operations\Operation;
use App\Services\Assistant\Operations\SupplierInvoiceOperation;

/** The kinds of documents the assistant can record. A new kind is one class added to this list. */
class OperationRegistry
{
    public const CLASSES = [
        SupplierInvoiceOperation::class,
        MaterialRequestOperation::class,
        MaintenanceOrderOperation::class,
        EquipmentPreparationOperation::class,
        AttendanceOperation::class,
    ];

    /** @return array<string, Operation> by key */
    public static function all(): array
    {
        $out = [];
        foreach (self::CLASSES as $class) {
            $operation = app($class);
            $out[$operation->key()] = $operation;
        }

        return $out;
    }
}
