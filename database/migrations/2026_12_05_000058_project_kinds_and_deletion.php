<?php

use App\Services\Permissions\PermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Internal projects (no client: cost only), joint ventures (our share of the contract) and deleting a project
 * that carries nothing yet (it goes to the recycle bin).
 */
return new class extends Migration
{
    /** [held permission, granted permission] */
    protected const GRANTS = [['projects.projects.create', 'projects.projects.delete']];

    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            if (! Schema::hasColumn('projects', 'kind')) {
                $table->string('kind', 20)->default('contract');
            }
            if (! Schema::hasColumn('projects', 'jv_partner')) {
                $table->string('jv_partner')->nullable();
            }
            if (! Schema::hasColumn('projects', 'jv_share_percent')) {
                $table->decimal('jv_share_percent', 5, 2)->default(100);
            }
        });
        Schema::table('projects', fn (Blueprint $table) => $table->unsignedBigInteger('customer_id')->nullable()->change());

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
        Schema::table('projects', function (Blueprint $table) {
            foreach (['kind', 'jv_partner', 'jv_share_percent'] as $column) {
                if (Schema::hasColumn('projects', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
