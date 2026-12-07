<?php

namespace Tests\Feature\Api;

use App\Models\AppleIapTransaction;
use App\Models\PaymentRefund;
use App\Models\PaymentTopUp;
use App\Models\Permission;
use App\Models\PersonalAccessToken;
use App\Models\Role;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Payments\TopUpSettlementService;
use App\Services\WalletService;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Admin money operations around top-ups: manual refunds, chargebacks, re-checks, finance totals. */
class PaymentOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([AccessControlSeeder::class]);
        $this->admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        // The seeded Admin role does not refund by default; production grants it per role.
        Role::query()->where('name', 'Administrator')->firstOrFail()->permissions()->syncWithoutDetaching(
            Permission::query()->where('code', 'commerce.process_refunds')->pluck('id')->all(),
        );
        $this->customer = User::query()->create([
            'name' => 'Client', 'email' => 'client-ops@example.com', 'password' => 'password',
            'preferred_locale' => 'ro', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $this->customer->roles()->sync([Role::query()->where('name', 'Client')->firstOrFail()->id]);
    }

    public function test_a_legacy_top_up_can_only_be_refunded_by_recording_it_manually(): void
    {
        $topUp = $this->paidTopUp(200, PaymentTopUp::PROVIDER_PAY_FILMOTECA);

        $this->adminGet('/api/v1/admin/payments/top-ups')
            ->assertOk()
            ->assertJsonPath('items.0.refund_policy.api_refund_available', false)
            ->assertJsonPath('items.0.refund_policy.not_yet_returned', 200);

        $this->adminPost("/api/v1/admin/payments/top-ups/{$topUp->uuid}/manual-refunds", [
            'kind' => 'manual_refund',
            'amount' => 50,
            'reason' => 'Rambursat direct din MAIB',
            'external_reference' => 'MAIB-REF-1',
        ])->assertOk()
            ->assertJsonPath('refund.kind', 'manual_refund')
            ->assertJsonPath('refund.status', 'succeeded')
            ->assertJsonPath('refund.external_reference', 'MAIB-REF-1');

        $this->assertEqualsWithDelta(150.0, $this->ownBalance(), 0.001);
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransaction::TYPE_REFUND)->count());
    }

    public function test_a_manual_refund_cannot_exceed_the_unspent_customer_money(): void
    {
        $topUp = $this->paidTopUp(200, PaymentTopUp::PROVIDER_CYBERSOURCE);
        $this->spend(150);

        $this->adminPost("/api/v1/admin/payments/top-ups/{$topUp->uuid}/manual-refunds", [
            'kind' => 'manual_refund', 'amount' => 100, 'reason' => 'Prea mult',
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');
    }

    public function test_a_chargeback_is_recorded_in_full_even_when_the_money_was_spent(): void
    {
        $topUp = $this->paidTopUp(200, PaymentTopUp::PROVIDER_CYBERSOURCE);
        $this->spend(150);

        $this->adminPost("/api/v1/admin/payments/top-ups/{$topUp->uuid}/manual-refunds", [
            'kind' => 'chargeback', 'amount' => 200, 'reason' => 'Contestație la banca clientului', 'external_reference' => 'CB-77',
        ])->assertOk()
            ->assertJsonPath('refund.kind', 'chargeback')
            ->assertJsonPath('refund.status', 'succeeded')
            ->assertJsonPath('top_up.status', 'refunded');

        $refund = PaymentRefund::query()->sole();
        $this->assertSame(200.0, (float) $refund->amount);
        $this->assertSame(50.0, (float) $refund->raw_response['wallet_debited']);
        $this->assertSame(150.0, (float) $refund->raw_response['not_recovered']);
        $this->assertEqualsWithDelta(0.0, $this->ownBalance(), 0.001);

        // Nothing left to return on that payment.
        $this->adminPost("/api/v1/admin/payments/top-ups/{$topUp->uuid}/manual-refunds", [
            'kind' => 'chargeback', 'amount' => 1, 'reason' => 'Dublură',
        ])->assertUnprocessable();
    }

    public function test_the_finance_report_counts_partial_refunds_by_refund_date(): void
    {
        $topUp = $this->paidTopUp(200, PaymentTopUp::PROVIDER_CYBERSOURCE);
        app(TopUpSettlementService::class)->recordManualRefund($topUp, 30, 'Parțial', PaymentRefund::KIND_MANUAL);

        $this->adminGet('/api/v1/admin/finance/report')
            ->assertOk()
            ->assertJsonPath('top_ups.count', 1)
            ->assertJsonPath('top_ups.amount', 200)
            ->assertJsonPath('top_ups.refunded_count', 1)
            ->assertJsonPath('top_ups.refunded_amount', 30)
            ->assertJsonPath('top_ups.net_amount', 170);
    }

    public function test_support_can_ask_the_bank_again(): void
    {
        $topUp = $this->paidTopUp(200, PaymentTopUp::PROVIDER_CYBERSOURCE);

        $this->adminPost("/api/v1/admin/payments/top-ups/{$topUp->uuid}/recheck", [])
            ->assertOk()
            ->assertJsonPath('top_up.status', 'paid');
    }

    public function test_the_ledger_shows_channels_and_app_store_money(): void
    {
        $card = $this->paidTopUp(200, PaymentTopUp::PROVIDER_CYBERSOURCE, PaymentTopUp::CHANNEL_GOOGLE_PAY);
        $this->paidTopUp(100, PaymentTopUp::PROVIDER_MIA, PaymentTopUp::CHANNEL_MIA);
        app(TopUpSettlementService::class)->recordManualRefund($card, 20, 'Parțial', PaymentRefund::KIND_MANUAL);
        AppleIapTransaction::query()->create([
            'transaction_id' => '2000000999', 'original_transaction_id' => '2000000999', 'user_id' => $this->customer->id,
            'wallet_id' => $this->customer->wallet()->firstOrFail()->id, 'product_id' => 'md.filmoteca.credits.100',
            'credits_granted' => 100, 'apple_price' => 4990, 'apple_currency' => 'USD', 'environment' => 'Production',
            'status' => AppleIapTransaction::STATUS_CREDITED, 'credited_at' => now(),
        ]);
        AppleIapTransaction::query()->create([
            'transaction_id' => '2000000998', 'original_transaction_id' => '2000000998', 'user_id' => $this->customer->id,
            'wallet_id' => $this->customer->wallet()->firstOrFail()->id, 'product_id' => 'md.filmoteca.credits.100',
            'credits_granted' => 100, 'environment' => 'Sandbox', 'status' => AppleIapTransaction::STATUS_CREDITED, 'credited_at' => now(),
        ]);

        $response = $this->adminGet('/api/v1/admin/accounting/transactions')->assertOk();
        $byChannel = collect($response->json('summary.by_channel'))->keyBy('channel');

        $this->assertSame(180.0, (float) $byChannel['google_pay']['net']);
        $this->assertSame(100.0, (float) $byChannel['mia']['inflow']);
        $this->assertSame(100.0, (float) $byChannel['app_store']['inflow']); // the Sandbox pack is not real money
        $this->assertSame(400.0, (float) $response->json('summary.gross_inflow'));
        $refundRow = collect($response->json('items'))->firstWhere('direction', 'outflow');
        $this->assertSame('Rambursare manuală', $refundRow['kind_label']);
        $this->assertSame('google_pay', $refundRow['channel']);

        $onlyMia = $this->adminGet('/api/v1/admin/accounting/transactions?channel=mia')->assertOk();
        $this->assertSame(['mia'], collect($onlyMia->json('items'))->pluck('channel')->unique()->values()->all());
    }

    public function test_stuck_payments_are_alerted_once(): void
    {
        Mail::fake();
        config(['services.payments.alert_emails' => ['finance@example.com']]);
        $wallet = app(WalletService::class)->ensureWallet($this->customer, false);
        $stuck = PaymentTopUp::query()->create([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->customer->id, 'wallet_id' => $wallet->id,
            'provider' => PaymentTopUp::PROVIDER_CYBERSOURCE, 'payment_method' => 'card', 'subscriber_id' => 'x',
            'amount' => 100, 'currency' => 'MDL', 'status' => PaymentTopUp::STATUS_PROCESSING,
            'provider_reference' => 'FLM000000001-ABCD', 'provider_status' => 'confirming:outcome_unknown',
        ]);
        PaymentTopUp::query()->whereKey($stuck->id)->update(['updated_at' => now()->subMinutes(20)]);
        $fresh = PaymentTopUp::query()->create([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->customer->id, 'wallet_id' => $wallet->id,
            'provider' => PaymentTopUp::PROVIDER_CYBERSOURCE, 'payment_method' => 'card', 'subscriber_id' => 'x',
            'amount' => 50, 'currency' => 'MDL', 'status' => PaymentTopUp::STATUS_PROCESSING, 'provider_status' => 'session_created',
        ]);

        $this->artisan('payments:health')->expectsOutputToContain('Alerted 1')->assertSuccessful();
        Mail::assertSentCount(1);

        // The same issue is not mailed again within 6 hours.
        $this->artisan('payments:health')->expectsOutputToContain('No new payment issues')->assertSuccessful();
        Mail::assertSentCount(1);
        $this->assertNotNull($fresh);
    }

    private function paidTopUp(float $amount, string $provider, ?string $channel = null): PaymentTopUp
    {
        $wallet = app(WalletService::class)->ensureWallet($this->customer, false);
        $topUp = PaymentTopUp::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $this->customer->id,
            'wallet_id' => $wallet->id,
            'provider' => $provider,
            'payment_method' => $provider === PaymentTopUp::PROVIDER_MIA ? 'mia' : 'card',
            'channel' => $channel,
            'subscriber_id' => 'user-'.$this->customer->id,
            'amount' => $amount,
            'currency' => 'MDL',
            'status' => PaymentTopUp::STATUS_PROCESSING,
            'provider_checkout_id' => 'pay-'.Str::random(8),
            'provider_rrn' => '123456789012',
        ]);
        app(TopUpSettlementService::class)->creditWallet($topUp, [], 'AUTHORIZED');

        return $topUp->fresh();
    }

    private function spend(float $amount): void
    {
        $wallet = $this->customer->wallet()->firstOrFail();
        app(WalletService::class)->debit($wallet, $amount, WalletTransaction::TYPE_PURCHASE, 'Film');
    }

    private function ownBalance(): float
    {
        return (float) ($this->customer->wallet()->firstOrFail()->meta['own_credit_balance'] ?? 0);
    }

    private function adminGet(string $uri): TestResponse
    {
        return $this->getJson($uri, $this->adminHeaders());
    }

    private function adminPost(string $uri, array $data): TestResponse
    {
        return $this->postJson($uri, $data, $this->adminHeaders());
    }

    private function adminHeaders(): array
    {
        [, $token] = PersonalAccessToken::issue($this->admin, 'payment-ops-test');

        return ['Authorization' => 'Bearer '.$token];
    }
}
