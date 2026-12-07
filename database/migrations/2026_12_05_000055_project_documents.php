<?php

use App\Services\Permissions\PermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * 1.8.10: the project file takes documents, filed by folder (contract, drawings, correspondence…), and so do its
 * billings, subcontracts, variations, claims and guarantees. Roles that work on projects get the attachment permissions.
 */
return new class extends Migration
{
    protected const GRANTS = [
        ['projects.projects.view', 'admin.attachments.view'],
        ['projects.projects.edit', 'admin.attachments.create'],
        ['projects.billings.create', 'admin.attachments.create'],
        ['projects.subcontracts.create', 'admin.attachments.create'],
        ['projects.projects.edit', 'admin.attachments.delete'],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('attachments', 'category')) {
            Schema::table('attachments', fn (Blueprint $table) => $table->string('category', 40)->nullable());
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
        if (Schema::hasColumn('attachments', 'category')) {
            Schema::table('attachments', fn (Blueprint $table) => $table->dropColumn('category'));
        }
    }
};
