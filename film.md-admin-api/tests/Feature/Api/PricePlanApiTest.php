<?php

namespace Tests\Feature\Api;

use App\Models\Content;
use App\Models\Offer;
use App\Models\PersonalAccessToken;
use App\Models\PricePlan;
use App\Models\Role;
use App\Models\User;
use App\Services\PricePlanService;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PricePlanApiTest extends TestCase
{
    use RefreshDatabase;

    protected array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);

        $admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        [, $token] = PersonalAccessToken::issue($admin, 'test-admin');
        $this->headers = ['Authorization' => 'Bearer '.$token];
    }

    protected function standardPlanPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Standard',
            'currency' => 'MDL',
            'items' => [
                ['offer_type' => 'rental', 'quality' => 'HD', 'price_amount' => 39, 'rental_days' => 2],
                ['offer_type' => 'rental', 'quality' => 'Full HD', 'price_amount' => 49, 'rental_days' => 2],
                ['offer_type' => 'lifetime', 'quality' => '4K', 'price_amount' => 129],
            ],
        ], $overrides);
    }

    protected function createPlan(array $overrides = []): PricePlan
    {
        $id = $this->postJson('/api/v1/admin/price-plans', $this->standardPlanPayload($overrides), $this->headers)
            ->assertCreated()
            ->json('plan.id');

        return PricePlan::query()->findOrFail($id);
    }

    public function test_admin_can_create_and_list_price_plans(): void
    {
        $this->createPlan();

        $this->getJson('/api/v1/admin/price-plans', $this->headers)
            ->assertOk()
            ->assertJsonPath('items.0.name', 'Standard')
            ->assertJsonPath('items.0.offers_count', 0)
            ->assertJsonCount(3, 'items.0.items');
    }

    public function test_plan_rejects_duplicate_rows_and_rentals_without_days(): void
    {
        $this->postJson('/api/v1/admin/price-plans', [
            'name' => 'Broken',
            'items' => [
                ['offer_type' => 'rental', 'quality' => 'HD', 'price_amount' => 39, 'rental_days' => 2],
                ['offer_type' => 'rental', 'quality' => 'HD', 'price_amount' => 45, 'rental_days' => 3],
                ['offer_type' => 'rental', 'quality' => '4K', 'price_amount' => 45],
            ],
        ], $this->headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.1.quality', 'items.2.rental_days']);
    }

    protected function addBunnyFormat(Content $content, string $quality): void
    {
        $content->formats()->create([
            'quality' => $quality,
            'format_type' => 'main',
            'bunny_library_id' => '123',
            'bunny_video_id' => $content->slug.'-'.$quality,
            'is_active' => true,
        ]);
    }

    public function test_applying_a_plan_links_it_and_creates_its_own_offers_for_playable_qualities(): void
    {
        $plan = $this->createPlan();
        $teambuilding = Content::query()->where('slug', 'teambuilding')->firstOrFail();
        $carbon = Content::query()->where('slug', 'carbon')->firstOrFail();
        $manualBefore = Offer::query()->whereIn('content_id', [$teambuilding->id, $carbon->id])->get()->keyBy('id');

        $response = $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", [
            'content_ids' => [$teambuilding->id, $carbon->id],
        ], $this->headers)->assertOk();
        $results = collect($response->json('results'))->keyBy('content_id');

        $this->assertDatabaseHas('content_price_plan', ['content_id' => $teambuilding->id, 'price_plan_id' => $plan->id]);
        $this->assertDatabaseHas('content_price_plan', ['content_id' => $carbon->id, 'price_plan_id' => $plan->id]);

        // Teambuilding plays all three qualities → three new plan offers.
        $this->assertSame(3, $results[$teambuilding->id]['created']);
        $this->assertDatabaseHas('offers', ['content_id' => $teambuilding->id, 'quality' => 'HD', 'offer_type' => 'rental', 'price_amount' => 39, 'price_plan_id' => $plan->id, 'is_active' => true]);

        // Carbon plays HD and Full HD from the URL on its manual offers; no 4K source → that row is skipped.
        $this->assertSame(2, $results[$carbon->id]['created']);
        $this->assertCount(1, $results[$carbon->id]['skipped_qualities']);
        $this->assertDatabaseHas('offers', ['content_id' => $carbon->id, 'quality' => 'Full HD', 'price_plan_id' => $plan->id, 'playback_url' => 'https://storage.filmoteca.md/playback/carbon-fullhd.mp4']);
        $this->assertDatabaseMissing('offers', ['content_id' => $carbon->id, 'quality' => '4K', 'price_plan_id' => $plan->id]);

        // Manual offers keep their price and are hidden, not adopted.
        foreach ($manualBefore as $offer) {
            $fresh = $offer->fresh();
            $this->assertNull($fresh->price_plan_id);
            $this->assertSame($offer->price_amount, $fresh->price_amount);
            $this->assertTrue($fresh->is_hidden_by_plan);
            $this->assertFalse($fresh->isCurrentlyAvailable());
        }

        // Storefront shows only the plan's prices.
        $offers = collect($this->getJson('/api/v1/public/content/teambuilding')->assertOk()->json('offers'));
        $this->assertEqualsCanonicalizing([39, 49, 129], $offers->pluck('price_amount')->map(fn ($p) => (float) $p)->all());

        // Applying twice changes nothing.
        $again = $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", ['content_ids' => [$teambuilding->id]], $this->headers)->assertOk();
        $this->assertSame(0, $again->json('results.0.created'));
        $this->assertSame(3, Offer::query()->where('content_id', $teambuilding->id)->where('price_plan_id', $plan->id)->count());
    }

    public function test_changing_the_plan_price_updates_every_linked_title(): void
    {
        $plan = $this->createPlan();
        $ids = Content::query()->whereIn('slug', ['teambuilding', 'carbon'])->pluck('id')->all();
        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", ['content_ids' => $ids], $this->headers)->assertOk();

        $payload = $this->standardPlanPayload([
            'items' => [
                ['offer_type' => 'rental', 'quality' => 'HD', 'price_amount' => 45, 'rental_days' => 3],
                ['offer_type' => 'rental', 'quality' => 'Full HD', 'price_amount' => 49, 'rental_days' => 2],
                // 4K lifetime row removed → that offer is switched off.
            ],
        ]);

        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/preview", $payload, $this->headers)
            ->assertOk()
            ->assertJsonCount(2, 'updated')
            ->assertJsonCount(1, 'detached')
            ->assertJsonPath('unchanged_count', 2);

        $this->patchJson("/api/v1/admin/price-plans/{$plan->id}", $payload, $this->headers)
            ->assertOk()
            ->assertJsonPath('result.updated_offers', 2)
            ->assertJsonPath('result.detached_offers', 1)
            ->assertJsonPath('result.affected_contents', 2);

        foreach ($ids as $contentId) {
            $this->assertDatabaseHas('offers', [
                'content_id' => $contentId, 'quality' => 'HD', 'offer_type' => 'rental',
                'price_amount' => 45, 'rental_days' => 3, 'price_plan_id' => $plan->id, 'name' => '3 days HD',
            ]);
        }
        $this->assertDatabaseHas('offers', ['quality' => '4K', 'offer_type' => 'lifetime', 'price_plan_id' => $plan->id, 'is_active' => false]);

        $this->getJson('/api/v1/public/content/teambuilding')
            ->assertOk()
            ->assertJsonFragment(['quality' => 'HD', 'price_amount' => 45]);
    }

    public function test_a_plan_rental_can_last_hours(): void
    {
        $plan = $this->createPlan([
            'items' => [
                ['offer_type' => 'rental', 'quality' => 'HD', 'price_amount' => 3.99, 'rental_hours' => 12],
                ['offer_type' => 'rental', 'quality' => 'Full HD', 'price_amount' => 49, 'rental_days' => 2],
            ],
        ]);
        $this->assertSame(12, $plan->items[0]['rental_hours']);
        $this->assertNull($plan->items[0]['rental_days']);

        $teambuilding = Content::query()->where('slug', 'teambuilding')->firstOrFail();
        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", ['content_ids' => [$teambuilding->id]], $this->headers)->assertOk();

        $offer = Offer::query()->where('content_id', $teambuilding->id)->where('price_plan_id', $plan->id)->where('quality', 'HD')->firstOrFail();
        $this->assertSame(12, $offer->rental_hours);
        $this->assertNull($offer->rental_days);
        $this->assertSame('12 hours HD', $offer->name);

        $this->getJson('/api/v1/public/content/teambuilding')
            ->assertOk()
            ->assertJsonFragment(['quality' => 'HD', 'rental_hours' => 12, 'rental_days' => null, 'access_label' => '12 hours']);

        // Switching the row back to days updates the title's offer and its auto name.
        $this->patchJson("/api/v1/admin/price-plans/{$plan->id}", $this->standardPlanPayload([
            'items' => [['offer_type' => 'rental', 'quality' => 'HD', 'price_amount' => 3.99, 'rental_days' => 1]],
        ]), $this->headers)->assertOk()->assertJsonPath('result.updated_offers', 1);
        $offer->refresh();
        $this->assertSame([1, null, '1 days HD'], [$offer->rental_days, $offer->rental_hours, $offer->name]);
    }

    public function test_plan_rental_needs_days_or_hours_within_limits(): void
    {
        $this->postJson('/api/v1/admin/price-plans', $this->standardPlanPayload([
            'items' => [['offer_type' => 'rental', 'quality' => 'HD', 'price_amount' => 3, 'rental_hours' => 721]],
        ]), $this->headers)->assertUnprocessable()->assertJsonValidationErrors(['items.0.rental_hours']);
    }

    public function test_a_title_can_have_several_plans_and_the_first_wins_a_clash(): void
    {
        $basic = $this->createPlan(['name' => 'Basic', 'items' => [
            ['offer_type' => 'rental', 'quality' => 'HD', 'price_amount' => 39, 'rental_days' => 2],
        ]]);
        $premium = $this->createPlan(['name' => 'Premium', 'items' => [
            ['offer_type' => 'rental', 'quality' => 'HD', 'price_amount' => 59, 'rental_days' => 2],
            ['offer_type' => 'lifetime', 'quality' => '4K', 'price_amount' => 199],
        ]]);
        $teambuilding = Content::query()->where('slug', 'teambuilding')->firstOrFail();

        $this->putJson("/api/v1/admin/contents/{$teambuilding->id}/price-plans", [
            'price_plan_ids' => [$basic->id, $premium->id],
        ], $this->headers)
            ->assertOk()
            ->assertJsonPath('price_plan_ids', [$basic->id, $premium->id])
            ->assertJsonCount(1, 'result.conflicts');

        $live = Offer::query()->where('content_id', $teambuilding->id)->whereNotNull('price_plan_id')->where('is_active', true)->get();
        $this->assertEqualsCanonicalizing([39.0, 199.0], $live->pluck('price_amount')->all());
        $this->assertSame([$basic->id, $premium->id], $teambuilding->pricePlans()->pluck('price_plans.id')->all());
    }

    public function test_unlinking_the_last_plan_brings_manual_offers_back(): void
    {
        $plan = $this->createPlan();
        $teambuilding = Content::query()->where('slug', 'teambuilding')->firstOrFail();
        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", ['content_ids' => [$teambuilding->id]], $this->headers)->assertOk();

        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/detach", ['content_ids' => [$teambuilding->id]], $this->headers)
            ->assertOk()
            ->assertJsonPath('plan.contents_count', 0)
            ->assertJsonPath('results.0.deactivated', 3);

        $this->assertDatabaseMissing('content_price_plan', ['content_id' => $teambuilding->id]);
        $this->assertSame(0, Offer::query()->where('content_id', $teambuilding->id)->where('is_hidden_by_plan', true)->count());
        $this->getJson('/api/v1/public/content/teambuilding')
            ->assertOk()
            ->assertJsonFragment(['quality' => 'HD', 'price_amount' => 3.99]);

        // Linking again re-uses the same plan offers instead of creating new ones.
        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", ['content_ids' => [$teambuilding->id]], $this->headers)
            ->assertOk()
            ->assertJsonPath('results.0.created', 0)
            ->assertJsonPath('results.0.linked', 3);
    }

    public function test_a_new_bunny_format_gets_its_plan_offer_when_the_title_is_saved(): void
    {
        $plan = $this->createPlan();
        $carbon = Content::query()->where('slug', 'carbon')->firstOrFail();
        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", ['content_ids' => [$carbon->id]], $this->headers)->assertOk();
        $this->assertDatabaseMissing('offers', ['content_id' => $carbon->id, 'quality' => '4K', 'price_plan_id' => $plan->id]);

        $this->addBunnyFormat($carbon, '4K');
        app(PricePlanService::class)->syncContent($carbon);

        $this->assertDatabaseHas('offers', ['content_id' => $carbon->id, 'quality' => '4K', 'offer_type' => 'lifetime', 'price_amount' => 129, 'price_plan_id' => $plan->id, 'is_active' => true]);
    }

    public function test_plan_offers_cannot_be_edited_by_hand_and_new_manual_offers_are_hidden(): void
    {
        $plan = $this->createPlan();
        $teambuilding = Content::query()->where('slug', 'teambuilding')->firstOrFail();
        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", ['content_ids' => [$teambuilding->id]], $this->headers)->assertOk();
        $planOffer = Offer::query()->where('content_id', $teambuilding->id)->where('price_plan_id', $plan->id)->where('quality', 'HD')->firstOrFail();

        $this->patchJson("/api/v1/admin/offers/{$planOffer->id}", [
            'content_id' => $teambuilding->id, 'offer_type' => 'rental', 'quality' => 'HD', 'price_amount' => 1, 'rental_days' => 2,
        ], $this->headers)->assertUnprocessable()->assertJsonValidationErrors(['price_plan_id']);
        $this->deleteJson("/api/v1/admin/offers/{$planOffer->id}", [], $this->headers)->assertUnprocessable();

        // Same type/quality/duration as a plan offer is fine for a manual one — it's hidden anyway.
        $created = $this->postJson('/api/v1/admin/offers', [
            'content_id' => $teambuilding->id, 'offer_type' => 'rental', 'quality' => 'HD', 'price_amount' => 7, 'rental_days' => 5,
            'playback_url' => 'https://storage.filmoteca.md/playback/teambuilding-hd.mp4',
        ], $this->headers)->assertCreated();
        $this->assertTrue(Offer::query()->findOrFail($created->json('offer.id'))->is_hidden_by_plan);
    }

    public function test_deleting_a_plan_switches_its_offers_off_and_brings_manual_ones_back(): void
    {
        $plan = $this->createPlan();
        $teambuilding = Content::query()->where('slug', 'teambuilding')->firstOrFail();
        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", ['content_ids' => [$teambuilding->id]], $this->headers)->assertOk();

        $this->deleteJson("/api/v1/admin/price-plans/{$plan->id}", [], $this->headers)->assertNoContent();

        $this->assertDatabaseMissing('price_plans', ['id' => $plan->id]);
        $this->assertDatabaseHas('offers', ['content_id' => $teambuilding->id, 'quality' => 'HD', 'price_amount' => 39, 'price_plan_id' => null, 'is_active' => false]);
        $this->assertSame(0, Offer::query()->where('content_id', $teambuilding->id)->where('is_hidden_by_plan', true)->count());
    }

    public function test_admin_offer_list_does_not_show_plan_offers(): void
    {
        $plan = $this->createPlan();
        $teambuilding = Content::query()->where('slug', 'teambuilding')->firstOrFail();
        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", ['content_ids' => [$teambuilding->id]], $this->headers)->assertOk();

        $items = collect($this->getJson('/api/v1/admin/offers', $this->headers)->assertOk()->json('items'));

        $this->assertTrue($items->every(fn (array $offer): bool => $offer['price_plan_id'] === null));
        $this->assertSame('hidden_by_plan', $items->firstWhere('content_id', $teambuilding->id)['availability_status']);
    }

    public function test_storefront_shows_the_public_plan_name_and_colour_not_the_internal_one(): void
    {
        $plan = $this->createPlan(['name' => 'Plus Moldova', 'display_name' => 'Plus', 'color' => '#ff8800']);
        $teambuilding = Content::query()->where('slug', 'teambuilding')->firstOrFail();
        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", ['content_ids' => [$teambuilding->id]], $this->headers)->assertOk();

        $response = $this->getJson('/api/v1/public/content/teambuilding')->assertOk();
        $this->assertSame(['name' => 'Plus', 'color' => '#FF8800'], $response->json('offers.0.plan'));
        $this->assertStringNotContainsString('Plus Moldova', $response->getContent());

        $this->getJson('/api/v1/admin/price-plans', $this->headers)
            ->assertJsonPath('items.0.name', 'Plus Moldova')
            ->assertJsonPath('items.0.display_name', 'Plus');

        // Recolouring alone reaches the storefront.
        $this->patchJson("/api/v1/admin/price-plans/{$plan->id}", $this->standardPlanPayload(['name' => 'Plus Moldova', 'display_name' => 'Plus', 'color' => '#00aa55']), $this->headers)->assertOk();
        $this->getJson('/api/v1/public/content/teambuilding')->assertJsonPath('offers.0.plan.color', '#00AA55');

        $this->postJson('/api/v1/admin/price-plans', $this->standardPlanPayload(['color' => 'red']), $this->headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['color']);
    }

    public function test_manual_offers_on_a_title_with_a_plan_do_not_need_a_video(): void
    {
        $plan = $this->createPlan();
        $carbon = Content::query()->where('slug', 'carbon')->firstOrFail();
        $payload = ['content_id' => $carbon->id, 'offer_type' => 'lifetime', 'quality' => '4K', 'price_amount' => 99];

        // No 4K video and no plan: refused.
        $this->postJson('/api/v1/admin/offers', $payload, $this->headers)->assertUnprocessable();

        $this->postJson("/api/v1/admin/price-plans/{$plan->id}/apply", ['content_ids' => [$carbon->id]], $this->headers)->assertOk();
        $created = $this->postJson('/api/v1/admin/offers', $payload, $this->headers)->assertCreated();
        $this->assertTrue(Offer::query()->findOrFail($created->json('offer.id'))->is_hidden_by_plan);
    }

    public function test_scoped_producer_cannot_edit_plans(): void
    {
        $plan = $this->createPlan();
        $producer = User::factory()->create(['email' => 'producer-plans@example.com']);
        $producer->roles()->sync([Role::query()->where('name', 'Producer')->firstOrFail()->id]);
        $producer->syncAssignedContentIds([Content::query()->where('slug', 'carbon')->value('id')]);
        [, $token] = PersonalAccessToken::issue($producer->fresh(), 'producer');

        $this->patchJson("/api/v1/admin/price-plans/{$plan->id}", $this->standardPlanPayload(), ['Authorization' => 'Bearer '.$token])
            ->assertForbidden();
    }
}
