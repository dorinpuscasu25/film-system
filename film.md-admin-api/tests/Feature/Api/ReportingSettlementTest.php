<?php

namespace Tests\Feature\Api;

use App\Mail\HolderMonthlyReportMail;
use App\Mail\ReportingPayoutsDueMail;
use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\ContentEntitlement;
use App\Models\CreatorContractVersion;
use App\Models\CreatorFiscalProfile;
use App\Models\HolderPayout;
use App\Models\Offer;
use App\Models\PersonalAccessToken;
use App\Models\ReportingAdjustment;
use App\Models\ReportingSale;
use App\Models\User;
use App\Services\Reporting\HolderSettlementService;
use App\Services\RightsReportingService;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Balances, the payout threshold, closed months and regularisations (spec §11 TEST 5, §14.5, §16.15). */
class ReportingSettlementTest extends TestCase
{
    use RefreshDatabase;

    private Content $content;

    private Offer $offer;

    private ContentCreator $holder;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);
        $this->admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        $this->content = Content::query()->where('status', Content::STATUS_PUBLISHED)->firstOrFail();
        $this->offer = Offer::query()->where('content_id', $this->content->id)->firstOrFail();
        $this->holder = ContentCreator::query()->create(['name' => 'Nord Film SRL', 'is_active' => true]);
        CreatorContractVersion::query()->create([
            'content_creator_id' => $this->holder->id, 'content_id' => $this->content->id, 'share_percent' => 50,
            'territories' => null, 'effective_from' => '2020-01-01', 'status' => 'active',
        ]);
        CreatorFiscalProfile::query()->create([
            'content_creator_id' => $this->holder->id, 'person_type' => 'PJ', 'tax_residency' => 'MD', 'vat_status' => 'non_payer',
            'vat_rate' => 0, 'withholding_enabled' => false, 'withholding_rate' => 0, 'payment_currency' => 'MDL',
            'effective_from' => '2020-01-01', 'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_amounts_below_the_threshold_carry_over_until_they_reach_it(): void
    {
        // TEST 5: 850 accumulated → 0 to pay, 850 carried; +200 next month → 1.050 to pay.
        $this->sale('2026-09-10', 2040);   // RM, non payer, 50%: BR 1700 → ST 850
        $this->sale('2026-10-10', 480);    // BR 400 → ST 200
        Carbon::setTestNow('2026-11-05 10:00:00');
        $settlements = app(HolderSettlementService::class);

        $september = $settlements->statement($this->holder, '2026-09');
        $this->assertSame(850.0, $september['current_net']);
        $this->assertSame(0.0, $september['available']);
        $this->assertSame(850.0, $september['carried_over']);
        $this->assertTrue($september['below_minimum']);

        $october = $settlements->statement($this->holder, '2026-10');
        $this->assertSame(850.0, $october['previous_balance']);
        $this->assertSame(200.0, $october['current_net']);
        $this->assertSame(1050.0, $october['available']);
        // Nothing paid yet: the whole balance is still carried; 0 once the 1.050 is paid.
        $this->assertSame(1050.0, $october['remaining_to_pay']);
        $this->assertSame(1050.0, $october['carried_over']);
        $this->assertSame(0.0, $october['carried_over_after_payment']);

        // The payout is made by the 20th of the next month: the carried balance follows the money actually paid.
        HolderPayout::query()->create(['content_creator_id' => $this->holder->id, 'month' => '2026-10', 'amount' => 1050, 'paid_at' => '2026-11-18']);
        Carbon::setTestNow('2026-11-19 10:00:00');
        $october = $settlements->statement($this->holder, '2026-10');
        $this->assertSame(1050.0, $october['paid_for_month']);
        $this->assertSame(0.0, $october['remaining_to_pay']);
        $this->assertSame(0.0, $october['carried_over']);
    }

    public function test_a_payout_reduces_the_balance_and_the_threshold_can_be_set_per_titular(): void
    {
        $this->sale('2026-09-10', 2400); // ST 1000
        Carbon::setTestNow('2026-11-05 10:00:00');
        HolderPayout::query()->create(['content_creator_id' => $this->holder->id, 'month' => '2026-09', 'amount' => 1000, 'paid_at' => '2026-10-20']);
        $this->sale('2026-10-12', 1200); // ST 500

        $october = app(HolderSettlementService::class)->statement($this->holder, '2026-10');
        $this->assertSame(1000.0, $october['previous_balance']);
        $this->assertSame(1000.0, $october['paid_in_month']);
        $this->assertSame(500.0, $october['total']);
        $this->assertSame(0.0, $october['available']);

        CreatorFiscalProfile::query()->update(['min_payout_amount' => 300]);
        $this->assertSame(500.0, app(HolderSettlementService::class)->statement($this->holder, '2026-10')['available']);
    }

    public function test_a_closed_month_is_frozen_and_a_later_return_is_a_regularisation(): void
    {
        $sale = $this->sale('2026-10-10', 120); // ST 50
        Carbon::setTestNow('2026-11-05 10:00:00');
        $this->postJson('/api/v1/admin/reporting/periods/2026-10/close', [], $this->auth())->assertOk()->assertJsonPath('period.status', 'closed');

        $reporting = app(RightsReportingService::class);
        $this->assertSame('frozen', $reporting->recalculate($sale));
        $this->assertSame('regularised', $reporting->markReturned($sale->fresh(), now(), $this->admin->id));

        $sale->refresh();
        $this->assertSame('completed', $sale->status);           // October stays as it was reported
        $this->assertSame(50.0, $sale->holders_net_amount);
        $adjustment = ReportingAdjustment::query()->sole();
        $this->assertSame('2026-11', $adjustment->month);
        $this->assertSame('2026-10', $adjustment->original_month);
        $this->assertSame(-50.0, $adjustment->net_amount);
        $this->assertSame(-20.0, $adjustment->vat_collected_amount);
        $this->assertSame(-120.0, $adjustment->monetary_net_amount);

        $november = app(HolderSettlementService::class)->statement($this->holder, '2026-11');
        $this->assertSame(50.0, $november['previous_balance']);
        $this->assertSame(-50.0, $november['current_net']);
        $this->assertSame(0.0, $november['total']);

        // The closed month is shown as it was sent.
        $this->getJson('/api/v1/admin/reporting/settlements?month=2026-10', $this->auth())
            ->assertOk()->assertJsonPath('period.status', 'closed')->assertJsonPath('statements.0.current_net', 50);
    }

    public function test_a_month_with_unvalidated_sales_cannot_be_closed_and_pays_nothing(): void
    {
        CreatorFiscalProfile::query()->update(['vat_status' => null]);
        $this->sale('2026-10-10', 2400);
        Carbon::setTestNow('2026-11-05 10:00:00');

        $this->postJson('/api/v1/admin/reporting/periods/2026-10/close', [], $this->auth())->assertUnprocessable();
        $statement = app(HolderSettlementService::class)->statement($this->holder, '2026-10');
        $this->assertSame(1, $statement['unvalidated_sales']);
        $this->assertSame(0.0, $statement['available']);
        $this->getJson('/api/v1/admin/reporting/unvalidated', $this->auth())->assertOk()
            ->assertJsonPath('items.0.holders.0.reason', 'fiscal_data_missing');
    }

    public function test_payouts_are_recorded_and_a_titular_sees_only_its_own_settlement(): void
    {
        $this->sale('2026-10-10', 2400);
        Carbon::setTestNow('2026-11-05 10:00:00');
        $id = $this->postJson('/api/v1/admin/reporting/payouts', [
            'content_creator_id' => $this->holder->id, 'month' => '2026-10', 'amount' => 1000, 'paid_at' => '2026-11-04',
            'reference' => 'OP 123', 'fiscal_document_received' => true,
        ], $this->auth())->assertCreated()->json('payout.id');

        $this->getJson('/api/v1/admin/reporting/settlements?month=2026-10', $this->auth())->assertOk()
            ->assertJsonPath('statements.0.fiscal_document_received', true)
            ->assertJsonPath('statements.0.payouts.0.reference', 'OP 123');
        $this->patchJson("/api/v1/admin/reporting/payouts/{$id}", ['fiscal_document_received' => false], $this->auth())->assertOk();
        $this->assertFalse(HolderPayout::query()->findOrFail($id)->fiscal_document_received);
    }

    public function test_titulari_get_their_monthly_report_once_and_the_team_gets_the_payouts_due(): void
    {
        Mail::fake();
        $this->holder->forceFill(['email' => 'titular@example.com'])->save();
        $this->sale('2026-10-10', 2400); // ST 1000 → due
        Carbon::setTestNow('2026-11-05 10:00:00');

        $this->artisan('reporting:send-monthly-reports', ['month' => '2026-10'])->assertSuccessful();
        $this->artisan('reporting:send-monthly-reports', ['month' => '2026-10'])->assertSuccessful();
        Mail::assertSent(HolderMonthlyReportMail::class, 1);
        Mail::assertSent(HolderMonthlyReportMail::class, fn ($mail) => $mail->hasTo('titular@example.com') && $mail->statement['available'] === 1000.0);

        config(['services.reporting.alert_emails' => ['contabilitate@example.com']]);
        $this->artisan('reporting:payouts-due', ['month' => '2026-10'])->assertSuccessful();
        Mail::assertSent(ReportingPayoutsDueMail::class, fn ($mail) => $mail->hasTo('contabilitate@example.com') && count($mail->statements) === 1);
    }

    private function sale(string $date, float $amount): ReportingSale
    {
        Carbon::setTestNow($date.' 12:00:00');
        $buyer = User::factory()->create(['status' => 'active']);
        $entitlement = ContentEntitlement::query()->create([
            'user_id' => $buyer->id, 'content_id' => $this->content->id, 'offer_id' => $this->offer->id,
            'access_type' => $this->offer->offer_type, 'quality' => $this->offer->quality, 'status' => ContentEntitlement::STATUS_ACTIVE,
            'currency' => 'MDL', 'access_location' => 'moldova', 'price_amount' => $amount,
            'granted_at' => now(), 'starts_at' => now(), 'expires_at' => now()->addDays(2), 'meta' => [],
        ]);

        return app(RightsReportingService::class)->capturePurchase($entitlement);
    }

    private function auth(): array
    {
        [, $token] = PersonalAccessToken::issue($this->admin, 'settlement-test');

        return ['Authorization' => 'Bearer '.$token];
    }
}
