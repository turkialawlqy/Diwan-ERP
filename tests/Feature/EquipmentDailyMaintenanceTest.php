<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DailyMaintenanceItem;
use App\Models\Equipment;
use App\Models\EquipmentDailyMaintenance;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** «الصيانة اليومية للمعدات»: the company's item list, one record per equipment per day, and the report. */
class EquipmentDailyMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->company = Company::factory()->create();
        app(TenantManager::class)->setTenant($this->company);
        $this->actingAs($this->userWithRole($this->company));
    }

    protected function tearDown(): void
    {
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    protected function equipment(string $code = 'EX-1', string $status = 'available'): Equipment
    {
        return Equipment::create(['code' => $code, 'name' => 'حفار '.$code, 'status' => $status, 'ownership' => 'owned', 'meter_type' => 'hours']);
    }

    protected function item(string $name): DailyMaintenanceItem
    {
        DailyMaintenanceItem::ensureDefaults();

        return DailyMaintenanceItem::where('name', $name)->firstOrFail();
    }

    public function test_a_company_starts_with_the_default_items_once(): void
    {
        $this->get(route('equipment.daily-maintenance.items.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Equipment/DailyMaintenance/Items')->has('items', 9)
                ->where('items.0.name', 'زيت مكينة')->where('items.8.name', 'تشحيم وتنفيخ — صيانة يومية'));

        // Opening the screens again never duplicates them.
        $this->get(route('equipment.daily-maintenance.index'))->assertOk();
        $this->get(route('equipment.daily-maintenance.create'))->assertOk()->assertInertia(fn ($p) => $p->has('items', 9));
        $this->assertSame(DailyMaintenanceItem::DEFAULTS, DailyMaintenanceItem::orderBy('sort_order')->pluck('name')->all());
    }

    public function test_daily_maintenance_is_recorded_per_equipment_and_shows_on_the_day_sheet(): void
    {
        $a = $this->equipment('A');
        $this->equipment('B');
        $this->equipment('C', 'out_of_service');
        $oil = $this->item('زيت مكينة');
        $grease = $this->item('تشحيم وتنفيخ — صيانة يومية');
        $today = now()->toDateString();

        $this->post(route('equipment.daily-maintenance.store'), [
            'equipment_id' => $a->id, 'date' => $today, 'technician' => 'سالم', 'hours_reading' => 1250,
            'lines' => [['item_id' => $oil->id, 'quantity' => 12, 'notes' => '15W40'], ['item_id' => $grease->id]],
        ])->assertSessionHasNoErrors()->assertRedirect(route('equipment.daily-maintenance.index', ['date' => $today]));

        $record = EquipmentDailyMaintenance::with('lines')->sole();
        $this->assertSame($this->company->id, $record->company_id);
        $this->assertCount(2, $record->lines);
        $this->assertSame(12.0, $record->lines->firstWhere('item_id', $oil->id)->quantity);
        $this->assertNull($record->lines->firstWhere('item_id', $grease->id)->quantity);

        $this->get(route('equipment.daily-maintenance.index'))->assertOk()->assertInertia(fn ($p) => $p->component('Equipment/DailyMaintenance/Index')
            ->where('counts.total', 2)->where('counts.done', 1)->where('counts.missing', 1)
            ->where('rows.0.record.technician', 'سالم')->where('rows.0.record.items', ['زيت مكينة', 'تشحيم وتنفيخ — صيانة يومية'])
            ->where('rows.1.record', null));
    }

    public function test_one_record_per_equipment_per_day_with_at_least_one_item_and_no_future_dates(): void
    {
        $a = $this->equipment();
        $oil = $this->item('زيت مكينة');
        $today = now()->toDateString();
        $payload = ['equipment_id' => $a->id, 'date' => $today, 'lines' => [['item_id' => $oil->id]]];

        $this->post(route('equipment.daily-maintenance.store'), ['lines' => []] + $payload)->assertSessionHasErrors('lines');
        $this->post(route('equipment.daily-maintenance.store'), ['date' => now()->addDay()->toDateString()] + $payload)->assertSessionHasErrors('date');
        $this->post(route('equipment.daily-maintenance.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('equipment.daily-maintenance.store'), $payload)->assertSessionHasErrors('equipment_id');
        $this->assertSame(1, EquipmentDailyMaintenance::count());
    }

    public function test_a_record_is_edited_and_deleted(): void
    {
        $a = $this->equipment();
        $oil = $this->item('زيت مكينة');
        $air = $this->item('فلتر هواء');
        $today = now()->toDateString();
        $this->post(route('equipment.daily-maintenance.store'), ['equipment_id' => $a->id, 'date' => $today, 'lines' => [['item_id' => $oil->id]]])->assertSessionHasNoErrors();
        $record = EquipmentDailyMaintenance::sole();

        $this->get(route('equipment.daily-maintenance.edit', $record))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Equipment/DailyMaintenance/Form')->where('record.lines.0.item_id', $oil->id));

        $this->put(route('equipment.daily-maintenance.update', $record), ['equipment_id' => $a->id, 'date' => $today, 'technician' => 'فهد', 'lines' => [['item_id' => $air->id, 'quantity' => 1]]])
            ->assertSessionHasNoErrors();
        $this->assertSame([$air->id], $record->fresh()->lines->pluck('item_id')->all());
        $this->assertSame('فهد', $record->fresh()->technician);

        $this->delete(route('equipment.daily-maintenance.destroy', $record))->assertRedirect();
        $this->assertSame(0, EquipmentDailyMaintenance::count());
        $this->assertDatabaseCount('equipment_daily_maintenance_lines', 0);
    }

    public function test_a_new_item_is_added_and_used_and_a_used_item_cannot_be_deleted(): void
    {
        $a = $this->equipment();
        $this->item('زيت مكينة');

        // From the items page, and from the entry form (JSON) without leaving it.
        $this->post(route('equipment.daily-maintenance.items.store'), ['name' => 'فلتر مكيف'])->assertSessionHasNoErrors()->assertRedirect();
        $json = $this->postJson(route('equipment.daily-maintenance.items.store'), ['name' => 'سير مروحة'])->assertCreated()->json('item');
        $this->assertSame('سير مروحة', $json['name']);
        $this->postJson(route('equipment.daily-maintenance.items.store'), ['name' => 'فلتر مكيف'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame(11, DailyMaintenanceItem::count());

        $this->get(route('equipment.daily-maintenance.create'))->assertInertia(fn ($p) => $p->has('items', 11)->where('items.10.name', 'سير مروحة'));

        $this->post(route('equipment.daily-maintenance.store'), ['equipment_id' => $a->id, 'date' => now()->toDateString(), 'lines' => [['item_id' => $json['id']]]])->assertSessionHasNoErrors();

        // Used: it can be stopped, not deleted. Unused: deleted.
        $used = DailyMaintenanceItem::find($json['id']);
        $this->delete(route('equipment.daily-maintenance.items.destroy', $used))->assertSessionHasErrors('item');
        $this->put(route('equipment.daily-maintenance.items.update', $used), ['name' => 'سير المروحة', 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($used->fresh()->is_active);
        $this->get(route('equipment.daily-maintenance.create'))->assertInertia(fn ($p) => $p->has('items', 10));

        $unused = DailyMaintenanceItem::where('name', 'فلتر مكيف')->first();
        $this->delete(route('equipment.daily-maintenance.items.destroy', $unused))->assertSessionHasNoErrors();
        $this->assertNull($unused->fresh());
    }

    public function test_the_report_shows_each_equipment_with_its_maintenance_table(): void
    {
        $a = $this->equipment('A');
        $b = $this->equipment('B');
        $oil = $this->item('زيت مكينة');
        $grease = $this->item('تشحيم وتنفيخ — صيانة يومية');
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();

        $this->post(route('equipment.daily-maintenance.store'), ['equipment_id' => $a->id, 'date' => $yesterday, 'lines' => [['item_id' => $grease->id]]])->assertSessionHasNoErrors();
        $this->post(route('equipment.daily-maintenance.store'), ['equipment_id' => $a->id, 'date' => $today, 'lines' => [['item_id' => $grease->id], ['item_id' => $oil->id, 'quantity' => 10]]])->assertSessionHasNoErrors();
        $this->post(route('equipment.daily-maintenance.store'), ['equipment_id' => $b->id, 'date' => $today, 'lines' => [['item_id' => $oil->id]]])->assertSessionHasNoErrors();

        $this->get(route('equipment.daily-maintenance.report', ['from' => $yesterday, 'to' => $today]))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Equipment/DailyMaintenance/Report')->has('items', 9)->has('groups', 2)
                ->where('groups.0.equipment.code', 'A')->has('groups.0.rows', 2)
                ->where('groups.0.rows.0.date', $yesterday)->where('groups.0.rows.1.date', $today)
                ->where("groups.0.rows.1.lines.{$oil->id}.quantity", 10)
                ->where("groups.0.totals.{$grease->id}", 2)->where("groups.0.totals.{$oil->id}", 1)
                ->where('groups.1.equipment.code', 'B')->has('groups.1.rows', 1));

        // One equipment, one day.
        $this->get(route('equipment.daily-maintenance.report', ['from' => $today, 'to' => $today, 'equipment_id' => $a->id]))->assertOk()
            ->assertInertia(fn ($p) => $p->has('groups', 1)->has('groups.0.rows', 1)->where('filters.equipment_id', $a->id));
    }

    public function test_another_company_never_sees_the_records_or_items(): void
    {
        $a = $this->equipment();
        $oil = $this->item('زيت مكينة');
        $this->post(route('equipment.daily-maintenance.store'), ['equipment_id' => $a->id, 'date' => now()->toDateString(), 'lines' => [['item_id' => $oil->id]]])->assertSessionHasNoErrors();
        $record = EquipmentDailyMaintenance::sole();

        $other = Company::factory()->create();
        app(TenantManager::class)->setTenant($other);
        $this->actingAs($this->userWithRole($other));

        $this->get(route('equipment.daily-maintenance.edit', $record->id))->assertNotFound();
        $this->get(route('equipment.daily-maintenance.report'))->assertOk()->assertInertia(fn ($p) => $p->has('groups', 0)->has('items', 9));
        $mine = $this->equipment('Z');
        $this->post(route('equipment.daily-maintenance.store'), ['equipment_id' => $mine->id, 'date' => now()->toDateString(), 'lines' => [['item_id' => $oil->id]]])
            ->assertSessionHasErrors('lines.0.item_id');
    }

    public function test_a_role_without_the_permission_is_refused(): void
    {
        $this->actingAs($this->userWithRole($this->company, 'cashier'));

        $this->get(route('equipment.daily-maintenance.index'))->assertForbidden();
        $this->get(route('equipment.daily-maintenance.report'))->assertForbidden();
        $this->post(route('equipment.daily-maintenance.items.store'), ['name' => 'بند'])->assertForbidden();
    }
}
