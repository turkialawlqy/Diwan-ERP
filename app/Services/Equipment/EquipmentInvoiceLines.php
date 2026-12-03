<?php

namespace App\Services\Equipment;

use App\Models\Equipment;
use App\Models\EquipmentBilling;
use App\Models\Invoice;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Rent of a piece of equipment invoiced straight from the sales form: the equipment is picked from those already
 * added, with a period, a quantity and a price. The period is recorded as billed (so it cannot be invoiced twice
 * and its readings are frozen), and the equipment's reports count the amount as its revenue.
 */
class EquipmentInvoiceLines
{
    public function __construct(protected RentalBilling $billing) {}

    /** What the form shows for an equipment, basis and period: the quantity its readings / days give, and the card's price. */
    public function quote(Equipment $equipment, string $basis, Carbon $from, Carbon $to): array
    {
        $q = $this->billing->quantity($equipment, $basis, $from->copy()->startOfDay(), $to->copy()->startOfDay());
        $rate = match ($basis) {
            'hourly' => $equipment->hourly_rate,
            'daily' => $equipment->daily_rate,
            default => $equipment->monthly_rate,
        };

        return ['quantity' => $q['quantity'], 'worked_hours' => $q['worked_hours'] ?? null, 'days' => $q['days'], 'rate' => (float) $rate];
    }

    /**
     * Checks the equipment lines of a sales form and fills their name and description. A period that was already
     * invoiced (by a contract or another invoice) is refused.
     *
     * @return array the same lines, equipment lines completed
     */
    public function prepare(array $lines): array
    {
        $taken = [];
        foreach ($lines as $i => $line) {
            if (empty($line['equipment_id'])) {
                continue;
            }
            $key = "items.{$i}.equipment_id";
            $equipment = Equipment::find($line['equipment_id']);
            if (! $equipment || $equipment->status === 'out_of_service') {
                throw ValidationException::withMessages([$key => 'المعدة غير متاحة للفوترة (خارج الخدمة).']);
            }
            $from = Carbon::parse($line['period_from'])->startOfDay();
            $to = Carbon::parse($line['period_to'])->startOfDay();
            if ($to->lt($from)) {
                throw ValidationException::withMessages(["items.{$i}.period_to" => 'نهاية الفترة قبل بدايتها.']);
            }
            foreach ($taken[$equipment->id] ?? [] as [$otherFrom, $otherTo]) {
                if ($from->lte($otherTo) && $to->gte($otherFrom)) {
                    throw ValidationException::withMessages([$key => 'المعدة مكررة بفترات متداخلة في الفاتورة.']);
                }
            }
            $taken[$equipment->id][] = [$from, $to];
            if ($existing = EquipmentBilling::where('direction', 'out')->where('equipment_id', $equipment->id)
                ->whereDate('period_from', '<=', $to->toDateString())->whereDate('period_to', '>=', $from->toDateString())->first()) {
                throw ValidationException::withMessages([$key => 'هذه الفترة (أو جزء منها) فوترت سابقاً للمعدة: '
                    .$existing->period_from->toDateString().' — '.$existing->period_to->toDateString().($existing->reference ? " ({$existing->reference})" : '')]);
            }

            $unit = Equipment::BASES[$line['billing_basis']] ?? '';
            $lines[$i]['item_name'] = "تأجير {$equipment->name} ({$equipment->code})";
            $lines[$i]['description'] = trim(($line['description'] ?? '') ?: "الفترة {$from->toDateString()} — {$to->toDateString()} — ".(float) $line['quantity']." {$unit}");
        }

        return $lines;
    }

    /** Records the periods of an invoice's equipment lines as billed. */
    public function record(Invoice $invoice): void
    {
        foreach ($invoice->items()->whereNotNull('equipment_id')->get() as $item) {
            EquipmentBilling::create([
                'direction' => 'out', 'equipment_id' => $item->equipment_id, 'rental_id' => null,
                'period_from' => $item->period_from, 'period_to' => $item->period_to, 'quantity' => (float) $item->quantity, 'unit' => $item->billing_basis,
                'rate' => (float) $item->unit_price, 'amount' => (float) $item->subtotal, 'tax_amount' => (float) $item->tax_amount,
                'invoice_id' => $invoice->id, 'reference' => $invoice->invoice_number, 'created_by' => auth()->id(),
            ]);
        }
    }

    public function hasEquipmentLines(array $lines): bool
    {
        return collect($lines)->contains(fn ($l) => ! empty($l['equipment_id']));
    }
}
