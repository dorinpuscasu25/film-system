<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\PersonalAccessToken;
use App\Models\Role;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AdminUserBulkDeleteApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccessControlSeeder::class);
        Mail::fake();
        RateLimiter::clear('');
    }

    private function admin(): User
    {
        return User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
    }

    private function viewer(string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->roles()->sync([Role::query()->where('is_default', true)->value('id')]);

        return $user;
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function staff(string $roleName, array $permissions): User
    {
        $role = Role::query()->create(['name' => $roleName, 'admin_panel_access' => true, 'is_system' => false, 'is_default' => false]);
        $role->permissions()->sync(Permission::query()->whereIn('code', $permissions)->pluck('id'));
        $user = User::factory()->create();
        $user->roles()->sync([$role->id]);

        return $user;
    }

    private function headers(User $user): array
    {
        [, $token] = PersonalAccessToken::issue($user, 'test');

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_bulk_delete_requires_the_users_delete_permission(): void
    {
        $editor = $this->staff('Editor', ['admin.access', 'users.view', 'users.edit']);
        $victim = $this->viewer('victim@example.com');

        $this->postJson('/api/v1/admin/users/bulk-delete', ['ids' => [$victim->id]], $this->headers($editor))
            ->assertForbidden();

        $this->assertSame('active', $victim->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'user.deleted']);
    }

    public function test_bulk_delete_anonymises_like_single_delete_and_skips_own_account(): void
    {
        $admin = $this->admin();
        $headers = $this->headers($admin);
        $single = $this->viewer('single@example.com');
        $first = $this->viewer('first@example.com');
        $second = $this->viewer('second@example.com');
        [, $firstToken] = PersonalAccessToken::issue($first, 'victim');

        $wallets = app(WalletService::class);
        $wallet = $wallets->ensureWallet($first);
        $wallets->credit($wallet, 50, WalletTransaction::TYPE_ADJUSTMENT, 'Test credit', ['funding_source' => 'platform']);
        $ledgerBefore = WalletTransaction::query()->where('wallet_id', $wallet->id)->count();
        $balanceBefore = round((float) $wallet->fresh()->balance_amount, 2);
        $this->assertGreaterThan(0, $balanceBefore);

        $this->deleteJson("/api/v1/admin/users/{$single->id}", [], $headers)->assertNoContent();

        $this->postJson('/api/v1/admin/users/bulk-delete', [
            'ids' => [$first->id, $admin->id, $second->id, 999999],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('deleted_ids', [$first->id, $second->id])
            ->assertJsonCount(2, 'skipped')
            ->assertJsonPath('skipped.0.id', $admin->id)
            ->assertJsonPath('skipped.0.reason', 'self')
            ->assertJsonPath('skipped.1.id', 999999)
            ->assertJsonPath('skipped.1.reason', 'not_found');

        // The actor is untouched.
        $this->assertSame('active', $admin->fresh()->status);
        $this->assertSame('admin@filmoteca.md', $admin->fresh()->email);

        // Every bulk-deleted account ends up exactly like a single-deleted one.
        $expected = $this->deletedShape($single->fresh());
        foreach ([$first, $second] as $user) {
            $user->refresh();
            $this->assertSame($expected, $this->deletedShape($user));
            $this->assertDatabaseHas('users', ['id' => $user->id]);
            $this->assertDatabaseHas('audit_logs', ['action' => 'user.deleted', 'entity_id' => (string) $user->id, 'user_id' => $admin->id]);
            $this->assertDatabaseHas('audit_logs', ['action' => 'account.deleted', 'entity_id' => (string) $user->id]);
        }

        // Sessions are revoked, the ledger is kept and the balance forfeited.
        $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$firstToken])->assertUnauthorized();
        $this->assertSame(0.0, round((float) $first->wallet()->first()->balance_amount, 2));
        $this->assertSame($ledgerBefore + 1, WalletTransaction::query()->where('wallet_id', $wallet->id)->count());

        $log = AuditLog::query()
            ->where('action', 'user.deleted')
            ->where('entity_id', (string) $first->id)
            ->firstOrFail();
        $this->assertTrue($log->payload['bulk']);
        $this->assertSame('first@example.com', $log->payload['email']);
        $this->assertEquals($balanceBefore, $log->payload['forfeited_balance']);

        // Deleted accounts disappear from the admin list.
        $emails = collect($this->getJson('/api/v1/admin/users', $headers)->assertOk()->json('users'))->pluck('email');
        $this->assertNotContains($first->email, $emails);
        $this->assertNotContains($second->email, $emails);
    }

    public function test_bulk_delete_never_removes_the_last_active_administrator(): void
    {
        $firstAdmin = $this->admin();
        $secondAdmin = User::factory()->create(['email' => 'second-admin@example.com']);
        $secondAdmin->roles()->sync([Role::query()->where('name', 'Administrator')->value('id')]);
        $manager = $this->staff('User manager', ['admin.access', 'users.view', 'users.edit', 'users.delete', 'settings.manage_roles']);

        $this->postJson('/api/v1/admin/users/bulk-delete', [
            'ids' => [$secondAdmin->id, $firstAdmin->id],
        ], $this->headers($manager))
            ->assertOk()
            ->assertJsonPath('deleted_ids', [$secondAdmin->id])
            ->assertJsonPath('skipped.0.id', $firstAdmin->id)
            ->assertJsonPath('skipped.0.reason', 'last_admin')
            ->assertJsonPath('skipped.0.email', 'admin@filmoteca.md');

        $this->assertSame('deleted', $secondAdmin->fresh()->status);
        $this->assertSame('active', $firstAdmin->fresh()->status);

        // The single delete follows the same rule.
        $this->deleteJson("/api/v1/admin/users/{$firstAdmin->id}", [], $this->headers($manager))
            ->assertUnprocessable();
        $this->assertSame('active', $firstAdmin->fresh()->status);
    }

    public function test_bulk_delete_skips_accounts_the_actor_cannot_manage(): void
    {
        $deleter = $this->staff('Deleter', ['admin.access', 'users.view', 'users.edit', 'users.delete']);
        $admin = $this->admin();
        $viewer = $this->viewer('viewer@example.com');

        $this->postJson('/api/v1/admin/users/bulk-delete', [
            'ids' => [$admin->id, $viewer->id],
        ], $this->headers($deleter))
            ->assertOk()
            ->assertJsonPath('deleted_ids', [$viewer->id])
            ->assertJsonPath('skipped.0.reason', 'forbidden');

        $this->assertSame('active', $admin->fresh()->status);
    }

    public function test_bulk_delete_validates_the_id_list(): void
    {
        $headers = $this->headers($this->admin());

        $this->postJson('/api/v1/admin/users/bulk-delete', ['ids' => []], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids');

        $this->postJson('/api/v1/admin/users/bulk-delete', ['ids' => range(1, 101)], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids');

        $this->postJson('/api/v1/admin/users/bulk-delete', ['ids' => ['abc']], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids.0');
    }

    /**
     * @return array<string, mixed>
     */
    private function deletedShape(User $user): array
    {
        return [
            'status' => $user->status,
            'name' => $user->name,
            'email_is_placeholder' => str_ends_with($user->email, '@deleted.invalid'),
            'deleted' => $user->deleted_at !== null,
            'email_verified' => $user->email_verified_at !== null,
            'roles' => $user->roles()->count(),
            'tokens' => $user->apiTokens()->count(),
            'profiles' => $user->profiles()->count(),
        ];
    }
}
