<?php

namespace Tests\Feature\Api;

use App\Models\AppleIapTransaction;
use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\ContentEntitlement;
use App\Models\CostSettingsVersion;
use App\Models\CreatorContractVersion;
use App\Models\CreatorFiscalProfile;
use App\Models\PersonalAccessToken;
use App\Models\PlatformSetting;
use App\Models\ReportingAdjustment;
use App\Models\ReportingSale;
use App\Models\User;
use App\Models\WalletFundingLot;
use App\Services\Reporting\HolderSettlementService;
use App\Services\RightsReportingService;
use App\Services\WalletService;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Apple's financial report replaces the estimated App Store commission (spec §8.2, Î4). */
class AppleSettlementImportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private ContentCreator $holder;

    private Content $content;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);
        $this->admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        $this->content = Content::query()->where('status', Content::STATUS_PUBLISHED)->firstOrFail();
        $this->holder = ContentCreator::query()->create(['name' => 'Titular Apple', 'is_active' => true]);
        CreatorContractVersion::query()->create(['content_creator_id' => $this->holder->id, 'content_id' => $this->content->id, 'share_percent' => 50, 'effective_from' => '2020-01-01', 'status' => 'active']);
        CreatorFiscalProfile::query()->create(['content_creator_id' => $this->holder->id, 'person_type' => 'PJ', 'tax_residency' => 'MD', 'vat_status' => 'non_payer',
            'vat_rate' => 0, 'withholding_enabled' => false, 'withholding_rate' => 0, 'payment_currency' => 'MDL', 'effective_from' => '2020-01-01', 'status' => 'active']);
        PlatformSetting::setValue('wallet_spend_order', 'money_first');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_effective_commission_replaces_the_estimate_and_the_money_is_no_longer_pending(): void
    {
        $sale = $this->appStoreSale('2026-10-10 20:00:00');
        $this->assertSame('pending', $sale->settlement_status);
        $this->assertSame(WalletFundingLot::VALUATION_ESTIMATED, WalletFundingLot::query()->where('source', 'apple')->sole()->valuation_status);

        Carbon::setTestNow('2026-11-05 10:00:00');
        $this->import('2026-10', 61.25)->assertCreated()->assertJsonPath('import.matched_lots', 1)->assertJsonPath('import.revalued_sales', 1);

        $lot = WalletFundingLot::query()->where('source', 'apple')->sole();
        $this->assertSame(WalletFundingLot::VALUATION_FINAL, $lot->valuation_status);
        $this->assertEqualsWithDelta(61.25, $lot->net_value, 0.001);
        $sale->refresh();
        $this->assertSame('settled', $sale->settlement_status);
        // V 99 − D 37.75 (36.70 commission + 1.05 conversion) − TVA 16.50 = BR 44.75 → RT 22.38
        $this->assertEqualsWithDelta(37.75, $sale->deductions_amount, 0.001);
        $this->assertEqualsWithDelta(44.75, $sale->allocations->sole()->distribution_base_amount, 0.001);
        $this->assertEqualsWithDelta(22.38, $sale->allocations->sole()->net_payable_amount, 0.001);
        $this->assertSame(0.0, app(HolderSettlementService::class)->statement($this->holder, '2026-10')['pending_settlement']);
    }

    public function test_a_sale_of_a_closed_month_is_regularised_instead(): void
    {
        $sale = $this->appStoreSale('2026-10-10 20:00:00');
        $before = (float) $sale->holders_net_amount;
        Carbon::setTestNow('2026-11-05 10:00:00');
        $this->postJson('/api/v1/admin/reporting/periods/2026-10/close', [], $this->auth())->assertOk();

        $this->import('2026-10', 61.25)->assertCreated()->assertJsonPath('import.regularised_sales', 1);

        $sale->refresh();
        $this->assertEqualsWithDelta($before, $sale->holders_net_amount, 0.001); // October as reported
        $this->assertSame('settled', $sale->settlement_status);
        $adjustment = ReportingAdjustment::query()->sole();
        $this->assertSame('apple_settlement', $adjustment->kind);
        $this->assertSame('2026-11', $adjustment->month);
        $this->assertEqualsWithDelta(22.38 - $before, $adjustment->net_amount, 0.001);
    }

    private function appStoreSale(string $at): ReportingSale
    {
        Carbon::setTestNow($at);
        $user = User::factory()->create(['status' => 'active']);
        $wallets = app(WalletService::class);
        $wallet = $wallets->ensureWallet($user);
        $apple = AppleIapTransaction::query()->create([
            'transaction_id' => (string) Str::uuid(), 'original_transaction_id' => (string) Str::uuid(), 'user_id' => $user->id, 'wallet_id' => $wallet->id,
            'product_id' => 'md.filmoteca.credits.99', 'credits_granted' => 99, 'apple_price' => 4990, 'apple_currency' => 'USD',
            'environment' => 'Production', 'status' => AppleIapTransaction::STATUS_CREDITED, 'credited_at' => now(),
        ]);
        $wallets->credit($wallet->fresh(), 99, 'top_up', 'App Store', ['funding_source' => 'apple'], $apple);
        $debit = $wallets->debit($wallet->fresh(), 99, 'purchase', 'Film');
        $entitlement = ContentEntitlement::query()->create([
            'user_id' => $user->id, 'content_id' => $this->content->id, 'access_type' => 'rental', 'quality' => 'HD',
            'status' => ContentEntitlement::STATUS_ACTIVE, 'currency' => 'MDL', 'access_location' => 'moldova', 'price_amount' => 99,
            'granted_at' => now(), 'starts_at' => now(), 'expires_at' => now()->addDays(2), 'meta' => [],
        ]);

        return app(RightsReportingService::class)->capturePurchase($entitlement, $debit);
    }

    private function import(string $month, float $receivedMdl)
    {
        CostSettingsVersion::query()->update(['usd_to_mdl_rate' => 17.8]);
        if (CostSettingsVersion::query()->count() === 0) {
            CostSettingsVersion::query()->create(['usd_to_mdl_rate' => 17.8, 'effective_from' => '2020-01-01', 'is_active' => true]);
        }
        $report = implode("\n", [
            "Start Date\tEnd Date\tUPC\tISRC/ISBN\tVendor Identifier\tQuantity\tPartner Share\tExtended Partner Share\tPartner Share Currency\tSales or Return\tApple Identifier\tArtist/Show/Developer/Author\tTitle\tLabel/Studio/Network/Developer/Publisher\tGrid\tProduct Type Identifier\tISAN/Other Identifier\tCountry Of Sale\tPre-order Flag\tPromo Code\tCustomer Price\tCustomer Currency",
            "10/01/2026\t10/31/2026\t\t\tmd.filmoteca.credits.99\t1\t3.50\t3.50\tUSD\tS\t123\tFilmoteca\t99 credite\t\t\tIA1\t\tMD\t\t\t4.99\tUSD",
            'Total_Rows	1',
        ]);

        return $this->post('/api/v1/admin/reporting/apple-settlements', [
            'file' => UploadedFile::fake()->createWithContent('apple-financial-report.txt', $report),
            'month' => $month, 'received_mdl' => $receivedMdl,
        ], [...$this->auth(), 'Accept' => 'application/json']);
    }

    private function auth(): array
    {
        [, $token] = PersonalAccessToken::issue($this->admin, 'apple-settlement-test');

        return ['Authorization' => 'Bearer '.$token];
    }
}
