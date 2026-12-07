<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Only three roles from now on: Administrator (was Admin), Client (was Viewer), Titular (was Producer).
 *
 *  - the three system roles are renamed in place, so every account keeps its role;
 *  - the Titular also gets the client's storefront permissions (it can watch films on the site);
 *  - any other role (created by hand on the Roles page) is removed; its accounts keep their other
 *    roles, and those left with none become Client — never more rights than before. Each moved
 *    account is logged, so an administrator can give the Administrator role back where it is due;
 *  - pending invitations that named a removed role invite as Client instead.
 */
return new class extends Migration
{
    private const RENAMES = ['Admin' => 'Administrator', 'Viewer' => 'Client', 'Producer' => 'Titular'];

    private const STOREFRONT = ['storefront.access', 'wallet.top_up', 'content.purchase', 'content.watch', 'profile.manage'];

    /** @var array<int, int> removed role id => role id pending invitations get instead */
    private array $remap = [];

    public function up(): void
    {
        if (! DB::table('roles')->exists()) {
            return; // fresh database: AccessControlSeeder creates the three roles
        }

        DB::transaction(function (): void {
            foreach (self::RENAMES as $old => $new) {
                $this->rename($old, $new);
            }

            $client = DB::table('roles')->where('name', 'Client')->value('id');
            $titular = DB::table('roles')->where('name', 'Titular')->value('id');
            $kept = DB::table('roles')->whereIn('name', array_values(self::RENAMES))->pluck('id')->all();

            if ($titular !== null) {
                $now = now();
                foreach (DB::table('permissions')->whereIn('code', self::STOREFRONT)->pluck('id') as $permissionId) {
                    DB::table('permission_role')->updateOrInsert(
                        ['permission_id' => $permissionId, 'role_id' => $titular],
                        ['created_at' => $now, 'updated_at' => $now],
                    );
                }
            }

            $extra = DB::table('roles')->whereNotIn('id', $kept)->get(['id', 'name']);
            foreach ($extra as $role) {
                $userIds = DB::table('role_user')->where('role_id', $role->id)->pluck('user_id');
                DB::table('role_user')->where('role_id', $role->id)->delete();
                foreach ($userIds as $userId) {
                    $left = DB::table('role_user')->where('user_id', $userId)->whereIn('role_id', $kept)->exists();
                    if (! $left && $client !== null) {
                        DB::table('role_user')->insert(['user_id' => $userId, 'role_id' => $client, 'created_at' => now(), 'updated_at' => now()]);
                    }
                    $email = DB::table('users')->where('id', $userId)->value('email');
                    $this->report("Rolul „{$role->name}” a fost eliminat: {$email} ".($left ? 'își păstrează celelalte roluri.' : 'este acum Client.'));
                }
                DB::table('permission_role')->where('role_id', $role->id)->delete();
                DB::table('roles')->where('id', $role->id)->delete();
                if ($client !== null) {
                    $this->remap[(int) $role->id] = (int) $client;
                }
                $this->report("Rol eliminat: {$role->name} (".count($userIds).' conturi).');
            }

            if ($this->remap !== []) {
                DB::table('invitations')->where('status', 'pending')->get(['id', 'role_ids'])->each(function ($invitation): void {
                    $ids = array_map('intval', (array) json_decode((string) $invitation->role_ids, true));
                    $mapped = array_values(array_unique(array_map(fn (int $id) => $this->remap[$id] ?? $id, $ids)));
                    if ($mapped !== $ids) {
                        DB::table('invitations')->where('id', $invitation->id)->update(['role_ids' => json_encode($mapped)]);
                    }
                });
            }
        });
    }

    public function down(): void
    {
        // Names only: removed roles and moved accounts are not restored.
        foreach (self::RENAMES as $old => $new) {
            if (! DB::table('roles')->where('name', $old)->exists()) {
                DB::table('roles')->where('name', $new)->update(['name' => $old]);
            }
        }
    }

    /** A role created by hand with the new name is folded into the system role, which keeps its id. */
    private function rename(string $old, string $new): void
    {
        $system = DB::table('roles')->where('name', $old)->first();
        $existing = DB::table('roles')->where('name', $new)->first();
        if ($system === null) {
            if ($existing !== null) {
                DB::table('roles')->where('id', $existing->id)->update(['is_system' => true]);
            }

            return;
        }
        if ($existing !== null) {
            foreach (DB::table('role_user')->where('role_id', $existing->id)->pluck('user_id') as $userId) {
                DB::table('role_user')->updateOrInsert(['user_id' => $userId, 'role_id' => $system->id], ['created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('role_user')->where('role_id', $existing->id)->delete();
            DB::table('permission_role')->where('role_id', $existing->id)->delete();
            DB::table('roles')->where('id', $existing->id)->delete();
            $this->remap[(int) $existing->id] = (int) $system->id;
            $this->report("Rolul creat manual „{$new}” a fost unit cu rolul de sistem {$old} → {$new}.");
        }
        DB::table('roles')->where('id', $system->id)->update(['name' => $new, 'is_system' => true, 'updated_at' => now()]);
    }

    private function report(string $line): void
    {
        Log::warning('[roles] '.$line);
        if (app()->runningInConsole()) {
            fwrite(STDOUT, '  '.$line.PHP_EOL);
        }
    }
};
