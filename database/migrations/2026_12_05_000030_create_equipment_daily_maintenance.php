<?php

use App\Services\Permissions\PermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * «الصيانة اليومية للمعدات»: each company keeps its own list of maintenance items (engine oil, oil filter, greasing...),
 * and one record per equipment per day says which of them were done. The default items are added to a company the
 * first time it opens the screen (DailyMaintenanceItem::ensureDefaults).
 */
return new class extends Migration
{
    /** A role that could already do the action on maintenance orders gets it on the daily maintenance. */
    protected const GRANTS = [
        'equipment.maintenance.view' => ['equipment.daily_maintenance.view'],
        'equipment.maintenance.create' => ['equipment.daily_maintenance.create', 'equipment.daily_maintenance.edit'],
        'equipment.maintenance.delete' => ['equipment.daily_maintenance.delete'],
    ];

    public function up(): void
    {
        // Index names are explicit: MySQL limits identifiers to 64 characters.
        Schema::create('equipment_daily_maintenance_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'name'], 'eq_dm_items_company_name_unique');
        });

        Schema::create('equipment_daily_maintenances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('equipment_id')->constrained('equipment')->cascadeOnDelete();
            $table->date('date');
            $table->string('technician', 120)->nullable();
            $table->decimal('hours_reading', 12, 1)->nullable();
            $table->decimal('km_reading', 12, 1)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['equipment_id', 'date'], 'eq_dm_equipment_date_unique');
            $table->index(['company_id', 'date'], 'eq_dm_company_date_idx');
        });

        // The items done that day; an item that was not done has no line.
        Schema::create('equipment_daily_maintenance_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('daily_maintenance_id')->constrained('equipment_daily_maintenances', 'id', 'eq_dm_lines_record_fk')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('equipment_daily_maintenance_items', 'id', 'eq_dm_lines_item_fk')->cascadeOnDelete();
            $table->decimal('quantity', 12, 3)->nullable();
            $table->string('notes', 255)->nullable();
            $table->unique(['daily_maintenance_id', 'item_id'], 'eq_dm_lines_record_item_unique');
        });

        app(PermissionRegistry::class)->syncPermissions();
        $names = collect(self::GRANTS)->flatMap(fn ($to, $from) => [$from, ...$to])->unique()->all();
        $ids = DB::table('permissions')->where('guard_name', 'web')->whereIn('name', $names)->pluck('id', 'name');
        foreach (self::GRANTS as $from => $targets) {
            foreach ($targets as $to) {
                if (! isset($ids[$from], $ids[$to])) {
                    continue;
                }
                $already = DB::table('role_has_permissions')->where('permission_id', $ids[$to])->pluck('role_id');
                DB::table('role_has_permissions')->where('permission_id', $ids[$from])->whereNotIn('role_id', $already)->pluck('role_id')
                    ->each(fn ($roleId) => DB::table('role_has_permissions')->insert(['permission_id' => $ids[$to], 'role_id' => $roleId]));
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_daily_maintenance_lines');
        Schema::dropIfExists('equipment_daily_maintenances');
        Schema::dropIfExists('equipment_daily_maintenance_items');
    }
};
