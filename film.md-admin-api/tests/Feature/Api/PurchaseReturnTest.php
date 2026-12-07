<?php

namespace Tests\Feature\Api;

use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\ContentEntitlement;
use App\Models\CreatorContractVersion;
use App\Models\CreatorFiscalProfile;
use App\Models\Offer;
use App\Models\PaymentTopUp;
use App\Models\Permission;
use App\Models\PersonalAccessToken;
use App\Models\ReportingSale;
use App\Models\Role;
use App\Models\User;
use App\Models\WalletFundingLot;
use App\Models\WalletTransaction;
use App\Services\Payments\TopUpSettlementService;
use App\Services\StorefrontPurchaseService;
use App\Services\WalletService;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Admin gives a film purchase back: credits return to their sources, access ends, the sale is zeroed. */
class PurchaseReturnTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $customer;

    protected Offer $offer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);
        // The admin dashboard reads view totals from the analytics connection.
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
        $this->admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        Role::query()->where('name', 'Administrator')->firstOrFail()->permissions()->syncWithoutDetaching(
            Permission::query()->where('code', 'commerce.process_refunds')->pluck('id')->all(),
        );

        $this->customer = User::query()->create([
            'name' => 'Client', 'email' => 'client-return@example.com', 'password' => 'password',
            'preferred_locale' => 'ro', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $this->customer->roles()->sync([Role::query()->where('name', 'Client')->firstOrFail()->id]);

        $content = Content::query()->where('status', Content::STATUS_PUBLISHED)->firstOrFail();
        $this->offer = Offer::query()->where('content_id', $content->id)->where('price_amount', '>', 0)->firstOrFail();

        $creator = ContentCreator::query()->create(['name' => 'Titular', 'email' => 'titular-return@example.com', 'is_active' => true]);
        CreatorContractVersion::query()->create([
            'content_creator_id' => $creator->id, 'content_id' => $content->id, 'share_percent' => 50,
            'territories' => null, 'effective_from' => '2020-01-01', 'status' => 'active',
        ]);
        CreatorFiscalProfile::query()->create([
            'content_creator_id' => $creator->id, 'person_type' => 'PJ', 'tax_residency' => 'MD',
            'is_vat_registered' => false, 'vat_rate' => 0, 'withholding_enabled' => false, 'withholding_rate' => 0,
            'payment_currency' => 'MDL', 'effective_from' => '2020-01-01', 'status' => 'active',
        ]);
    }

    public function test_a_purchase_goes_back_to_the_wallet_in_the_same_sources(): void
    {
        $wallet = app(WalletService::class)->ensureWallet($this->customer); // welcome credit (promo)
        $this->topUp(500);
        $before = $wallet->fresh()->meta;
        $balanceBefore = (float) $wallet->fresh()->balance_amount;

        $purchase = app(StorefrontPurchaseService::class)->purchase($this->customer, $this->offer, 'moldova');
        $transaction = $purchase['transaction'];
        $sale = ReportingSale::query()->where('content_entitlement_id', $purchase['entitlement']->id)->sole();
        $this->assertGreaterThan(0, (float) $sale->gross_amount);

        $this->returnAs($transaction)
            ->assertOk()
            ->assertJsonPath('returned', true)
            ->assertJsonPath('entitlement_status', ContentEntitlement::STATUS_REVOKED);

        $wallet = $wallet->fresh();
        $this->assertEqualsWithDelta($balanceBefore, (float) $wallet->balance_amount, 0.001);
        $this->assertEqualsWithDelta((float) $before['platform_credit_balance'], (float) $wallet->meta['platform_credit_balance'], 0.001);
        $this->assertEqualsWithDelta((float) $before['own_credit_balance'], (float) $wallet->meta['own_credit_balance'], 0.001);
        $this->assertEqualsWithDelta(
            (float) WalletFundingLot::query()->where('wallet_id', $wallet->id)->sum('amount'),
            (float) WalletFundingLot::query()->where('wallet_id', $wallet->id)->sum('remaining_amount'),
            0.001,
        );

        $sale->refresh();
        $this->assertSame('refunded', $sale->status);
        $this->assertSame(0.0, (float) $sale->holders_net_amount);
        $this->assertSame(0.0, (float) $sale->distribution_base_amount);

        $this->assertFalse($purchase['entitlement']->fresh()->isActive());

        // A second return is refused.
        $this->returnAs($transaction)->assertUnprocessable();
    }

    public function test_the_transactions_list_says_what_can_be_returned(): void
    {
        app(WalletService::class)->ensureWallet($this->customer);
        $this->topUp(500);
        $purchase = app(StorefrontPurchaseService::class)->purchase($this->customer, $this->offer, 'moldova');

        $rows = collect($this->getJson('/api/v1/admin/dashboard', $this->headers())->assertOk()->json('recent_transactions'));
        $this->assertTrue($rows->firstWhere('id', $purchase['transaction']->id)['returnable']);

        $this->returnAs($purchase['transaction'])->assertOk();

        $rows = collect($this->getJson('/api/v1/admin/dashboard', $this->headers())->assertOk()->json('recent_transactions'));
        $this->assertFalse($rows->firstWhere('id', $purchase['transaction']->id)['returnable']);
        $this->assertTrue($rows->firstWhere('type', WalletTransaction::TYPE_REFUND)['is_purchase_return']);
    }

    private function topUp(float $amount): void
    {
        $wallet = $this->customer->wallet()->firstOrFail();
        $topUp = PaymentTopUp::query()->create([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->customer->id, 'wallet_id' => $wallet->id,
            'provider' => PaymentTopUp::PROVIDER_CYBERSOURCE, 'payment_method' => 'card', 'channel' => 'card',
            'subscriber_id' => 'user-'.$this->customer->id, 'amount' => $amount, 'currency' => 'MDL',
            'status' => PaymentTopUp::STATUS_PROCESSING,
        ]);
        app(TopUpSettlementService::class)->creditWallet($topUp, [], 'AUTHORIZED');
    }

    private function returnAs(WalletTransaction $transaction): TestResponse
    {
        return $this->postJson("/api/v1/admin/wallet-transactions/{$transaction->id}/return", [
            'reason' => 'Filmul nu a rulat',
        ], $this->headers());
    }

    private function headers(): array
    {
        [, $token] = PersonalAccessToken::issue($this->admin, 'purchase-return-test');

        return ['Authorization' => 'Bearer '.$token];
    }
}
