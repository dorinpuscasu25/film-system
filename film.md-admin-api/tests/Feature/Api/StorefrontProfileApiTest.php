<?php

namespace Tests\Feature\Api;

use App\Models\Content;
use App\Models\PersonalAccessToken;
use App\Models\Role;
use App\Models\User;
use App\Services\AccountProfileService;
use App\Services\WalletService;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontProfileApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessControlSeeder::class,
            TaxonomySeeder::class,
            ContentSeeder::class,
        ]);
    }

    public function test_profiles_can_be_created_updated_and_deleted(): void
    {
        [$user, $token] = $this->createViewerAndToken();

        $createResponse = $this->postJson('/api/v1/storefront/profiles', [
            'name' => 'Kids',
            'avatar_color' => 'from-green-400 to-emerald-600',
            'avatar_label' => 'K',
            'is_kids' => true,
        ], [
            'Authorization' => 'Bearer '.$token,
        ]);

        $createResponse
            ->assertCreated()
            ->assertJsonPath('profile.name', 'Kids')
            ->assertJsonPath('profile.is_kids', true)
            ->assertJsonPath('profile.max_age_rating', AccountProfileService::KIDS_MAX_AGE_RATING)
            ->assertJsonCount(2, 'profiles');

        $createdProfileId = (string) $createResponse->json('profile.id');

        $this->patchJson("/api/v1/storefront/profiles/{$createdProfileId}", [
            'name' => 'Kids Updated',
            'avatar_color' => 'from-cyan-500 to-blue-600',
            'avatar_label' => 'KU',
            'is_kids' => false,
        ], [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertOk()
            ->assertJsonPath('profile.name', 'Kids Updated')
            ->assertJsonPath('profile.is_kids', false)
            ->assertJsonPath('profile.max_age_rating', null);

        $this->deleteJson("/api/v1/storefront/profiles/{$createdProfileId}", [], [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertOk()
            ->assertJsonCount(1, 'profiles');

        $this->assertDatabaseMissing('account_profiles', [
            'id' => $createdProfileId,
        ]);
    }

    public function test_profile_favorites_are_tracked_per_profile(): void
    {
        [$user, $token] = $this->createViewerAndToken();
        $defaultProfile = $user->profiles()->firstOrFail();
        $secondaryProfile = app(AccountProfileService::class)->create($user, [
            'name' => 'Evening',
            'avatar_color' => 'from-pink-500 to-rose-500',
            'avatar_label' => 'E',
            'is_kids' => false,
        ]);
        $content = Content::query()->where('slug', 'carbon')->firstOrFail();

        $this->putJson("/api/v1/storefront/profiles/{$secondaryProfile->id}/favorites/{$content->slug}", [], [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertOk()
            ->assertJsonPath("favorites_by_profile.{$defaultProfile->id}", [])
            ->assertJsonPath("favorites_by_profile.{$secondaryProfile->id}.0", 'carbon');

        $this->getJson('/api/v1/storefront/account?locale=en', [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertOk()
            ->assertJsonPath("favorites_by_profile.{$secondaryProfile->id}.0", 'carbon');

        $this->deleteJson("/api/v1/storefront/profiles/{$secondaryProfile->id}/favorites/{$content->slug}", [], [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertOk()
            ->assertJsonPath("favorites_by_profile.{$secondaryProfile->id}", []);
    }

    public function test_accounts_can_have_at_most_three_profiles(): void
    {
        [$user, $token] = $this->createViewerAndToken('profile-limit@example.com');

        foreach (['Second', 'Third'] as $name) {
            $this->postJson('/api/v1/storefront/profiles', [
                'name' => $name,
                'avatar_label' => mb_substr($name, 0, 1),
            ], [
                'Authorization' => 'Bearer '.$token,
            ])->assertCreated();
        }

        $this->assertSame(AccountProfileService::MAX_PROFILES_PER_ACCOUNT, $user->fresh()->profiles()->count());

        $this->postJson('/api/v1/storefront/profiles', [
            'name' => 'Fourth',
            'avatar_label' => 'F',
        ], [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('profiles');
    }

    public function test_legacy_accounts_return_only_three_profiles_to_storefront(): void
    {
        [$user, $token] = $this->createViewerAndToken('legacy-profile-limit@example.com');

        foreach (range(2, 5) as $index) {
            $user->profiles()->create([
                'name' => "Legacy {$index}",
                'avatar_label' => (string) $index,
                'avatar_color' => 'from-blue-500 to-purple-600',
                'is_kids' => false,
                'is_default' => false,
                'sort_order' => $index * 10,
            ]);
        }

        $this->assertSame(5, $user->fresh()->profiles()->count());

        $this->getJson('/api/v1/storefront/account?locale=ro', [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertOk()
            ->assertJsonCount(AccountProfileService::MAX_PROFILES_PER_ACCOUNT, 'user.profiles');
    }

    /**
     * @return array{0: User, 1: string}
     */
    public function test_a_pin_protected_profile_needs_its_pin_to_change_or_delete(): void
    {
        [$user, $token] = $this->createViewerAndToken();
        $headers = ['Authorization' => 'Bearer '.$token];
        $adult = $user->profiles()->firstOrFail();

        $this->postJson("/api/v1/storefront/profiles/{$adult->id}/parental/pin", ['pin' => '1234', 'max_age_rating' => 'N-15'], $headers)
            ->assertOk()
            ->assertJsonPath('has_pin', true);

        $this->patchJson("/api/v1/storefront/profiles/{$adult->id}", ['name' => 'Renamed'], $headers)
            ->assertForbidden()
            ->assertJsonPath('requires_pin', true);

        $this->patchJson("/api/v1/storefront/profiles/{$adult->id}", ['name' => 'Renamed', 'pin' => '1234'], $headers)
            ->assertOk()
            ->assertJsonPath('profile.name', 'Renamed')
            ->assertJsonPath('profile.max_age_rating', 'N-15');

        // Changing the PIN takes the old one, or the account password.
        $this->postJson("/api/v1/storefront/profiles/{$adult->id}/parental/pin", ['pin' => '5678'], $headers)
            ->assertForbidden();
        $this->postJson("/api/v1/storefront/profiles/{$adult->id}/parental/pin", ['pin' => '5678', 'current_password' => 'password'], $headers)
            ->assertOk();

        $second = $this->postJson('/api/v1/storefront/profiles', ['name' => 'Second', 'pin' => '5678'], $headers)
            ->assertCreated()
            ->json('profile.id');
        $this->postJson("/api/v1/storefront/profiles/{$second}/parental/pin", ['pin' => '4321'], $headers)->assertOk();

        $this->deleteJson("/api/v1/storefront/profiles/{$second}", [], $headers)
            ->assertForbidden()
            ->assertJsonPath('requires_pin', true);
        $this->deleteJson("/api/v1/storefront/profiles/{$second}", ['pin' => '4321'], $headers)
            ->assertOk();
    }

    public function test_the_parental_pin_guards_leaving_a_kids_profile(): void
    {
        [$user, $token] = $this->createViewerAndToken();
        $headers = ['Authorization' => 'Bearer '.$token];
        $adult = $user->profiles()->firstOrFail();

        $kidsId = $this->postJson('/api/v1/storefront/profiles', ['name' => 'Kids', 'is_kids' => true], $headers)
            ->assertCreated()
            ->json('profile.id');

        $this->postJson("/api/v1/storefront/profiles/{$adult->id}/parental/pin", ['pin' => '2468'], $headers)->assertOk();

        $this->patchJson("/api/v1/storefront/profiles/{$kidsId}", ['name' => 'Kids', 'is_kids' => false], $headers)
            ->assertForbidden()
            ->assertJsonPath('requires_pin', true);
        $this->postJson('/api/v1/storefront/profiles', ['name' => 'Sneaky'], $headers)
            ->assertForbidden()
            ->assertJsonPath('requires_pin', true);
        $this->postJson('/api/v1/storefront/profiles', ['name' => 'More kids', 'is_kids' => true], $headers)
            ->assertCreated();

        $this->patchJson("/api/v1/storefront/profiles/{$kidsId}", ['name' => 'Kids', 'is_kids' => false, 'pin' => '2468'], $headers)
            ->assertOk()
            ->assertJsonPath('profile.is_kids', false);
    }

    public function test_a_forgotten_pin_is_cleared_with_the_account_password(): void
    {
        [$user, $token] = $this->createViewerAndToken();
        $headers = ['Authorization' => 'Bearer '.$token];
        $adult = $user->profiles()->firstOrFail();

        $this->postJson("/api/v1/storefront/profiles/{$adult->id}/parental/pin", ['pin' => '1357', 'max_age_rating' => 'AG'], $headers)->assertOk();

        $this->deleteJson("/api/v1/storefront/profiles/{$adult->id}/parental/pin", ['current_password' => 'wrong'], $headers)
            ->assertForbidden();
        $this->deleteJson("/api/v1/storefront/profiles/{$adult->id}/parental/pin", ['current_password' => 'password'], $headers)
            ->assertOk()
            ->assertJsonPath('has_pin', false);

        $this->assertNull($adult->fresh()->max_age_rating);
    }

    protected function createViewerAndToken(string $email = 'profiles@example.com'): array
    {
        $viewerRole = Role::query()->where('name', 'Client')->firstOrFail();

        $user = User::query()->create([
            'name' => 'Profiles User',
            'email' => $email,
            'password' => 'password',
            'preferred_locale' => 'en',
            'status' => 'active',
            'email_verified_at' => now(),
            'last_seen_at' => now(),
        ]);

        $user->roles()->sync([$viewerRole->id]);

        app(WalletService::class)->ensureWallet($user);
        app(AccountProfileService::class)->ensureDefaultProfile($user);

        [, $plainToken] = PersonalAccessToken::issue($user->fresh(), 'client-test');

        return [$user->fresh(), $plainToken];
    }
}
