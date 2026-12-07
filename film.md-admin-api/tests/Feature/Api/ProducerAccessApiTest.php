<?php

namespace Tests\Feature\Api;

use App\Models\AdCampaign;
use App\Models\AdEventAggregate;
use App\Models\Content;
use App\Models\Offer;
use App\Models\Permission;
use App\Models\PersonalAccessToken;
use App\Models\Role;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProducerAccessApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $producer;

    protected Content $assignedContent;

    protected Content $foreignContent;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessControlSeeder::class,
            TaxonomySeeder::class,
            ContentSeeder::class,
        ]);
        if (! Schema::connection('analytics')->hasTable('video_daily_aggregates')) {
            Schema::connection('analytics')->create('video_daily_aggregates', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('content_id');
                $table->date('date');
                $table->string('country_code', 5)->nullable();
                $table->unsignedInteger('views')->default(0);
                $table->unsignedInteger('watch_time_seconds')->default(0);
                $table->decimal('bandwidth_gb', 12, 4)->default(0);
            });
        }

        $contents = Content::query()->orderBy('id')->take(2)->get();
        $this->assignedContent = $contents->firstOrFail();
        $this->foreignContent = $contents->skip(1)->firstOrFail();
        $producerRole = Role::query()->where('name', 'Titular')->firstOrFail();

        $this->producer = User::factory()->create([
            'email' => 'producer@example.com',
            'status' => 'active',
        ]);
        $this->producer->roles()->sync([$producerRole->id]);
        $this->producer->syncAssignedContentIds([$this->assignedContent->id]);
        [, $this->token] = PersonalAccessToken::issue($this->producer->fresh(), 'producer-test');
    }

    public function test_producer_can_only_list_and_open_assigned_content(): void
    {
        $headers = $this->authHeaders();

        $this->getJson('/api/v1/admin/content', $headers)
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $this->assignedContent->id);

        $this->getJson("/api/v1/admin/content/{$this->assignedContent->id}", $headers)
            ->assertOk()
            ->assertJsonPath('content.id', $this->assignedContent->id);

        $this->getJson("/api/v1/admin/content/{$this->foreignContent->id}", $headers)
            ->assertForbidden();
    }

    public function test_producer_analytics_only_contains_assigned_films(): void
    {
        DB::connection('analytics')->table('video_daily_aggregates')->insert([
            [
                'content_id' => $this->assignedContent->id,
                'date' => now()->toDateString(),
                'country_code' => 'MD',
                'views' => 7,
                'watch_time_seconds' => 700,
                'bandwidth_gb' => 0.7,
            ],
            [
                'content_id' => $this->foreignContent->id,
                'date' => now()->toDateString(),
                'country_code' => 'RO',
                'views' => 99,
                'watch_time_seconds' => 9900,
                'bandwidth_gb' => 9.9,
            ],
        ]);

        $this->getJson('/api/v1/admin/analytics?range=7days', $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('scope.is_content_scoped', true)
            ->assertJsonPath('stats.views_count', 7)
            ->assertJsonPath('content_performance.0.content_id', $this->assignedContent->id)
            ->assertJsonCount(1, 'content_performance')
            ->assertJsonCount(1, 'filters.options.contents');
    }

    public function test_producer_can_view_only_assigned_content_financials_without_global_billing_access(): void
    {
        $headers = $this->authHeaders();

        $this->getJson("/api/v1/admin/content/{$this->assignedContent->id}/financials", $headers)
            ->assertOk()
            ->assertJsonPath('content_id', $this->assignedContent->id);

        $this->getJson("/api/v1/admin/content/{$this->foreignContent->id}/financials", $headers)
            ->assertForbidden();

        $this->getJson('/api/v1/admin/financial-summary', $headers)->assertForbidden();
        $this->getJson('/api/v1/admin/payments/top-ups', $headers)->assertForbidden();
    }

    public function test_scoped_dashboard_does_not_expose_platform_wide_access_control_or_wallet_totals(): void
    {
        $this->getJson('/api/v1/admin/dashboard', $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('stats.users_total', 0)
            ->assertJsonPath('stats.admins_total', 0)
            ->assertJsonPath('stats.roles_total', 0)
            ->assertJsonPath('stats.pending_invitations', 0)
            ->assertJsonPath('stats.wallet_balance_total', 0)
            ->assertJsonPath('summary.catalog_titles_total', 1);
    }

    public function test_scoped_dashboard_shows_sales_but_not_who_bought(): void
    {
        $buyer = User::factory()->create(['name' => 'Cumpărător Secret', 'email' => 'buyer-secret@example.com']);
        $wallet = app(WalletService::class)->ensureWallet($buyer, false);
        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $buyer->id,
            'type' => WalletTransaction::TYPE_PURCHASE,
            'amount' => -150,
            'balance_after' => 850,
            'currency' => 'MDL',
            'description' => 'Purchase',
            'meta' => ['content_id' => $this->assignedContent->id, 'content_slug' => $this->assignedContent->slug],
            'processed_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/admin/dashboard', $this->authHeaders())
            ->assertOk()
            ->assertJsonCount(1, 'recent_sales')
            ->assertJsonPath('recent_sales.0.amount_absolute', 150)
            ->assertJsonPath('recent_sales.0.user', ['id' => null, 'name' => null, 'email' => null])
            ->assertJsonPath('recent_sales.0.balance_after', null)
            ->assertJsonPath('recent_transactions.0.user.email', null);

        $raw = $response->getContent();
        $this->assertStringNotContainsString('buyer-secret@example.com', $raw);
        $this->assertStringNotContainsString('Secret', $raw);
    }

    public function test_scoped_commerce_permissions_cannot_bypass_offer_content_scope(): void
    {
        $producerRole = Role::query()->where('name', 'Titular')->firstOrFail();
        $producerRole->permissions()->syncWithoutDetaching(
            Permission::query()
                ->whereIn('code', ['commerce.view', 'commerce.edit_offers'])
                ->pluck('id')
                ->all(),
        );

        $assignedOffersCount = Offer::query()
            ->where('content_id', $this->assignedContent->id)
            ->count();
        $foreignOffer = Offer::query()
            ->where('content_id', $this->foreignContent->id)
            ->firstOrFail();

        $this->getJson('/api/v1/admin/offers', $this->authHeaders())
            ->assertOk()
            ->assertJsonCount($assignedOffersCount, 'items');

        $this->patchJson("/api/v1/admin/offers/{$foreignOffer->id}", [
            'content_id' => $foreignOffer->content_id,
            'name' => $foreignOffer->name,
            'offer_type' => $foreignOffer->offer_type,
            'quality' => $foreignOffer->quality,
            'currency' => $foreignOffer->currency,
            'price_amount' => $foreignOffer->price_amount,
            'playback_url' => $foreignOffer->playback_url,
            'rental_days' => $foreignOffer->rental_days,
            'is_active' => $foreignOffer->is_active,
            'starts_at' => $foreignOffer->starts_at,
            'ends_at' => $foreignOffer->ends_at,
            'sort_order' => $foreignOffer->sort_order,
        ], $this->authHeaders())->assertForbidden();
    }

    public function test_advertising_views_and_drilldowns_are_limited_to_accessible_campaigns_and_content(): void
    {
        $assignedCampaign = $this->createCampaign('Assigned campaign');
        $assignedCampaign->targetingRules()->create([
            'content_id' => $this->assignedContent->id,
            'is_include_rule' => true,
        ]);
        $foreignCampaign = $this->createCampaign('Foreign campaign');
        $foreignCampaign->targetingRules()->create([
            'content_id' => $this->foreignContent->id,
            'is_include_rule' => true,
        ]);
        $globalCampaign = $this->createCampaign('Global campaign');

        $response = $this->getJson('/api/v1/admin/ad-campaigns', $this->authHeaders())
            ->assertOk()
            ->assertJsonCount(2, 'items');
        $visibleIds = collect($response->json('items'))->pluck('id')->all();

        $this->assertContains($assignedCampaign->id, $visibleIds);
        $this->assertContains($globalCampaign->id, $visibleIds);
        $this->assertNotContains($foreignCampaign->id, $visibleIds);

        $this->getJson("/api/v1/admin/ad-campaigns/{$foreignCampaign->id}/stats", $this->authHeaders())
            ->assertForbidden();
        $this->getJson("/api/v1/admin/ad-campaigns/{$foreignCampaign->id}/events", $this->authHeaders())
            ->assertForbidden();
    }

    public function test_campaign_stats_include_report_breakdowns_for_the_period(): void
    {
        $campaign = $this->createCampaign('Report campaign');
        $campaign->targetingRules()->create([
            'content_id' => $this->assignedContent->id,
            'is_include_rule' => true,
        ]);

        foreach (['impression' => 4, 'complete' => 3, 'click' => 1] as $event => $count) {
            AdEventAggregate::query()->create([
                'ad_campaign_id' => $campaign->id,
                'content_id' => $this->assignedContent->id,
                'date' => today()->subDays(2)->toDateString(),
                'event_type' => $event,
                'country_code' => 'MD',
                'platform' => 'web',
                'count' => $count,
            ]);
        }

        $response = $this->getJson("/api/v1/admin/ad-campaigns/{$campaign->id}/stats?days=7", $this->authHeaders())
            ->assertOk();

        $response->assertJsonPath('period.days', 7)
            ->assertJsonPath('period_totals.impressions', 4)
            ->assertJsonPath('period_totals.completion_rate', 75)
            ->assertJsonPath('platform_chart.0.platform', 'web')
            ->assertJsonPath('content_chart.0.content_id', $this->assignedContent->id)
            ->assertJsonPath('content_chart.0.clicks', 1);

        // Every day of the window is present, including the empty ones.
        $this->assertCount(8, $response->json('daily_chart'));
        $this->assertSame(4, collect($response->json('daily_chart'))->sum('impressions'));
    }

    public function test_invited_producer_receives_selected_content_when_accepting_invitation(): void
    {
        Mail::fake();
        $admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        $producerRole = Role::query()->where('name', 'Titular')->firstOrFail();
        [, $adminToken] = PersonalAccessToken::issue($admin, 'invite-producer-test');

        $inviteResponse = $this->postJson('/api/v1/admin/users/invite', [
            'email' => 'invited-producer@example.com',
            'name' => 'Invited Producer',
            'role_ids' => [$producerRole->id],
            'assigned_content_ids' => [$this->assignedContent->id],
            'expires_in_hours' => 24,
        ], [
            'Authorization' => 'Bearer '.$adminToken,
        ])->assertCreated()
            ->assertJsonPath('invitation.assigned_content_ids.0', $this->assignedContent->id);

        parse_str((string) parse_url((string) $inviteResponse->json('accept_url'), PHP_URL_QUERY), $query);
        $invitationToken = (string) ($query['token'] ?? '');
        $this->assertNotSame('', $invitationToken);

        $acceptResponse = $this->postJson("/api/v1/invites/{$invitationToken}/accept", [
            'name' => 'Invited Producer',
            'password' => 'producer-password',
            'password_confirmation' => 'producer-password',
            'preferred_locale' => 'ro',
        ])->assertOk()
            ->assertJsonPath('user.content_scope_assigned', true)
            ->assertJsonPath('user.assigned_content_ids.0', $this->assignedContent->id);

        $this->getJson('/api/v1/admin/content', [
            'Authorization' => 'Bearer '.$acceptResponse->json('token'),
        ])->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $this->assignedContent->id);
    }

    public function test_suspended_user_cannot_continue_using_an_existing_token(): void
    {
        $this->producer->forceFill(['status' => 'suspended'])->save();

        $this->getJson('/api/v1/auth/me', $this->authHeaders())
            ->assertForbidden()
            ->assertJsonPath('message', 'This account is not active.');
    }

    /**
     * @return array<string, string>
     */
    protected function authHeaders(): array
    {
        return ['Authorization' => 'Bearer '.$this->token];
    }

    protected function createCampaign(string $name): AdCampaign
    {
        return AdCampaign::query()->create([
            'name' => $name,
            'placement' => AdCampaign::PLACEMENT_PRE_ROLL,
            'status' => AdCampaign::STATUS_ACTIVE,
            'bid_amount' => 1,
            'is_active' => true,
        ]);
    }
}
