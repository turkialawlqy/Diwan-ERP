<?php

use App\Services\Permissions\PermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/** Reopening a closed year is its own permission now; every role that could close a year keeps the ability to reopen one. */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistry::class)->syncPermissions();

        $ids = DB::table('permissions')->where('guard_name', 'web')->whereIn('name', ['accounting.fiscal_years.approve', 'accounting.fiscal_years.reopen'])->pluck('id', 'name');
        if (isset($ids['accounting.fiscal_years.approve'], $ids['accounting.fiscal_years.reopen'])) {
            $already = DB::table('role_has_permissions')->where('permission_id', $ids['accounting.fiscal_years.reopen'])->pluck('role_id');
            DB::table('role_has_permissions')->where('permission_id', $ids['accounting.fiscal_years.approve'])->whereNotIn('role_id', $already)->pluck('role_id')
                ->each(fn ($roleId) => DB::table('role_has_permissions')->insert(['permission_id' => $ids['accounting.fiscal_years.reopen'], 'role_id' => $roleId]));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Grants stay: removing them could take away access an owner gave on purpose.
    }
};
