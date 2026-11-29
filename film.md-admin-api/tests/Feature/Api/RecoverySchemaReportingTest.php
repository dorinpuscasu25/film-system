<?php

namespace Tests\Feature\Api;

use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\ContentEntitlement;
use App\Models\CreatorContractVersion;
use App\Models\CreatorFiscalProfile;
use App\Models\Offer;
use App\Models\PlatformSetting;
use App\Models\ReportingSettingsVersion;
use App\Models\User;
use App\Models\WalletFundingLot;
use App\Services\RightsReportingService;
use App\Services\WalletService;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Sales captured end to end with the recovery schema (engine v4): the six scenarios, validation, returns, configurable regimes. */
class RecoverySchemaReportingTest extends TestCase
{
    use RefreshDatabase;

    private Content $content;

    private Offer $offer;

    private ContentCreator $holder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);
        $this->content = Content::query()->where('status', Content::STATUS_PUBLISHED)->firstOrFail();
        $this->offer = Offer::query()->where('content_id', $this->content->id)->firstOrFail();
        $this->holder = ContentCreator::query()->create(['name' => 'Studio Demo SRL', 'is_active' => true]);
        CreatorContractVersion::query()->create([
            'content_creator_id' => $this->holder->id, 'content_id' => $this->content->id, 'share_percent' => 50,
            'territories' => null, 'effective_from' => '2020-01-01', 'status' => 'active',
        ]);
    }

    /** @return array<string, array<int, mixed>> */
    public static function scenarios(): array
    {
        // location, person, vat status, deductible, IR %, expected [regime, TVAc, BR, RT, TVAt, IR, ST, platform share, aggregator result]
        return [
            'S1' => ['moldova', 'PJ', 'payer', true, 0, ['RM', 20, 100, 50, 10, 0, 60, 50, 50]],
            'S2' => ['moldova', 'PJ', 'non_payer', null, 0, ['RM', 20, 100, 50, 0, 0, 50, 50, 50]],
            'S3' => ['moldova', 'PF', 'not_applicable', null, 12, ['RM', 20, 100, 50, 0, 6, 44, 50, 50]],
            'S4' => ['outside_moldova', 'PJ', 'payer', true, 0, ['EXPORT', 0, 120, 60, 12, 0, 72, 60, 60]],
            'S5' => ['outside_moldova', 'PJ', 'non_payer', null, 0, ['EXPORT', 0, 120, 60, 0, 0, 60, 60, 60]],
            'S6' => ['outside_moldova', 'PF', 'not_applicable', null, 12, ['EXPORT', 0, 120, 60, 0, 7.2, 52.8, 60, 60]],
            'S-D' => ['moldova', 'PJ', 'payer', false, 0, ['RM', 20, 100, 50, 10, 0, 60, 50, 40]],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_a_captured_sale_follows_its_scenario(string $location, string $person, string $status, ?bool $deductible, float $ir, array $expected): void
    {
        $this->fiscal($person, $status, $deductible, $ir);

        $sale = app(RightsReportingService::class)->capturePurchase($this->entitlement(120, $location));
        $allocation = $sale->allocations->sole();

        [$regime, $tvac, $br, $rt, $tvat, $withholding, $st, $platform, $aggregator] = $expected;
        $this->assertSame('calculated', $sale->calculation_status);
        $this->assertSame($regime, $sale->fiscal_regime);
        $this->assertEqualsWithDelta($tvac, $sale->vat_amount, 0.001);
        $this->assertEqualsWithDelta($br, $allocation->distribution_base_amount, 0.001);
        $this->assertEqualsWithDelta($rt, $allocation->gross_share_amount, 0.001);
        $this->assertEqualsWithDelta($tvat, $allocation->vat_amount, 0.001);
        $this->assertEqualsWithDelta($withholding, $allocation->withholding_amount, 0.001);
        $this->assertEqualsWithDelta($st, $allocation->net_payable_amount, 0.001);
        $this->assertEqualsWithDelta($platform, $sale->platform_share_amount, 0.001);
        $this->assertEqualsWithDelta($aggregator, $sale->aggregator_result_amount, 0.001);
        $this->assertEqualsWithDelta(120, $sale->calculation_snapshot['reconciled_amount'], 0.001);
        $this->assertSame('ok', $allocation->validation_status);
        $this->assertSame('v4', $sale->calculation_version);
        // RT is without VAT: the base share stored for the titular is the remuneration itself.
        $this->assertEqualsWithDelta($rt, $allocation->base_share_amount, 0.001);
    }

    public function test_a_holder_without_a_vat_status_gets_no_result_until_it_is_filled_in(): void
    {
        $profile = $this->fiscal('PJ', null, null, 0);
        $service = app(RightsReportingService::class);

        $sale = $service->capturePurchase($this->entitlement(120, 'moldova'));
        $this->assertSame('unvalidated', $sale->calculation_status);
        $this->assertSame(['fiscal_data_missing'], array_values($sale->validation_reasons));
        $this->assertSame(0.0, $sale->allocations->sole()->net_payable_amount);
        $this->assertSame(0.0, $sale->holders_net_amount);

        $profile->update(['vat_status' => 'non_payer']);
        $service->recalculatePending();

        $sale->refresh();
        $this->assertSame('calculated', $sale->calculation_status);
        $this->assertNull($sale->validation_reasons);
        $this->assertSame(50.0, $sale->allocations()->sole()->net_payable_amount);
    }

    public function test_a_non_resident_holder_is_not_given_the_resident_formulas(): void
    {
        $this->fiscal('PJ', 'non_payer', null, 0, 'RO');

        $sale = app(RightsReportingService::class)->capturePurchase($this->entitlement(120, 'moldova'));
        $this->assertSame('unvalidated', $sale->calculation_status);
        $this->assertSame(['non_resident'], array_values($sale->validation_reasons));
    }

    public function test_the_unknown_country_rule_and_the_bonus_vat_rule_come_from_the_settings_in_force(): void
    {
        $this->fiscal('PJ', 'non_payer', null, 0);
        ReportingSettingsVersion::query()->update(['unknown_country_regime' => 'unvalidated']);

        $sale = app(RightsReportingService::class)->capturePurchase($this->entitlement(120, 'outside_moldova'));
        $this->assertSame('XX', $sale->country_code);
        $this->assertNull($sale->fiscal_regime);
        $this->assertSame(['sale_regime_missing'], array_values($sale->validation_reasons));
        $this->assertSame('outside_moldova', $sale->delivery_evidence['declared_location']);

        ReportingSettingsVersion::query()->update(['unknown_country_regime' => 'domestic']);
        app(RightsReportingService::class)->recalculate($sale);
        $this->assertSame('RM', $sale->fresh()->fiscal_regime);
        $this->assertSame(20.0, $sale->fresh()->vat_amount);
    }

    public function test_a_viewer_abroad_is_not_presumed_an_export(): void
    {
        $this->fiscal('PJ', 'payer', true, 0);
        $service = app(RightsReportingService::class);
        $buyer = User::factory()->create(['status' => 'active']);
        $buyer->billingAddresses()->create(['country_code' => 'RO', 'is_default' => true, 'full_name' => 'Spectator', 'address_line1' => '-', 'city' => '-', 'postal_code' => '0000']);
        $entitlement = $this->entitlement(120, 'outside_moldova');
        $entitlement->forceFill(['user_id' => $buyer->id])->save();

        // Default rule (as until now): a known foreign country is an export without VAT.
        $sale = $service->capturePurchase($entitlement);
        $this->assertSame('RO', $sale->country_code);
        $this->assertSame('EXPORT', $sale->fiscal_regime);
        $this->assertSame(0.0, $sale->vat_amount);

        // Online access taxed as in RM: same split rule, the VAT of the sale is left out of the base.
        ReportingSettingsVersion::query()->update(['foreign_country_regime' => 'domestic']);
        $service->recalculate($sale);
        $sale->refresh();
        $this->assertSame('RM', $sale->fiscal_regime);
        $this->assertSame('export', $sale->market);
        $this->assertSame(20.0, $sale->vat_amount);
        $this->assertSame(50.0, $sale->allocations()->sole()->gross_share_amount);

        // Not classified until the treatment is validated: no result, nothing paid.
        ReportingSettingsVersion::query()->update(['foreign_country_regime' => 'unvalidated']);
        $service->recalculate($sale);
        $sale->refresh();
        $this->assertNull($sale->fiscal_regime);
        $this->assertSame(['sale_regime_missing'], array_values($sale->validation_reasons));
        $this->assertSame(0.0, $sale->allocations()->sole()->net_payable_amount);
    }

    public function test_app_store_vat_already_remitted_by_the_store_is_not_deducted_twice(): void
    {
        $this->fiscal('PJ', 'payer', true, 0);
        $service = app(RightsReportingService::class);
        $sale = $service->capturePurchase($this->entitlement(99, 'moldova'));
        $sale->fundings()->delete();
        $sale->fundings()->create(['source' => WalletFundingLot::SOURCE_APPLE, 'credits' => 99, 'gross_value' => 99,
            'commission_value' => 14.85, 'fx_cost_value' => 1.19, 'net_value' => 82.96, 'valuation_status' => 'final']);
        $sale->forceFill(['own_credits' => 0, 'apple_credits' => 99, 'channel_commission_amount' => 14.85, 'fx_cost_amount' => 1.19])->save();

        // Acceptance test E: the store does not remit the VAT → TVAc 16.50 out of the base, besides D 16.04.
        $service->recalculate($sale);
        $sale->refresh();
        $allocation = $sale->allocations()->sole();
        $this->assertSame(16.5, $sale->vat_amount);
        $this->assertSame(66.46, $allocation->distribution_base_amount);
        $this->assertSame(33.23, $allocation->gross_share_amount);
        $this->assertSame(6.65, $allocation->vat_amount);
        $this->assertSame(39.88, $allocation->net_payable_amount);

        // The store remits the VAT itself: what it kept (D) already holds that VAT, so no TVAc is deducted again.
        ReportingSettingsVersion::query()->update(['store_remits_vat' => true]);
        $service->recalculate($sale);
        $sale->refresh();
        $this->assertSame(0.0, $sale->vat_amount);
        $this->assertSame(16.5, $sale->calculation_snapshot['store_vat']);
        $this->assertSame(82.96, $sale->allocations()->sole()->distribution_base_amount);
    }

    public function test_a_rental_without_an_offer_keeps_its_access_period(): void
    {
        $this->fiscal('PJ', 'non_payer', null, 0);
        $entitlement = $this->entitlement(49, 'moldova');
        $entitlement->forceFill(['offer_id' => null, 'access_type' => 'rental'])->save();

        $sale = app(RightsReportingService::class)->capturePurchase($entitlement->fresh());
        $this->assertSame(2, (int) $sale->rental_days);
    }

    public function test_a_returned_sale_is_regularised_to_zero_including_vat(): void
    {
        $this->fiscal('PJ', 'non_payer', null, 0);
        $service = app(RightsReportingService::class);
        $sale = $service->capturePurchase($this->entitlement(120, 'moldova'));

        $service->markReturned($sale, now());

        $sale->refresh();
        $this->assertSame('refunded', $sale->status);
        $this->assertSame(120.0, $sale->refund_amount);
        $this->assertSame(0.0, $sale->monetary_net_amount);
        $this->assertSame(0.0, $sale->vat_amount);
        $this->assertSame(0.0, $sale->distribution_base_amount);
        $this->assertSame(0.0, $sale->holders_net_amount);
    }

    public function test_the_wallet_can_spend_money_before_the_bonus(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $wallet = app(WalletService::class)->ensureWallet($user); // welcome bonus
        $bonus = (float) $wallet->meta['platform_credit_balance'];
        $this->assertGreaterThan(0, $bonus);
        app(WalletService::class)->credit($wallet, 100, 'top_up', 'Top-up', ['funding_source' => 'own']);

        PlatformSetting::setValue('wallet_spend_order', 'money_first');
        $debit = app(WalletService::class)->debit($wallet->fresh(), 30, 'purchase', 'Film');

        $this->assertSame(0.0, (float) $debit->meta['platform_amount']);
        $this->assertSame(30.0, (float) $debit->meta['own_amount']);
        $this->assertEqualsWithDelta($bonus, (float) $wallet->fresh()->meta['platform_credit_balance'], 0.001);
    }

    private function fiscal(string $person, ?string $status, ?bool $deductible, float $withholding, string $residency = 'MD'): CreatorFiscalProfile
    {
        return CreatorFiscalProfile::query()->create([
            'content_creator_id' => $this->holder->id, 'person_type' => $person, 'tax_residency' => $residency,
            'vat_status' => $status, 'vat_rate' => $status === 'payer' ? 20 : 0, 'vat_deductible' => $deductible,
            'withholding_enabled' => $withholding > 0, 'withholding_rate' => $withholding,
            'payment_currency' => 'MDL', 'effective_from' => '2020-01-01', 'status' => 'active',
        ]);
    }

    private function entitlement(float $amount, string $location): ContentEntitlement
    {
        $buyer = User::factory()->create(['status' => 'active']);

        return ContentEntitlement::query()->create([
            'user_id' => $buyer->id, 'content_id' => $this->content->id, 'offer_id' => $this->offer->id,
            'access_type' => $this->offer->offer_type, 'quality' => $this->offer->quality, 'status' => ContentEntitlement::STATUS_ACTIVE,
            'currency' => 'MDL', 'access_location' => $location, 'price_amount' => $amount,
            'granted_at' => now(), 'starts_at' => now(), 'expires_at' => now()->addDays(2),
            'meta' => ['offer_name' => $this->offer->name],
        ]);
    }
}
