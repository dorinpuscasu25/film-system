<?php

namespace Tests\Feature\Api;

use App\Mail\UserInvitationMail;
use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\Invitation;
use App\Models\PersonalAccessToken;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The login account of a titular: invited from the Titulari screen, linked, resent, unlinked. */
class HolderAccessApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);
        $this->admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        Mail::fake();
    }

    public function test_a_new_titular_can_get_an_account_invitation_that_links_it_on_acceptance(): void
    {
        $film = Content::query()->where('status', Content::STATUS_PUBLISHED)->firstOrFail();
        $response = $this->postJson('/api/v1/admin/content-creators', [
            'name' => 'Studio Nou SRL', 'email' => 'studio@example.com', 'contact_person' => 'Ana Popescu',
            'content_ids' => [$film->id], 'access_mode' => 'invite', 'access_email' => 'ana@example.com',
        ], $this->auth())->assertCreated()
            ->assertJsonPath('access_result.mode', 'invited')
            ->assertJsonPath('access.user', null)
            ->assertJsonPath('access.invitation.email', 'ana@example.com');

        $holder = ContentCreator::query()->findOrFail($response->json('creator.id'));
        $invitation = Invitation::query()->where('content_creator_id', $holder->id)->sole();
        $this->assertSame('pending', $invitation->status);
        Mail::assertSent(UserInvitationMail::class, fn (UserInvitationMail $mail) => $mail->hasTo('ana@example.com') && $mail->roleNames === ['Producer']);

        // The titular's email changes meanwhile: the invitation still knows its titular.
        $holder->forceFill(['email' => 'contabilitate@example.com'])->save();
        $token = (string) str($response->json('access_result.accept_url'))->after('token=');
        $this->postJson("/api/v1/invites/{$token}/accept", [
            'name' => 'Ana Popescu', 'password' => 'Str0ng!Passw0rd#', 'password_confirmation' => 'Str0ng!Passw0rd#',
        ])->assertOk()->assertJsonPath('redirect_app', 'admin');

        $user = User::query()->where('email', 'ana@example.com')->firstOrFail();
        $this->assertSame($user->id, $holder->fresh()->user_id);
        $this->assertTrue($user->roles()->where('name', 'Producer')->exists());
        // It sees the titular's films (they follow the titular, not a copied list).
        $this->assertContains($film->id, $user->fresh()->assignedContentIds());

        $this->getJson('/api/v1/admin/content-creators', $this->auth())->assertOk()
            ->assertJsonPath('items.0.access.user.email', 'ana@example.com')
            ->assertJsonPath('items.0.access.invitation', null);
        $this->getJson('/api/v1/admin/users', $this->auth())->assertOk();
    }

    public function test_an_email_that_already_has_an_account_is_linked_without_an_invitation(): void
    {
        $holder = ContentCreator::query()->create(['name' => 'Ion Regizorul', 'email' => 'ion@example.com', 'is_active' => true]);
        $user = User::factory()->create(['email' => 'ion@example.com', 'status' => 'active']);
        $user->syncRoleIds([Role::query()->where('name', 'Viewer')->value('id')]);

        $this->postJson("/api/v1/admin/content-creators/{$holder->id}/access/invite", [], $this->auth())->assertOk()
            ->assertJsonPath('access_result.mode', 'linked')
            ->assertJsonPath('access.user.id', $user->id);

        Mail::assertNothingSent();
        $this->assertSame($user->id, $holder->fresh()->user_id);
        $this->assertEqualsCanonicalizing(['Viewer', 'Producer'], $user->fresh()->roles()->pluck('name')->all());

        // A titular that has an account cannot invite someone else before unlinking it.
        $this->postJson("/api/v1/admin/content-creators/{$holder->id}/access/invite", ['email' => 'altcineva@example.com'], $this->auth())
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_resending_replaces_the_link_and_unlinking_keeps_the_account(): void
    {
        $holder = ContentCreator::query()->create(['name' => 'Nord Film SRL', 'email' => 'nord@example.com', 'is_active' => true]);
        $first = $this->postJson("/api/v1/admin/content-creators/{$holder->id}/access/invite", [], $this->auth())->assertOk()->json('access_result.accept_url');
        $second = $this->postJson("/api/v1/admin/content-creators/{$holder->id}/access/resend", [], $this->auth())->assertOk()
            ->assertJsonPath('access_result.mode', 'invited')->json('access_result.accept_url');

        $this->assertNotSame($first, $second);
        $this->assertSame(['cancelled', 'pending'], Invitation::query()->where('content_creator_id', $holder->id)->orderBy('id')->pluck('status')->all());
        $this->getJson('/api/v1/invites/'.str($first)->after('token='))->assertNotFound();
        $this->getJson('/api/v1/invites/'.str($second)->after('token='))->assertOk();

        // Linking an existing account cancels the pending invitation.
        $user = User::factory()->create(['email' => 'manager@example.com', 'status' => 'active']);
        $user->syncRoleIds([Role::query()->where('name', 'Viewer')->value('id')]);
        $this->postJson("/api/v1/admin/content-creators/{$holder->id}/access/link", ['user_id' => $user->id], $this->auth())->assertOk()
            ->assertJsonPath('access.user.id', $user->id);
        $this->assertSame(0, Invitation::query()->where('content_creator_id', $holder->id)->where('status', 'pending')->count());

        $this->deleteJson("/api/v1/admin/content-creators/{$holder->id}/access", [], $this->auth())->assertOk()
            ->assertJsonPath('access.user', null);
        $this->assertNull($holder->fresh()->user_id);
        // The account stays, without the Producer role it only had for this titular.
        $this->assertSame(['Viewer'], $user->fresh()->roles()->pluck('name')->all());
    }

    private function auth(): array
    {
        [, $token] = PersonalAccessToken::issue($this->admin, 'holder-access-test');

        return ['Authorization' => 'Bearer '.$token];
    }
}
