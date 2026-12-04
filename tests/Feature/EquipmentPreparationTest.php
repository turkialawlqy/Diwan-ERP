<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\EquipmentPreparation;
use App\Models\EquipmentReading;
use App\Services\Equipment\EquipmentReports;
use App\Services\Saas\AlertService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** «تحضير المعدات»: the day's sheet, one preparation per equipment per day, cards attached as files. */
class EquipmentPreparationTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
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

    public function test_the_sheet_shows_who_is_prepared_and_who_is_missing(): void
    {
        $a = $this->equipment('A');
        $this->equipment('B');
        $this->equipment('C', 'out_of_service');
        $today = now()->toDateString();

        $this->post(route('equipment.preparations.store'), ['equipment_id' => $a->id, 'prep_date' => $today, 'operator' => 'سالم', 'worked_hours' => 8, 'status' => 'ready'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->get(route('equipment.preparations.index'))->assertOk()->assertInertia(fn ($p) => $p->where('counts.total', 2)->where('counts.ready', 1)->where('counts.missing', 1)
            ->where('rows.0.preparation.operator', 'سالم'));
        $this->assertMatchesRegularExpression('/^PRP-/', EquipmentPreparation::first()->number);
    }

    public function test_one_preparation_per_equipment_per_day_and_no_future_dates(): void
    {
        $a = $this->equipment();
        $today = now()->toDateString();
        $payload = ['equipment_id' => $a->id, 'prep_date' => $today, 'worked_hours' => 8, 'status' => 'ready'];

        $this->post(route('equipment.preparations.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('equipment.preparations.store'), $payload)->assertSessionHasErrors('equipment_id');
        $this->post(route('equipment.preparations.store'), ['prep_date' => now()->addDay()->toDateString()] + $payload)->assertSessionHasErrors('prep_date');
        $this->assertSame(1, EquipmentPreparation::count());
    }

    public function test_cards_attach_at_creation_and_later_and_go_with_the_preparation(): void
    {
        $a = $this->equipment();
        $ids = collect([1, 2])->map(fn ($n) => $this->post(route('attachments.stage', ['kind' => 'equipment-preparation']), ['file' => UploadedFile::fake()->create("card-$n.pdf", 20, 'application/pdf')])->assertCreated()->json('data.id'))->all();

        $this->post(route('equipment.preparations.store'), ['equipment_id' => $a->id, 'prep_date' => now()->toDateString(), 'worked_hours' => 0, 'status' => 'needs_attention', 'attachment_ids' => $ids])->assertSessionHasNoErrors();
        $prep = EquipmentPreparation::first();
        $this->assertSame(2, $prep->attachments()->count());

        // A third card on the saved preparation, then deleting the preparation removes every file.
        $this->post(route('attachments.store', ['kind' => 'equipment-preparation', 'id' => $prep->id]), ['file' => UploadedFile::fake()->create('card-3.pdf', 20, 'application/pdf')])->assertCreated();
        $this->assertSame(3, $prep->attachments()->count());
        $paths = $prep->attachments()->pluck('path');
        $this->delete(route('equipment.preparations.destroy', $prep->id))->assertRedirect();
        $this->assertSame(0, Attachment::count());
        $paths->each(fn ($p) => Storage::disk('local')->assertMissing($p));
    }

    public function test_it_is_company_scoped_and_permissioned(): void
    {
        $a = $this->equipment();
        $this->post(route('equipment.preparations.store'), ['equipment_id' => $a->id, 'prep_date' => now()->toDateString(), 'worked_hours' => 8, 'status' => 'ready']);
        $prep = EquipmentPreparation::first();

        $other = Company::factory()->create();
        $foreign = app(TenantManager::class)->runAs($other, fn () => Equipment::create(['code' => 'ZZ', 'name' => 'x', 'status' => 'available', 'ownership' => 'owned', 'meter_type' => 'hours']));
        $this->post(route('equipment.preparations.store'), ['equipment_id' => $foreign->id, 'prep_date' => now()->toDateString(), 'worked_hours' => 8, 'status' => 'ready'])->assertSessionHasErrors('equipment_id');

        $this->actingAs($this->userWithRole($this->company, 'sales'));
        $this->get(route('equipment.preparations.index'))->assertForbidden();
        $this->get(route('equipment.preparations.edit', $prep->id))->assertForbidden();
    }

    public function test_a_group_is_prepared_in_one_request_skipping_the_prepared_and_out_of_service(): void
    {
        $a = $this->equipment('A');
        $b = $this->equipment('B');
        $c = $this->equipment('C');
        $off = $this->equipment('D', 'out_of_service');
        $today = now()->toDateString();
        $this->post(route('equipment.preparations.store'), ['equipment_id' => $c->id, 'prep_date' => $today, 'operator' => 'سالم', 'worked_hours' => 8, 'status' => 'ready']);

        $this->post(route('equipment.preparations.bulk'), ['prep_date' => $today, 'status' => 'needs_attention', 'operator' => 'ناصر', 'equipment_ids' => [$a->id, $b->id, $c->id, $off->id, $a->id], 'hours' => [$a->id => 6, $b->id => 0, $c->id => 3, $off->id => 1]])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(3, EquipmentPreparation::count());
        $this->assertSame(['needs_attention', 'needs_attention'], EquipmentPreparation::whereIn('equipment_id', [$a->id, $b->id])->pluck('status')->all());
        $this->assertSame('ready', EquipmentPreparation::where('equipment_id', $c->id)->value('status')); // not overwritten
        $this->assertSame(3, EquipmentPreparation::distinct('number')->count('number'));
        $this->get(route('equipment.preparations.index'))->assertInertia(fn ($p) => $p->where('counts.missing', 0));
    }

    public function test_a_group_is_refused_for_foreign_equipment_future_dates_and_users_without_permission(): void
    {
        $a = $this->equipment('A');
        $other = Company::factory()->create();
        $foreign = app(TenantManager::class)->runAs($other, fn () => Equipment::create(['code' => 'ZZ', 'name' => 'x', 'status' => 'available', 'ownership' => 'owned', 'meter_type' => 'hours']));
        $today = now()->toDateString();

        $this->post(route('equipment.preparations.bulk'), ['prep_date' => $today, 'status' => 'ready', 'equipment_ids' => [$a->id, $foreign->id], 'hours' => [$a->id => 1, $foreign->id => 1]])->assertSessionHasErrors('equipment_ids.1');
        $this->post(route('equipment.preparations.bulk'), ['prep_date' => now()->addDay()->toDateString(), 'status' => 'ready', 'equipment_ids' => [$a->id], 'hours' => [$a->id => 1]])->assertSessionHasErrors('prep_date');
        $this->post(route('equipment.preparations.bulk'), ['prep_date' => $today, 'status' => 'ready', 'equipment_ids' => [], 'hours' => []])->assertSessionHasErrors('equipment_ids');
        $this->assertSame(0, EquipmentPreparation::count());

        $this->actingAs($this->userWithRole($this->company, 'sales'));
        $this->post(route('equipment.preparations.bulk'), ['prep_date' => $today, 'status' => 'ready', 'equipment_ids' => [$a->id], 'hours' => [$a->id => 1]])->assertForbidden();
        $this->assertSame(0, EquipmentPreparation::count());
    }

    public function test_the_hours_worked_are_required_and_written_into_the_days_reading(): void
    {
        $a = $this->equipment('A');
        $today = now()->toDateString();

        $this->post(route('equipment.preparations.store'), ['equipment_id' => $a->id, 'prep_date' => $today, 'status' => 'ready'])->assertSessionHasErrors('worked_hours');
        $this->post(route('equipment.preparations.store'), ['equipment_id' => $a->id, 'prep_date' => $today, 'worked_hours' => 25, 'status' => 'ready'])->assertSessionHasErrors('worked_hours');
        $this->assertSame(0, EquipmentPreparation::count());

        // A reading of the day with its time in / out exists: the hours update it without losing them.
        EquipmentReading::create(['equipment_id' => $a->id, 'date' => $today, 'worked_hours' => 2, 'check_in' => '07:00', 'check_out' => '09:00', 'operator' => 'قديم']);
        $this->post(route('equipment.preparations.store'), ['equipment_id' => $a->id, 'prep_date' => $today, 'worked_hours' => 8.5, 'operator' => 'سالم', 'status' => 'ready'])->assertSessionHasNoErrors();

        $reading = EquipmentReading::where('equipment_id', $a->id)->firstOrFail();
        $this->assertSame(1, EquipmentReading::count());
        $this->assertSame([8.5, 'سالم', '07:00'], [(float) $reading->worked_hours, $reading->operator, substr((string) $reading->check_in, 0, 5)]);

        // Editing the preparation changes the day's hours.
        $prep = EquipmentPreparation::firstOrFail();
        $this->put(route('equipment.preparations.update', $prep->id), ['equipment_id' => $a->id, 'prep_date' => $today, 'worked_hours' => 6, 'operator' => 'سالم', 'status' => 'ready'])->assertSessionHasNoErrors();
        $this->assertSame(6.0, (float) $reading->fresh()->worked_hours);
        $this->get(route('equipment.preparations.index'))->assertInertia(fn ($p) => $p->where('counts.hours', 6)->where('rows.0.preparation.worked_hours', 6));
    }

    public function test_a_group_needs_the_hours_of_every_ticked_equipment_and_writes_each_ones_reading(): void
    {
        $a = $this->equipment('A');
        $b = $this->equipment('B');
        $today = now()->toDateString();
        $base = ['prep_date' => $today, 'status' => 'ready', 'equipment_ids' => [$a->id, $b->id]];

        $this->post(route('equipment.preparations.bulk'), $base)->assertSessionHasErrors('hours');
        $this->post(route('equipment.preparations.bulk'), $base + ['hours' => [$a->id => 5]])->assertSessionHasErrors('hours');
        $this->assertSame(0, EquipmentPreparation::count());

        $this->post(route('equipment.preparations.bulk'), $base + ['hours' => [$a->id => 5, $b->id => 0]])->assertSessionHasNoErrors();
        $this->assertSame([5.0, 0.0], EquipmentReading::orderBy('equipment_id')->pluck('worked_hours')->map(fn ($h) => (float) $h)->all());
    }

    public function test_the_hours_report_gives_every_equipment_by_day_or_by_month(): void
    {
        $a = $this->equipment('A');
        $b = $this->equipment('B');
        foreach (['2026-05-30' => 6, '2026-06-01' => 8, '2026-06-02' => 4] as $day => $h) {
            EquipmentReading::create(['equipment_id' => $a->id, 'date' => $day, 'worked_hours' => $h, 'operator' => 'سالم']);
        }
        $reports = app(EquipmentReports::class);

        $daily = $reports->hours(Carbon::parse('2026-05-01'), Carbon::parse('2026-06-30'), 'day');
        $this->assertSame(['2026-05-30', '2026-06-01', '2026-06-02'], array_column($daily['rows'], 'period'));
        $this->assertSame(18.0, $daily['totals']['hours']);

        $monthly = $reports->hours(Carbon::parse('2026-05-01'), Carbon::parse('2026-06-30'), 'month');
        $this->assertSame([['2026-05', 6.0, 1], ['2026-06', 12.0, 2]], array_map(fn ($r) => [$r['period'], $r['hours'], $r['days']], $monthly['rows']));
        // Every equipment is listed, even the one that did not work.
        $this->assertSame([['A', 18.0, 3, 6.0], ['B', 0.0, 0, 0.0]], array_map(fn ($r) => [$r['code'], $r['hours'], $r['days'], $r['avg']], $monthly['by_equipment']));

        $this->get(route('equipment.reports.index', ['type' => 'hours', 'group' => 'month', 'from' => '2026-05-01', 'to' => '2026-06-30']))->assertOk()
            ->assertInertia(fn ($p) => $p->where('report.group', 'month')->where('report.totals.hours', 18));
    }

    public function test_the_morning_alert_names_working_equipment_not_prepared_yesterday(): void
    {
        $a = $this->equipment('A', 'internal');
        $b = $this->equipment('B', 'rented');
        $this->equipment('C', 'available');
        $kinds = fn () => collect(app(AlertService::class)->collect())->firstWhere('kind', 'equipment_not_prepared');

        // A company that never prepares equipment is not nagged.
        $this->assertNull($kinds());

        $yesterday = now()->subDay()->toDateString();
        EquipmentPreparation::create(['company_id' => $this->company->id, 'number' => 'PRP-T1', 'equipment_id' => $a->id, 'prep_date' => $yesterday, 'status' => 'ready']);
        $alert = $kinds();
        $this->assertNotNull($alert);
        $this->assertStringContainsString('1 معدة', $alert['body']); // only B (rented): A was prepared, C is not working

        EquipmentPreparation::create(['company_id' => $this->company->id, 'number' => 'PRP-T2', 'equipment_id' => $b->id, 'prep_date' => $yesterday, 'status' => 'ready']);
        $this->assertNull($kinds());
    }
}
