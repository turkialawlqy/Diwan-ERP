<?php

use App\Services\Permissions\PermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Supplier groups (1.8.10): a role that could already do an action on suppliers, or on customer groups, gets the same
 * action on supplier groups, so nobody has to be re-granted by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistry::class)->syncPermissions();

        $ids = DB::table('permissions')->where('guard_name', 'web')->pluck('id', 'name');
        foreach (['view', 'create', 'edit', 'delete'] as $action) {
            $new = $ids["purchases.supplier_groups.{$action}"] ?? null;
            $from = array_filter([$ids["purchases.suppliers.{$action}"] ?? null, $ids["sales.customer_groups.{$action}"] ?? null]);
            if (! $new || ! $from) {
                continue;
            }
            $already = DB::table('role_has_permissions')->where('permission_id', $new)->pluck('role_id');
            DB::table('role_has_permissions')->whereIn('permission_id', $from)->whereNotIn('role_id', $already)->distinct()->pluck('role_id')
                ->each(fn ($roleId) => DB::table('role_has_permissions')->insert(['permission_id' => $new, 'role_id' => $roleId]));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Grants stay: removing them could take away access an owner gave on purpose.
    }
};
