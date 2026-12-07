<?php

namespace App\Services\Assistant\Operations;

use App\Models\AssistantMessage;
use App\Models\Attachment;
use App\Models\Equipment;
use App\Models\EquipmentPreparation;
use App\Models\EquipmentReading;
use App\Models\User;
use App\Services\Documents\DocumentNumberService;
use App\Services\Equipment\ReadingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * «تحضير المعدات»: the day's preparation of one piece of equipment with the hours it worked; the photo or PDF sent with
 * the message is attached as its card. Same rules as the screen: one preparation per equipment per day, and the hours
 * go to the equipment's daily reading.
 */
class EquipmentPreparationOperation extends Operation
{
    public function key(): string
    {
        return 'equipment_preparation';
    }

    public function label(): string
    {
        return 'تحضير معدة يومي';
    }

    public function permission(): string
    {
        return 'equipment.preparations.create';
    }

    public function lookups(): array
    {
        return ['equipment'];
    }

    public function description(): string
    {
        return 'Record the daily preparation (تحضير) of one piece of equipment: the hours it worked that day and whether it is ready or needs attention. '
            .'Call once per equipment. worked_hours is required (0 when it stood idle) — ask if the sender did not give it. The attached photo or PDF is kept as the preparation card.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'required' => ['equipment_id', 'worked_hours', 'status'], 'properties' => [
            'equipment_id' => ['type' => 'integer'],
            'prep_date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD, today when not said; never in the future'],
            'worked_hours' => ['type' => 'number', 'description' => '0 to 24'],
            'status' => ['type' => 'string', 'enum' => ['ready', 'needs_attention']],
            'operator' => ['type' => ['string', 'null'], 'description' => 'Operator / driver name'],
            'hours_reading' => ['type' => ['number', 'null'], 'description' => 'Hour-meter reading if given'],
            'km_reading' => ['type' => ['number', 'null'], 'description' => 'Odometer reading if given'],
            'notes' => ['type' => ['string', 'null']],
        ]];
    }

    protected function rules(): array
    {
        return [
            'equipment_id' => 'required|integer|tenant_exists:equipment,id',
            'prep_date' => 'nullable|date|before_or_equal:today',
            'worked_hours' => 'required|numeric|min:0|max:24',
            'status' => 'required|in:ready,needs_attention',
            'operator' => 'nullable|string|max:120',
            'hours_reading' => 'nullable|numeric|min:0',
            'km_reading' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:2000',
        ];
    }

    protected function record(array $input, AssistantMessage $message, User $user): array
    {
        $date = Carbon::parse($input['prep_date'] ?? $this->today())->toDateString();
        $equipment = Equipment::findOrFail($input['equipment_id']);
        if (EquipmentPreparation::where('equipment_id', $equipment->id)->whereDate('prep_date', $date)->exists()) {
            throw ValidationException::withMessages(['equipment_id' => __('هذه المعدة محضَّرة في هذا اليوم؛ عدّل تحضيرها بدل إضافة آخر.')]);
        }

        $preparation = DB::transaction(function () use ($input, $date, $equipment, $message, $user) {
            $preparation = EquipmentPreparation::create([
                'equipment_id' => $equipment->id, 'prep_date' => $date, 'worked_hours' => (float) $input['worked_hours'], 'status' => $input['status'],
                'operator' => $input['operator'] ?? null, 'hours_reading' => $input['hours_reading'] ?? null, 'km_reading' => $input['km_reading'] ?? null,
                'notes' => $input['notes'] ?? null, 'number' => app(DocumentNumberService::class)->next('equipment_preparation', Carbon::parse($date)), 'created_by' => $user->id,
            ]);
            // The day's hours feed the equipment's daily reading, as on the screen.
            $existing = EquipmentReading::where('equipment_id', $equipment->id)->whereDate('date', $date)->first();
            app(ReadingService::class)->record($equipment, [
                'date' => $date,
                'hours_reading' => $preparation->hours_reading ?? $existing?->hours_reading,
                'km_reading' => $preparation->km_reading ?? $existing?->km_reading,
                'worked_hours' => $preparation->worked_hours,
                'check_in' => $existing?->check_in, 'check_out' => $existing?->check_out,
                'operator' => $preparation->operator ?: $existing?->operator,
                'notes' => $existing?->notes,
            ]);
            $this->attachCard($preparation, $message, $user);

            return $preparation;
        });

        return ['label' => $this->label(), 'number' => $preparation->number, 'url' => route('equipment.preparations.index', ['date' => $date], false)];
    }

    /** The file that came with the message becomes the preparation's card (a copy: the message keeps its own). */
    protected function attachCard(EquipmentPreparation $preparation, AssistantMessage $message, User $user): void
    {
        if (! $message->attachment_path || ! Storage::disk('local')->exists($message->attachment_path)) {
            return;
        }
        $path = "companies/{$preparation->company_id}/attachments/".Str::uuid().'.'.pathinfo($message->attachment_path, PATHINFO_EXTENSION);
        Storage::disk('local')->copy($message->attachment_path, $path);
        Attachment::create([
            'attachable_type' => $preparation->getMorphClass(), 'attachable_id' => $preparation->id, 'path' => $path,
            'original_name' => mb_substr((string) ($message->attachment_name ?: 'card'), 0, 255), 'mime' => $message->attachment_mime,
            'size' => Storage::disk('local')->size($path), 'uploaded_by' => $user->id,
        ]);
    }
}
