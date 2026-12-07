<?php

use App\Services\Permissions\PermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * 1.8.10: site material requests (asked for, approved, issued from the warehouse or sent to purchasing), and a
 * purchase request may carry the project it is for.
 */
return new class extends Migration
{
    protected const GRANTS = [
        ['projects.costs.view', 'projects.material_requests.view'],
        ['projects.costs.create', 'projects.material_requests.create'],
        ['projects.projects.edit', 'projects.material_requests.approve'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('project_material_requests')) {
            Schema::create('project_material_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('project_id')->constrained()->cascadeOnDelete();
                $table->string('number', 60);
                $table->date('date');
                $table->date('required_date')->nullable();
                $table->string('status', 20)->default('pending');   // pending, approved, rejected, fulfilled, closed
                $table->text('notes')->nullable();
                $table->string('decision_notes', 1000)->nullable();
                $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('purchase_request_id')->nullable()->constrained('purchase_requests')->nullOnDelete();
                $table->timestamps();
                $table->index(['company_id', 'project_id', 'status']);
            });
            Schema::create('project_material_request_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('project_material_request_id')->constrained('project_material_requests', 'id', 'pmr_items_request_fk')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained()->restrictOnDelete();
                $table->foreignId('boq_item_id')->nullable()->constrained('project_boq_items')->nullOnDelete();
                $table->decimal('quantity', 15, 4);
                $table->decimal('issued_quantity', 15, 4)->default(0);
                $table->decimal('ordered_quantity', 15, 4)->default(0);
                $table->string('notes', 500)->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasColumn('purchase_requests', 'project_id')) {
            Schema::table('purchase_requests', fn (Blueprint $table) => $table->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete());
        }

        app(PermissionRegistry::class)->syncPermissions();
        $ids = DB::table('permissions')->where('guard_name', 'web')->whereIn('name', collect(self::GRANTS)->flatten()->unique()->all())->pluck('id', 'name');
        foreach (self::GRANTS as [$from, $to]) {
            if (! isset($ids[$from], $ids[$to])) {
                continue;
            }
            $already = DB::table('role_has_permissions')->where('permission_id', $ids[$to])->pluck('role_id');
            DB::table('role_has_permissions')->where('permission_id', $ids[$from])->whereNotIn('role_id', $already)->pluck('role_id')
                ->each(fn ($roleId) => DB::table('role_has_permissions')->insert(['permission_id' => $ids[$to], 'role_id' => $roleId]));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('project_material_request_items');
        Schema::dropIfExists('project_material_requests');
        if (Schema::hasColumn('purchase_requests', 'project_id')) {
            Schema::table('purchase_requests', fn (Blueprint $table) => $table->dropConstrainedForeignId('project_id'));
        }
    }
};
