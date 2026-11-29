<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Admin role was seeded without "cms.delete" and "users.delete", so the
 * admin panel never showed the delete buttons. Seeders cannot run in
 * production, hence a migration.
 */
return new class extends Migration
{
    private const CODES = ['cms.delete', 'users.delete'];

    public function up(): void
    {
        $role = DB::table('roles')->where('name', 'Admin')->first();

        if ($role === null) {
            return;
        }

        $permissionIds = DB::table('permissions')->whereIn('code', self::CODES)->pluck('id');

        foreach ($permissionIds as $permissionId) {
            DB::table('permission_role')->updateOrInsert(
                ['role_id' => $role->id, 'permission_id' => $permissionId],
                ['created_at' => now(), 'updated_at' => now()],
            );
        }
    }

    public function down(): void
    {
        // Permissions granted here are left in place: removing them could take
        // away access an administrator granted on purpose in the meantime.
    }
};
