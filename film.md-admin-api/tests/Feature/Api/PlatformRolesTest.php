<?php

namespace Tests\Feature\Api;

use App\Models\Invitation;
use App\Models\Permission;
use App\Models\PersonalAccessToken;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Only three roles: Administrator, Client, Titular — and the titular can also watch on the storefront. */
class PlatformRolesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessControlSeeder::class);
    }

    public function test_the_seeder_creates_exactly_the_three_roles(): void
    {
        $this->assertEqualsCanonicalizing(Role::NAMES, Role::query()->pluck('name')->all());
        $this->assertSame(Role::CLIENT, Role::query()->where('is_default', true)->value('name'));

        $titular = Role::query()->where('name', Role::TITULAR)->firstOrFail()->permissions()->pluck('code')->all();
        foreach ([...Role::STOREFRONT_PERMISSIONS, 'content.scope_assigned', 'content.view_financials'] as $code) {
            $this->assertContains($code, $titular);
        }
        $client = Role::query()->where('name', Role::CLIENT)->firstOrFail();
        $this->assertFalse($client->admin_panel_access);
        $this->assertEqualsCanonicalizing(Role::STOREFRONT_PERMISSIONS, $client->permissions()->pluck('code')->all());
    }

    public function test_no_other_role_can_be_created(): void
    {
        $admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        [, $token] = PersonalAccessToken::issue($admin, 'roles-test');

        $this->postJson('/api/v1/admin/roles', ['name' => 'Editor', 'permission_ids' => [Permission::query()->value('id')]], ['Authorization' => "Bearer {$token}"])
            ->assertUnprocessable();
        $this->assertCount(3, Role::query()->get());
    }

    public function test_a_titular_can_use_the_storefront_and_its_scoped_admin(): void
    {
        $titular = User::factory()->create(['status' => 'active']);
        $titular->roles()->sync([Role::query()->where('name', Role::TITULAR)->value('id')]);
        [, $token] = PersonalAccessToken::issue($titular->fresh(), 'roles-test');
        $headers = ['Authorization' => "Bearer {$token}"];

        $this->getJson('/api/v1/storefront/account', $headers)->assertOk();
        $this->getJson('/api/v1/storefront/continue-watching', $headers)->assertOk();
        $this->getJson('/api/v1/admin/content', $headers)->assertOk()->assertJsonCount(0, 'items');
        $this->getJson('/api/v1/admin/users', $headers)->assertForbidden();
    }

    public function test_the_migration_renames_the_roles_and_folds_any_other_role_into_client(): void
    {
        // A database as it was: Admin / Viewer / Producer, plus roles made by hand.
        foreach (['Administrator' => 'Admin', 'Client' => 'Viewer', 'Titular' => 'Producer'] as $new => $old) {
            Role::query()->where('name', $new)->update(['name' => $old]);
        }
        $titularRole = Role::query()->where('name', 'Producer')->firstOrFail();
        $titularRole->permissions()->detach(Permission::query()->whereIn('code', Role::STOREFRONT_PERMISSIONS)->pluck('id'));
        $editor = Role::query()->create(['name' => 'Editor', 'admin_panel_access' => true, 'is_system' => false]);
        $editor->permissions()->sync(Permission::query()->whereIn('code', ['admin.access', 'cms.view', 'cms.edit'])->pluck('id'));
        $handMadeTitular = Role::query()->create(['name' => 'Titular', 'admin_panel_access' => true, 'is_system' => false]);

        $onlyEditor = User::factory()->create(['email' => 'editor@example.com']);
        $onlyEditor->roles()->sync([$editor->id]);
        $editorAndProducer = User::factory()->create(['email' => 'both@example.com']);
        $editorAndProducer->roles()->sync([$editor->id, $titularRole->id]);
        $inHandMade = User::factory()->create(['email' => 'handmade@example.com']);
        $inHandMade->roles()->sync([$handMadeTitular->id]);
        $invitation = Invitation::query()->create([
            'email' => 'new@example.com', 'name' => 'New', 'token_hash' => hash('sha256', 'x'), 'role_ids' => [$editor->id],
            'assigned_content_ids' => [], 'status' => 'pending', 'expires_at' => now()->addDay(),
        ]);

        ob_start();
        (require database_path('migrations/2026_12_07_120000_reduce_roles_to_administrator_client_titular.php'))->up();
        ob_end_clean();

        $this->assertEqualsCanonicalizing(Role::NAMES, Role::query()->pluck('name')->all());
        $client = Role::query()->where('name', Role::CLIENT)->value('id');
        // The renamed role keeps its id, so its accounts keep their role.
        $this->assertSame($titularRole->id, Role::query()->where('name', Role::TITULAR)->value('id'));
        $this->assertSame([Role::CLIENT], $onlyEditor->fresh()->roles()->pluck('name')->all());
        $this->assertSame([Role::TITULAR], $editorAndProducer->fresh()->roles()->pluck('name')->all());
        $this->assertSame([Role::TITULAR], $inHandMade->fresh()->roles()->pluck('name')->all());
        $this->assertSame([$client], $invitation->fresh()->role_ids);
        $this->assertFalse($onlyEditor->fresh()->hasAdminPanelAccess());
        $this->assertEqualsCanonicalizing(
            Role::STOREFRONT_PERMISSIONS,
            array_values(array_intersect(Role::STOREFRONT_PERMISSIONS, $titularRole->permissions()->pluck('code')->all())),
        );
        $this->assertSame(0, DB::table('permission_role')->whereNotIn('role_id', Role::query()->pluck('id'))->count());
    }
}
