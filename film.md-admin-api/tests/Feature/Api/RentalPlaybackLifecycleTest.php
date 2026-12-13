<?php

namespace Tests\Feature\Api;

use App\Jobs\ProcessVideoAnalyticsEvent;
use App\Jobs\SendRentalActivationReminder;
use App\Mail\RentalActivationReminder;
use App\Models\Content;
use App\Models\ContentEntitlement;
use App\Models\Offer;
use App\Models\PersonalAccessToken;
use App\Models\PlaybackSession;
use App\Models\Role;
use App\Models\User;
use App\Models\WatchProgress;
use App\Services\AccountProfileService;
use App\Services\WalletService;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RentalPlaybackLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    private array $headers;

    private Offer $offer;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([ProcessVideoAnalyticsEvent::class]);
        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);
        $this->travelTo(now()->startOfSecond());
        [$this->viewer, $this->headers] = $this->viewer('rental@example.test');
        $this->offer = Offer::query()->where('name', '2 days HD')->whereHas('content', fn ($q) => $q->where('slug', 'teambuilding'))->firstOrFail();
        $this->offer->forceFill(['rental_hours' => 48, 'rental_days' => null])->save();
    }

    private function viewer(string $email): array
    {
        $user = User::factory()->create(['email' => $email, 'status' => 'active', 'email_verified_at' => now()]);
        $user->roles()->sync([Role::query()->where('name', 'Client')->value('id')]);
        app(WalletService::class)->ensureWallet($user)->forceFill(['balance_amount' => 500])->save();
        [, $token] = PersonalAccessToken::issue($user, 'rental-test');
        PersonalAccessToken::query()->where('user_id', $user->id)->update(['expires_at' => now()->addDays(90)]);

        return [$user, ['Authorization' => 'Bearer '.$token]];
    }

    private function buy(): ContentEntitlement
    {
        $this->postJson('/api/v1/storefront/offers/'.$this->offer->id.'/purchase', [], $this->headers)->assertOk();

        return ContentEntitlement::query()->where('user_id', $this->viewer->id)->latest('id')->firstOrFail();
    }

    private function prepare(): string
    {
        return $this->getJson('/api/v1/storefront/content/teambuilding/playback', $this->headers)->assertOk()->json('playback.session_token');
    }

    private function event(string $token, string $event = 'play', array $extra = [], ?array $headers = null)
    {
        return $this->postJson('/api/v1/storefront/tracking/watch-progress', [
            'session_token' => $token, 'content_id' => $this->offer->content_id,
            'event_type' => $event, ...$extra,
        ], $headers ?? $this->headers);
    }

    public function test_rental_starts_on_play_only_and_expiry_is_enforced_on_existing_sessions(): void
    {
        $rental = $this->buy();
        $this->assertNull($rental->expires_at);
        $this->assertNull($rental->starts_at);
        $this->assertSame(now()->addDays(30)->toIso8601String(), $rental->activation_deadline_at->toIso8601String());
        $token = $this->prepare();
        $this->event($token, 'stop')->assertOk();
        $this->assertNull($rental->fresh()->activated_at);
        $this->assertDatabaseCount('watch_progress', 0);
        $this->travel(29)->days();
        $this->event($token)->assertOk();
        $expiry = now()->addHours(48)->toIso8601String();
        $this->assertSame($expiry, $rental->fresh()->expires_at->toIso8601String());
        $this->event($token, 'pause')->assertOk();
        $this->travel(1)->hour();
        $this->event($token)->assertOk();
        $this->assertSame($expiry, $rental->fresh()->expires_at->toIso8601String());
        $this->travel(47)->hours();
        $this->event($token, 'heartbeat')->assertForbidden()->assertJsonPath('code', 'access_expired');
        $this->getJson('/api/v1/storefront/content/teambuilding/playback', $this->headers)->assertForbidden();
    }

    public function test_thirty_day_deadline_cannot_be_bypassed_by_preparing_early(): void
    {
        $rental = $this->buy();
        $token = $this->prepare();
        $this->travel(30)->days();
        $this->event($token)->assertForbidden();
        $this->assertNull($rental->fresh()->activated_at);
        $this->assertFalse($rental->fresh()->isActive());
    }

    public function test_purchased_duration_is_a_snapshot_and_duplicate_purchase_is_idempotent(): void
    {
        $rental = $this->buy();
        $this->offer->update(['rental_hours' => 168]);
        $this->postJson('/api/v1/storefront/offers/'.$this->offer->id.'/purchase', [], $this->headers)->assertOk()->assertJsonPath('already_owned', true);
        $this->assertDatabaseCount('content_entitlements', 1);
        $this->event($this->prepare())->assertOk();
        $this->assertSame(now()->addHours(48)->toIso8601String(), $rental->fresh()->expires_at->toIso8601String());
    }

    public function test_one_playback_per_account_and_pause_stop_or_stale_lease_allow_handoff(): void
    {
        $this->buy();
        $a = $this->prepare();
        $b = $this->prepare();
        $this->event($a)->assertOk();
        $this->event($b)->assertStatus(409)->assertJsonPath('code', 'concurrent_playback');
        $this->event($a, 'pause')->assertOk();
        $this->event($b)->assertOk();
        $this->event($a, 'heartbeat')->assertStatus(409);
        $this->travel(91)->seconds();
        $this->event($a)->assertOk();
        $this->event($a, 'stop')->assertOk();
        $this->event($b)->assertOk();
    }

    public function test_progress_and_heartbeat_require_session_ownership_and_matching_content(): void
    {
        $this->buy();
        $token = $this->prepare();
        [, $other] = $this->viewer('other@example.test');
        $this->event($token, headers: $other)->assertNotFound();
        $this->postJson('/api/v1/storefront/tracking/heartbeat', ['session_token' => $token, 'position_seconds' => 1], $other)->assertNotFound();
        $this->event($token, extra: ['content_id' => 99999])->assertUnprocessable();
        $this->event($token, extra: ['content_format_id' => 99999])->assertUnprocessable();
    }

    public function test_stream_limit_applies_across_different_titles_and_profiles(): void
    {
        $this->buy();
        $this->event($this->prepare())->assertOk();
        $otherContent = Content::query()->where('slug', 'carbon')->firstOrFail();
        $otherContent->update(['is_free' => true]);
        $profile = app(AccountProfileService::class)->create($this->viewer, ['name' => 'Alt profil', 'avatar_label' => 'A']);
        $second = $this->getJson('/api/v1/storefront/content/carbon/playback?account_profile_id='.$profile->id, $this->headers)->assertOk()->json('playback.session_token');
        $this->postJson('/api/v1/storefront/tracking/watch-progress', [
            'session_token' => $second, 'content_id' => $otherContent->id, 'event_type' => 'play',
        ], $this->headers)->assertStatus(409);
    }

    public function test_expired_stream_releases_the_account_before_its_heartbeat_lease_runs_out(): void
    {
        $rental = $this->buy();
        $this->event($this->prepare())->assertOk();
        $rental->refresh()->update(['expires_at' => now()->addSeconds(10)]);
        $content = Content::query()->where('slug', 'carbon')->firstOrFail();
        $content->update(['is_free' => true]);
        $token = $this->getJson('/api/v1/storefront/content/carbon/playback', $this->headers)->assertOk()->json('playback.session_token');
        $this->travel(11)->seconds();
        $this->postJson('/api/v1/storefront/tracking/watch-progress', [
            'session_token' => $token, 'content_id' => $content->id, 'event_type' => 'play',
        ], $this->headers)->assertOk();
    }

    public function test_admin_stats_distinguish_sales_activations_and_replays(): void
    {
        $migration = require database_path('migrations/2026_04_27_120000_create_bunny_stats_tables.php');
        if (! Schema::connection('analytics')->hasTable('bunny_stream_stats_daily')) {
            $migration->up();
        }
        $this->buy();
        $session = $this->prepare();
        $this->event($session)->assertOk();
        $this->event($session, 'complete')->assertOk();
        $this->event($session)->assertOk();
        $admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        [, $token] = PersonalAccessToken::issue($admin);
        $this->getJson('/api/v1/admin/playback/sessions', ['Authorization' => 'Bearer '.$token])
            ->assertOk()->assertJsonPath('stats.purchases', 1)->assertJsonPath('stats.activations', 1)
            ->assertJsonPath('stats.repeat_viewings', 1)->assertJsonPath('stats.active_streams', 1);
    }

    public function test_resume_cross_device_and_replay_do_not_extend_rental(): void
    {
        $rental = $this->buy();
        $a = $this->prepare();
        $this->event($a, extra: ['position_seconds' => 315, 'watch_time_seconds' => 20])->assertOk();
        $this->event($a, 'stop', ['position_seconds' => 315])->assertOk();
        $b = $this->getJson('/api/v1/storefront/content/teambuilding/playback', $this->headers)->assertOk()->assertJsonPath('continue_watching.position_seconds', 315)->json('playback.session_token');
        $expiry = $rental->fresh()->expires_at;
        $this->event($b)->assertOk();
        $this->event($b, 'complete', ['position_seconds' => 600])->assertOk();
        $this->event($b)->assertOk();
        $this->assertSame(2, PlaybackSession::query()->where('session_token', $b)->value('play_count'));
        $this->assertTrue($expiry->equalTo($rental->fresh()->expires_at));
        $this->assertSame(1, WatchProgress::query()->where('user_id', $this->viewer->id)->count());
    }

    public function test_full_hd_cannot_request_four_k_or_reuse_a_known_four_k_asset(): void
    {
        $this->offer->update(['quality' => 'Full HD']);
        $content = $this->offer->content;
        $content->formats()->delete();
        $hd = $content->formats()->create(['bunny_library_id' => 'qa', 'bunny_video_id' => 'qa-hd', 'quality' => 'Full HD', 'format_type' => 'main', 'is_active' => true, 'stream_url' => 'https://media.test/fullhd.m3u8']);
        $uhd = $content->formats()->create(['bunny_library_id' => 'qa', 'bunny_video_id' => 'qa-4k', 'quality' => '4K', 'format_type' => 'main', 'is_active' => true, 'stream_url' => 'https://media.test/4k.m3u8']);
        $this->buy();
        $this->getJson('/api/v1/storefront/content/teambuilding/playback?quality=4K', $this->headers)->assertForbidden();
        $this->getJson('/api/v1/storefront/content/teambuilding/playback?content_format_id='.$uhd->id, $this->headers)->assertOk()->assertJsonPath('playback.content_format_id', $hd->id)->assertJsonPath('playback.quality', 'Full HD');
        $hd->update(['stream_url' => $uhd->stream_url]);
        $this->getJson('/api/v1/storefront/content/teambuilding/playback', $this->headers)->assertForbidden()->assertJsonPath('code', 'quality_source_misconfigured');
    }

    public function test_revoked_sessions_cannot_be_resurrected_and_legacy_expiry_is_preserved(): void
    {
        $rental = $this->buy();
        $rental->update(['activation_deadline_at' => null, 'rental_duration_seconds' => null, 'starts_at' => now(), 'expires_at' => now()->addHour()]);
        $token = $this->prepare();
        $this->event($token)->assertOk();
        $this->assertNull($rental->fresh()->activated_at);
        PlaybackSession::query()->where('session_token', $token)->update(['status' => PlaybackSession::STATUS_REVOKED]);
        $this->event($token, 'heartbeat')->assertForbidden()->assertJsonPath('code', 'playback_revoked');
    }

    public function test_unstarted_rental_reminder_is_sent_once_and_rechecks_activation(): void
    {
        Mail::fake();
        $rental = $this->buy();
        $this->travel(28)->days();
        $job = new SendRentalActivationReminder($rental->id);
        $job->handle();
        $job->handle();
        Mail::assertSent(RentalActivationReminder::class, 1);
        $this->assertNotNull($rental->fresh()->activation_reminder_sent_at);
        $rental->update(['activation_reminder_sent_at' => null]);
        $this->event($this->prepare())->assertOk();
        $job->handle();
        Mail::assertSent(RentalActivationReminder::class, 1);
    }
}
