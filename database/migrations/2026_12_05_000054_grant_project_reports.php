<?php

use App\Services\Permissions\PermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * 1.8.10 adds «تقارير المقاولات»: roles that already see both the billings and the costs of projects may view and
 * export the reports (they show nothing those two screens do not).
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistry::class)->syncPermissions();

        $ids = DB::table('permissions')->where('guard_name', 'web')
            ->whereIn('name', ['projects.billings.view', 'projects.costs.view', 'projects.reports.view', 'projects.reports.export'])->pluck('id', 'name');
        if (count($ids) === 4) {
            $roles = DB::table('role_has_permissions')->where('permission_id', $ids['projects.billings.view'])
                ->whereIn('role_id', DB::table('role_has_permissions')->where('permission_id', $ids['projects.costs.view'])->select('role_id'))->pluck('role_id');
            foreach (['projects.reports.view', 'projects.reports.export'] as $name) {
                $already = DB::table('role_has_permissions')->where('permission_id', $ids[$name])->pluck('role_id')->all();
                foreach ($roles as $roleId) {
                    if (! in_array($roleId, $already)) {
                        DB::table('role_has_permissions')->insert(['permission_id' => $ids[$name], 'role_id' => $roleId]);
                    }
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Grants stay: removing them could take away access an owner gave on purpose.
    }
};
