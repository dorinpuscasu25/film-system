<?php

namespace Tests\Feature\Api;

use App\Models\PaymentRefund;
use App\Models\PaymentTopUp;
use App\Models\PersonalAccessToken;
use App\Models\Role;
use App\Models\SavedPaymentCard;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AccountProfileService;
use App\Services\Payments\CyberSource\CyberSourcePaymentService;
use App\Services\Payments\CyberSource\CyberSourceSdkFactory;
use App\Services\WalletService;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Victoriabank\CyberSource\Exception\UnknownStatusException;
use Victoriabank\CyberSource\Jwt;
use Victoriabank\CyberSource\Transport;

/**
 * Card top-ups through Victoriabank CyberSource Unified Checkout (scenario A). Only the network
 * is faked: request building, rule checks, JWT verification and 3DS decisions are the bank SDK's.
 */
class CyberSourceTopUpTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://apitest.cybersource.com';

    private const KID = 'test-kid-1';

    private const ORIGIN = 'https://filmoteca.test';

    private const PAYMENT_ID = '7690095163406343404806';

    private const VERIFICATION_ID = '7690095163406343404999';

    private const CUSTOMER_ID = '48E87BFF591FF0B6E063AF598E0AFDB2';

    private const INSTRUMENT_ID = '48E87B6C7951E315E063AF598E0A26BB';

    protected User $user;

    protected string $token;

    protected FakeCyberSourceTransport $transport;

    /** @var \OpenSSLAsymmetricKey */
    protected $cyberSourceKey;

    protected float $startingBalance = 0.0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.payments.card_enabled' => true,
            'services.payments.card_provider' => 'cybersource',
            'services.cybersource' => [
                'enabled' => true,
                'environment' => 'test',
                'base_url' => null,
                'merchant_id' => 'film_test001',
                'key_id' => 'key-id',
                'shared_secret' => base64_encode(random_bytes(32)),
                'target_origins' => [self::ORIGIN, 'https://www.filmoteca.test'],
                'capture' => true,
                'payment_types' => ['PANENTRY'],
                'accept_attempted_3ds' => null,
                'webhook_key_id' => 'wh-key-id',
                'webhook_key' => base64_encode(str_repeat('k', 32)),
                'webhook_mle_private_key_path' => null,
                'webhook_mle_private_key_passphrase' => null,
                'timeout' => 65,
            ],
        ]);

        $this->cyberSourceKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $rsa = openssl_pkey_get_details($this->cyberSourceKey)['rsa'];
        // CyberSource's public key for RS256 verification, pinned instead of fetched from /flex/v2/public-keys.
        Jwt::trustKey(self::BASE, self::KID, ['kty' => 'RSA', 'n' => $this->b64url($rsa['n']), 'e' => $this->b64url($rsa['e'])]);

        $this->transport = new FakeCyberSourceTransport(self::BASE, $this->signedJwt([
            'exp' => time() + 900,
            'ctx' => [['data' => [
                'clientLibrary' => 'https://apitest.cybersource.com/up/v1/assets/0.20.0/SecureAcceptance.js',
                'clientLibraryIntegrity' => 'sha256-abc',
                'targetOrigins' => [self::ORIGIN],
            ]]],
        ]));
        app(CyberSourceSdkFactory::class)->useTransport($this->transport);

        $this->seed([AccessControlSeeder::class]);
        $this->user = User::query()->create([
            'name' => 'Ion Popescu', 'email' => 'buyer-card@example.com', 'password' => 'password',
            'preferred_locale' => 'ro', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $this->user->roles()->sync([Role::query()->where('name', 'Client')->firstOrFail()->id]);
        app(WalletService::class)->ensureWallet($this->user);
        app(AccountProfileService::class)->ensureDefaultProfile($this->user);
        [, $this->token] = PersonalAccessToken::issue($this->user, 'client-test');
        $this->startingBalance = $this->balance();
    }

    public function test_card_is_offered_through_cybersource_without_a_phone(): void
    {
        $this->getJson('/api/v1/storefront/wallet/top-up-methods', $this->auth())
            ->assertOk()
            ->assertJsonFragment(['id' => 'card', 'enabled' => true, 'provider' => 'cybersource', 'requires_phone' => false]);
    }

    public function test_creating_a_card_top_up_returns_an_embedded_unified_checkout_session(): void
    {
        $response = $this->createTopUp(150, ['Origin' => 'https://www.filmoteca.test'])
            ->assertCreated()
            ->assertJsonPath('top_up.provider', 'cybersource')
            ->assertJsonPath('top_up.status', 'processing')
            ->assertJsonPath('top_up.card_session.client_library', 'https://apitest.cybersource.com/up/v1/assets/0.20.0/SecureAcceptance.js')
            ->assertJsonPath('top_up.card_session.client_library_integrity', 'sha256-abc');

        $this->assertNotEmpty($response->json('top_up.card_session.session_jwt'));

        $session = $this->transport->lastRequest('POST', '/uc/v1/sessions');
        $topUp = PaymentTopUp::query()->sole();
        $this->assertSame(['https://www.filmoteca.test'], $session['targetOrigins']);
        $this->assertSame(['type' => 'CAPTURE', 'decisionManager' => false, 'consumerAuthentication' => '3DS'], $session['completeMandate']);
        $this->assertSame(['PANENTRY'], $session['allowedPaymentTypes']);
        $this->assertSame($topUp->provider_reference, $session['data']['clientReferenceInformation']['code']);
        $this->assertSame(['totalAmount' => '150.00', 'currency' => 'MDL'], $session['data']['orderInformation']['amountDetails']);
        $this->assertSame('Ion', $session['data']['orderInformation']['billTo']['firstName']);
        $this->assertSame('Chisinau', $session['data']['orderInformation']['billTo']['locality']);
    }

    public function test_an_origin_that_is_not_configured_never_reaches_the_session(): void
    {
        $this->createTopUp(150, ['Origin' => 'https://evil.example'])->assertCreated();

        $this->assertSame([self::ORIGIN], $this->transport->lastRequest('POST', '/uc/v1/sessions')['targetOrigins']);
    }

    public function test_a_confirmed_payment_with_full_3ds_credits_the_wallet_once(): void
    {
        $topUp = $this->createdTopUp(150);
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, '150.00', eci: '05');

        $this->submitResult($topUp)->assertOk()->assertJsonPath('top_up.status', 'paid');
        $this->submitResult($topUp)->assertOk()->assertJsonPath('top_up.status', 'paid');

        $topUp->refresh();
        $this->assertSame(self::PAYMENT_ID, $topUp->provider_checkout_id);
        $this->assertSame('602115262637', $topUp->provider_rrn);
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransaction::TYPE_TOP_UP)->count());
        $this->assertEqualsWithDelta($this->startingBalance + 150, $this->balance(), 0.001);
        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/voids'));
    }

    public function test_auth_mode_captures_before_crediting_and_refunds_the_capture(): void
    {
        config(['services.cybersource.capture' => false]);
        $topUp = $this->createdTopUp(150);
        $this->assertSame('AUTH', $this->transport->lastRequest('POST', '/uc/v1/sessions')['completeMandate']['type']);
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, '150.00', eci: '05');

        $this->submitResult($topUp)->assertOk()->assertJsonPath('top_up.status', 'paid');

        $capture = $this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/captures');
        $this->assertSame($topUp->provider_reference.'-CP1', $capture['clientReferenceInformation']['code']);
        $this->assertSame('capture-1', $topUp->fresh()->raw_details['capture_id']);

        // Same day, whole amount: the capture is voided and the authorization released — no refund fee.
        app(CyberSourcePaymentService::class)->refundTopUp($topUp->fresh(), 150, 'Client request');
        $this->assertNotNull($this->transport->lastRequest('POST', '/pts/v2/captures/capture-1/voids'));
        $this->assertNotNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/reversals'));
        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments/capture-1/refunds'));
        $this->assertSame('VOIDED', $topUp->refunds()->sole()->provider_status);
        $this->assertSame(PaymentTopUp::STATUS_REFUNDED, $topUp->fresh()->status);
    }

    public function test_a_settled_payment_is_refunded_when_the_void_is_refused(): void
    {
        config(['services.cybersource.capture' => false]);
        $topUp = $this->paidTopUp(150);
        $this->transport->rejectVoids = true;

        app(CyberSourcePaymentService::class)->refundTopUp($topUp->fresh(), 150, 'Client request');

        $this->assertNotNull($this->transport->lastRequest('POST', '/pts/v2/payments/capture-1/refunds'));
        $this->assertSame(PaymentTopUp::STATUS_REFUNDED, $topUp->fresh()->status);
    }

    public function test_auth_mode_reverses_a_payment_without_full_3ds(): void
    {
        config(['services.cybersource.capture' => false]);
        $topUp = $this->createdTopUp(150);
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, '150.00', eci: '07', cavv: null);

        $this->submitResult($topUp)->assertOk()->assertJsonPath('top_up.status', 'failed');

        $reversal = $this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/reversals');
        $this->assertSame('150.00', $reversal['reversalInformation']['amountDetails']['totalAmount']);
        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/captures'));
    }

    public function test_a_real_sandbox_answer_is_understood(): void
    {
        // Shape of GET /tss/v2/transactions/{id} on apitest.cybersource.com (2026-11-19): no
        // applicationInformation.status, ECI "5", amount "200"; the UC result JWT is not "AUTHORIZED".
        config(['services.cybersource.capture' => false]);
        $topUp = $this->createdTopUp(200);
        $this->transport->transactions[self::PAYMENT_ID] = $this->realTransaction($topUp, authRCode: '1', eci: '5', cavv: 'AJkBBkhgQQAAAE4gSEJydQAAAAA=');

        $this->submitResult($topUp, status: 'COMPLETED')->assertOk()->assertJsonPath('top_up.status', 'paid');

        $this->assertSame('05', $topUp->fresh()->raw_details['eci']);
        $this->assertSame('card', $topUp->fresh()->channel);
        $this->assertSame('visa', $topUp->fresh()->card_brand);
        $this->assertSame('2701', $topUp->fresh()->card_last4);
        $credit = WalletTransaction::query()->where('type', 'top_up')->sole();
        $this->assertSame('Card Visa •••• 2701 (Victoriabank)', $credit->meta['channel_label']);
        $this->assertNotNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/captures'));
        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/reversals'));
    }

    public function test_a_google_pay_payment_with_a_device_cryptogram_is_credited(): void
    {
        config(['services.cybersource.capture' => false]);
        $topUp = $this->createdTopUp(200);
        $tx = $this->realTransaction($topUp, authRCode: '1', eci: '7', cavv: null);
        $tx['processingInformation']['paymentSolution'] = '012';
        $this->transport->transactions[self::PAYMENT_ID] = $tx;

        $this->submitResult($topUp, status: 'COMPLETED')->assertOk()->assertJsonPath('top_up.status', 'paid');

        $this->assertSame('google_pay', $topUp->fresh()->raw_details['wallet']);
        $this->assertSame('google_pay', $topUp->fresh()->channel);
        $this->assertSame('wallet_cryptogram', $topUp->fresh()->raw_details['evidence_by']);
    }

    public function test_wallet_payments_are_reversed_when_the_bank_does_not_accept_the_cryptogram(): void
    {
        config(['services.cybersource.capture' => false, 'services.cybersource.wallet_cryptogram_as_3ds' => false]);
        $topUp = $this->createdTopUp(200);
        $tx = $this->realTransaction($topUp, authRCode: '1', eci: '7', cavv: null);
        $tx['processingInformation']['paymentSolution'] = '001';
        $this->transport->transactions[self::PAYMENT_ID] = $tx;

        $this->submitResult($topUp, status: 'COMPLETED')->assertOk()->assertJsonPath('top_up.status', 'failed');

        $this->assertNotNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/reversals'));
    }

    public function test_a_real_sandbox_decline_fails_without_release(): void
    {
        config(['services.cybersource.capture' => false]);
        $topUp = $this->createdTopUp(200);
        $this->transport->transactions[self::PAYMENT_ID] = $this->realTransaction($topUp, authRCode: '0', eci: '5', cavv: 'AJkBBkhgQQAAAE4gSEJydQAAAAA=');

        $this->submitResult($topUp, status: 'COMPLETED')->assertOk()->assertJsonPath('top_up.status', 'failed');

        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/reversals'));
    }

    public function test_a_real_sandbox_answer_without_3ds_is_reversed(): void
    {
        config(['services.cybersource.capture' => false]);
        $topUp = $this->createdTopUp(200);
        $this->transport->transactions[self::PAYMENT_ID] = $this->realTransaction($topUp, authRCode: '1', eci: '7', cavv: null);

        $this->submitResult($topUp, status: 'COMPLETED')->assertOk()->assertJsonPath('top_up.status', 'failed');

        $this->assertNotNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/reversals'));
    }

    public function test_a_payment_without_full_3ds_is_voided_not_credited(): void
    {
        $topUp = $this->createdTopUp(150);
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, '150.00', eci: '07', cavv: null);

        $this->submitResult($topUp)->assertOk()->assertJsonPath('top_up.status', 'failed');

        $this->assertSame('released_without_full_3ds', $topUp->fresh()->provider_status);
        $this->assertSame(0, WalletTransaction::query()->where('type', WalletTransaction::TYPE_TOP_UP)->count());
        $void = $this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/voids');
        $this->assertSame($topUp->provider_reference.'-VD1', $void['clientReferenceInformation']['code']);
    }

    public function test_a_declined_payment_fails_the_top_up(): void
    {
        $topUp = $this->createdTopUp(150);
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, '150.00', status: 'DECLINED', eci: null, cavv: null);

        $this->submitResult($topUp, status: 'DECLINED')->assertOk()->assertJsonPath('top_up.status', 'failed');

        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/voids'));
    }

    public function test_a_result_belonging_to_another_order_is_released(): void
    {
        $topUp = $this->createdTopUp(150);
        $tx = $this->transaction($topUp, '150.00', eci: '05');
        $tx['clientReferenceInformation']['code'] = 'FLM999999999';
        $this->transport->transactions[self::PAYMENT_ID] = $tx;

        $this->submitResult($topUp)->assertOk()->assertJsonPath('top_up.status', 'processing');

        $this->assertSame('result_mismatch', $topUp->fresh()->provider_status);
        $this->assertNull($topUp->fresh()->credited_at);
        $this->assertNotNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/voids'));
    }

    public function test_a_forged_result_is_rejected(): void
    {
        $topUp = $this->createdTopUp(150);
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, '150.00', eci: '05');
        $forger = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        $this->postJson('/api/v1/storefront/wallet/top-ups/'.$topUp->uuid.'/card-result', [
            'result_jwt' => $this->signedJwt(['id' => self::PAYMENT_ID, 'status' => 'AUTHORIZED'], $forger),
        ], $this->auth())->assertUnprocessable()->assertJsonValidationErrors('result_jwt');

        $this->assertNull($topUp->fresh()->credited_at);
    }

    public function test_the_poller_finds_a_payment_whose_result_never_came_back(): void
    {
        $topUp = $this->createdTopUp(150);
        $topUp->forceFill(['created_at' => now()->subMinutes(2)])->save();
        $this->transport->searchResults[$topUp->provider_reference] = [[
            'id' => self::PAYMENT_ID,
            'clientReferenceInformation' => ['code' => $topUp->provider_reference],
            'applicationInformation' => ['applications' => [['name' => 'ics_auth', 'rCode' => '1']]],
        ]];
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, '150.00', eci: '02', type: '002');

        $this->artisan('payments:poll-topups')->assertSuccessful();

        $this->assertSame(PaymentTopUp::STATUS_PAID, $topUp->fresh()->status);
        $this->assertEqualsWithDelta($this->startingBalance + 150, $this->balance(), 0.001);
    }

    public function test_the_poller_abandons_a_session_nobody_paid(): void
    {
        $topUp = $this->createdTopUp(150);
        $topUp->forceFill(['created_at' => now()->subHour()])->save();

        $this->artisan('payments:poll-topups')->assertSuccessful();

        $this->assertSame(PaymentTopUp::STATUS_CANCELED, $topUp->fresh()->status);
        $this->assertSame('session_expired', $topUp->fresh()->provider_status);
    }

    public function test_a_partial_refund_is_sent_on_the_sale_and_debits_the_wallet(): void
    {
        $topUp = $this->paidTopUp(150);

        $refund = app(CyberSourcePaymentService::class)->refundTopUp($topUp, 40, 'Client request');

        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->status);
        $this->assertEqualsWithDelta($this->startingBalance + 110, $this->balance(), 0.001);
        $body = $this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/refunds');
        $this->assertSame($topUp->provider_reference.'-RF1', $body['clientReferenceInformation']['code']);
        $this->assertSame('40.00', $body['orderInformation']['amountDetails']['totalAmount']);

        // Card refunds may be split (unlike MIA).
        app(CyberSourcePaymentService::class)->refundTopUp($topUp->fresh(), 110, 'Rest');
        $this->assertSame(PaymentTopUp::STATUS_REFUNDED, $topUp->fresh()->status);
    }

    public function test_a_refund_with_an_unknown_outcome_is_reconciled_by_reference(): void
    {
        $topUp = $this->paidTopUp(150);
        $this->transport->rejectVoids = true;
        $this->transport->failNext['POST /pts/v2/payments/'.self::PAYMENT_ID.'/refunds'] = true;

        $refund = app(CyberSourcePaymentService::class)->refundTopUp($topUp, 150, 'Client request');
        $this->assertSame(PaymentRefund::STATUS_REQUESTED, $refund->status);

        $this->transport->searchResults[$topUp->provider_reference.'-RF1'] = [[
            'id' => '7690000000000000000099',
            'clientReferenceInformation' => ['code' => $topUp->provider_reference.'-RF1'],
            'applicationInformation' => ['applications' => [['name' => 'ics_credit', 'rCode' => '1']]],
        ]];
        $refund->forceFill(['created_at' => now()->subMinutes(2)])->save();

        $this->artisan('payments:poll-topups')->assertSuccessful();

        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->fresh()->status);
        $this->assertEqualsWithDelta($this->startingBalance, $this->balance(), 0.001);
    }

    public function test_a_signed_webhook_settles_the_payment_through_the_api(): void
    {
        $topUp = $this->createdTopUp(150);
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, '150.00', eci: '05');
        $body = json_encode([
            'eventType' => 'uc.orders.transactionresults',
            'webhookId' => 'wh-1',
            'payload' => ['id' => self::PAYMENT_ID, 'status' => 'AUTHORIZED'],
        ]);

        $this->postWebhook($body, $this->webhookSignature($body))->assertOk();
        $this->postWebhook($body, $this->webhookSignature($body))->assertOk();

        $this->assertSame(PaymentTopUp::STATUS_PAID, $topUp->fresh()->status);
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransaction::TYPE_TOP_UP)->count());
    }

    public function test_a_webhook_with_a_bad_signature_is_rejected(): void
    {
        $topUp = $this->createdTopUp(150);
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, '150.00', eci: '05');
        $body = json_encode(['eventType' => 'uc.orders.transactionresults', 'payload' => ['id' => self::PAYMENT_ID]]);

        $this->postWebhook($body, 't=1;keyId=wh-key-id;sig='.base64_encode(str_repeat('x', 32)))->assertUnauthorized();

        $this->assertNull($topUp->fresh()->credited_at);
    }

    public function test_a_visa_payment_without_xid_is_not_full_3ds_for_the_bank(): void
    {
        config(['services.cybersource.capture' => false]);
        $topUp = $this->createdTopUp(200);
        $this->transport->transactions[self::PAYMENT_ID] = $this->realTransaction($topUp, authRCode: '1', eci: '5', cavv: 'AJkBBkhgQQAAAE4gSEJydQAAAAA=', xid: null);

        $this->submitResult($topUp, status: 'COMPLETED')->assertOk()->assertJsonPath('top_up.status', 'failed');

        $this->assertSame('released_without_full_3ds', $topUp->fresh()->provider_status);
        $this->assertNotNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/reversals'));
    }

    public function test_a_mastercard_payment_needs_no_xid(): void
    {
        $topUp = $this->createdTopUp(150);
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, '150.00', eci: '02', type: '002', xid: null);

        $this->submitResult($topUp)->assertOk()->assertJsonPath('top_up.status', 'paid');
    }

    public function test_attempted_3ds_is_no_longer_accepted(): void
    {
        config(['services.cybersource.accept_attempted_3ds' => false]);
        $topUp = $this->createdTopUp(150);
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, '150.00', eci: '06');

        $this->submitResult($topUp)->assertOk()->assertJsonPath('top_up.status', 'failed');
    }

    // ---------------------------------------------------------------- saved cards (scenario B, CIT only)

    public function test_saving_a_card_is_one_sale_with_3ds_and_token_create(): void
    {
        $response = $this->createTopUp(150, [], ['save_card' => true])
            ->assertCreated()
            ->assertJsonPath('top_up.card_session.stage', 'pay')
            ->assertJsonPath('top_up.card_session.flow', 'add_card');
        $topUp = PaymentTopUp::query()->where('uuid', $response->json('top_up.id'))->sole();
        $card = SavedPaymentCard::query()->sole();
        $this->assertSame(SavedPaymentCard::STATUS_PENDING, $card->status);

        // Victoriabank 2026-12-09: one request - the real amount, authorization + capture, 3-D Secure, TOKEN_CREATE.
        $session = $this->transport->lastRequest('POST', '/uc/v1/sessions');
        $this->assertSame('150.00', $session['data']['orderInformation']['amountDetails']['totalAmount']);
        $this->assertSame('MDL', $session['data']['orderInformation']['amountDetails']['currency']);
        $this->assertSame('CAPTURE', $session['completeMandate']['type']);
        $this->assertSame('3DS', $session['completeMandate']['consumerAuthentication']);
        $this->assertTrue($session['completeMandate']['tms']['tokenCreate']);
        $this->assertSame(['customer', 'paymentInstrument', 'instrumentIdentifier'], $session['completeMandate']['tms']['tokenTypes']);
        $this->assertSame(['PANENTRY'], $session['allowedPaymentTypes']);
        $this->assertTrue($session['data']['processingInformation']['authorizationOptions']['initiator']['credentialStoredOnFile']);
        $this->assertSame($topUp->provider_reference, $session['data']['clientReferenceInformation']['code']);

        $tx = $this->transaction($topUp, '150.00', eci: '05');
        $tx['paymentInformation'] = ['card' => ['suffix' => '2503', 'expirationMonth' => '12', 'expirationYear' => '2029', 'type' => '001']];
        $tx['tokenInformation'] = [
            'customer' => ['id' => self::CUSTOMER_ID],
            'paymentInstrument' => ['id' => self::INSTRUMENT_ID],
            'instrumentIdentifier' => ['id' => '7032140000060772503', 'state' => 'ACTIVE'],
        ];
        $this->transport->transactions[self::PAYMENT_ID] = $tx;

        $this->submitResult($topUp)->assertOk()->assertJsonPath('top_up.status', 'paid');

        $card->refresh();
        $this->assertSame(SavedPaymentCard::STATUS_ACTIVE, $card->status);
        $this->assertSame(self::CUSTOMER_ID, $card->customer_id);
        $this->assertSame(self::INSTRUMENT_ID, $card->payment_instrument_id);
        $this->assertSame('2503', $card->card_last4);
        $this->assertSame('016153570198200', $card->raw['network_transaction_id']);
        $this->assertSame($card->id, $topUp->fresh()->saved_payment_card_id);

        // Nothing else at the bank: no 0.00 verification, no separate payment, no separate capture.
        $this->assertSame(1, count(array_filter($this->transport->requests, fn ($r) => $r[0] === 'POST' && $r[1] === '/uc/v1/sessions')));
        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments'));
        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/captures'));
        $this->assertNull($this->transport->lastRequest('POST', '/risk/v1/authentication-setups'));
        $this->assertEqualsWithDelta($this->startingBalance + 150, $this->balance(), 0.001);
    }

    public function test_a_declined_first_payment_saves_no_card(): void
    {
        $topUp = PaymentTopUp::query()->where('uuid', $this->createTopUp(150, [], ['save_card' => true])->json('top_up.id'))->sole();
        $card = SavedPaymentCard::query()->sole();
        $tx = $this->transaction($topUp, '150.00', status: 'DECLINED', eci: null, cavv: null);
        $tx['errorInformation'] = ['reason' => 'PROCESSOR_DECLINED'];
        $this->transport->transactions[self::PAYMENT_ID] = $tx;

        $this->submitResult($topUp, 'DECLINED')->assertOk()->assertJsonPath('top_up.status', 'failed');

        $this->assertSame(SavedPaymentCard::STATUS_FAILED, $card->fresh()->status);
        $this->assertEqualsWithDelta($this->startingBalance, $this->balance(), 0.001);
    }

    public function test_a_later_top_up_charges_the_saved_card_in_one_merchant_initiated_sale(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->activeCard(self::INSTRUMENT_ID, '2503', default: true);
        $card = $this->activeCard('9B1F0000000000000000000000000002', '2151', default: false, type: '002');

        $response = $this->createTopUp(80, [], ['saved_card_id' => $card->uuid])
            ->assertCreated()
            ->assertJsonPath('top_up.status', 'processing')
            ->assertJsonPath('top_up.card_session', null);
        $topUp = PaymentTopUp::query()->where('uuid', $response->json('top_up.id'))->sole();
        $this->assertSame($card->id, $topUp->saved_payment_card_id);

        // As in the bank's reference request: tokens, capture true, merchant-initiated with the stored credential.
        $charge = $this->transport->lastRequest('POST', '/pts/v2/payments');
        $this->assertSame($topUp->provider_reference, $charge['clientReferenceInformation']['code']);
        $this->assertTrue($charge['processingInformation']['capture']);
        $this->assertSame('recurring', $charge['processingInformation']['commerceIndicator']);
        $initiator = $charge['processingInformation']['authorizationOptions']['initiator'];
        $this->assertSame('merchant', $initiator['type']);
        $this->assertTrue($initiator['storedCredentialUsed']);
        $this->assertSame('016153570198200', $initiator['merchantInitiatedTransaction']['previousTransactionId']);
        $this->assertSame($card->payment_instrument_id, $charge['paymentInformation']['paymentInstrument']['id']);
        $this->assertSame(['totalAmount' => '80.00', 'currency' => 'MDL'], $charge['orderInformation']['amountDetails']);
        $this->assertArrayNotHasKey('card', $charge['paymentInformation']);
        $this->assertArrayNotHasKey('consumerAuthenticationInformation', $charge);

        // No form (no CVV), no 3-D Secure, no separate capture, no change of the default card.
        $this->assertNull($this->transport->lastRequest('POST', '/uc/v1/sessions'));
        $this->assertNull($this->transport->lastRequest('POST', '/risk/v1/authentication-setups'));
        $this->assertNull($this->transport->lastRequest('PATCH', '/tms/v2/customers/'.self::CUSTOMER_ID.'/payment-instruments/'.$card->payment_instrument_id));

        // Confirmed through the transaction like every payment; no 3-D Secure is expected on a MIT.
        // Real sandbox answer of a sale (2026-12-09): the top-level status is the capture's (PENDING until
        // the batch); the authorization result is in ics_auth.
        $tx = $this->transaction($topUp, '80.00', eci: null, cavv: null, type: '002');
        $tx['applicationInformation'] = ['status' => 'PENDING', 'reasonCode' => 100, 'applications' => [
            ['name' => 'ics_auth', 'reasonCode' => '100', 'rCode' => '1', 'rFlag' => 'SOK'],
            ['name' => 'ics_bill', 'status' => 'PENDING', 'reasonCode' => '100', 'rCode' => '1', 'rFlag' => 'SOK'],
        ]];
        $tx['errorInformation'] = ['message' => 'Request was processed successfully.'];
        $tx['paymentInformation'] = ['paymentInstrument' => ['id' => $card->payment_instrument_id], 'customer' => ['customerId' => self::CUSTOMER_ID]];
        $this->transport->transactions[self::PAYMENT_ID] = $tx;
        $this->travel(10)->seconds();
        $this->getJson('/api/v1/storefront/wallet/top-ups/'.$topUp->uuid, $this->auth())
            ->assertOk()->assertJsonPath('top_up.status', 'paid');

        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/captures'));
        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments/'.self::PAYMENT_ID.'/voids'));
        $this->assertSame(1, count(array_filter($this->transport->requests, fn ($r) => $r[0] === 'POST' && $r[1] === '/pts/v2/payments')));
        $this->assertEqualsWithDelta($this->startingBalance + 80, $this->balance(), 0.001);
        $this->assertNotNull($card->fresh()->last_used_at);
    }

    public function test_a_card_saved_before_the_change_reads_its_ntid_from_the_verification(): void
    {
        $card = $this->activeCard(self::INSTRUMENT_ID, '2503', default: true, ntid: null);
        $card->forceFill(['verification_id' => self::VERIFICATION_ID])->save();
        $this->transport->transactions[self::VERIFICATION_ID] = $this->verification($card->provider_reference);

        $this->createTopUp(30, [], ['saved_card_id' => $card->uuid])->assertCreated();

        $charge = $this->transport->lastRequest('POST', '/pts/v2/payments');
        $this->assertSame('016153570198200', $charge['processingInformation']['authorizationOptions']['initiator']['merchantInitiatedTransaction']['previousTransactionId']);
        $this->assertSame('016153570198200', $card->fresh()->raw['network_transaction_id']);
    }

    public function test_a_mastercard_saved_card_is_charged_with_its_trace_id(): void
    {
        // Sandbox 2026-12-11: Mastercard's network transaction ID is a trace ID (MMDD + 9 characters),
        // padded with spaces - not 15 digits like Visa's.
        $card = $this->activeCard('9B1F0000000000000000000000000002', '2235', default: true, type: '002', ntid: null);
        $card->forceFill(['verification_id' => self::VERIFICATION_ID])->save();
        $tx = $this->verification($card->provider_reference);
        $tx['processorInformation'] = ['networkTransactionId' => '1211MCC014091  ', 'responseCode' => '00'];
        $this->transport->transactions[self::VERIFICATION_ID] = $tx;

        $this->createTopUp(30, [], ['saved_card_id' => $card->uuid])->assertCreated();

        $charge = $this->transport->lastRequest('POST', '/pts/v2/payments');
        $mit = $charge['processingInformation']['authorizationOptions']['initiator']['merchantInitiatedTransaction'];
        $this->assertSame('1211MCC014091', $mit['previousTransactionId']);
        $this->assertSame('recurring', $charge['processingInformation']['commerceIndicator']);
        $this->assertSame('1211MCC014091', $card->fresh()->raw['network_transaction_id']);
    }

    public function test_a_saved_card_without_any_ntid_is_not_charged(): void
    {
        $card = $this->activeCard(self::INSTRUMENT_ID, '2503', default: true, ntid: null);

        $this->createTopUp(30, [], ['saved_card_id' => $card->uuid])->assertUnprocessable()->assertJsonValidationErrors('saved_card_id');

        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments'));
    }

    public function test_a_declined_saved_card_charge_fails_without_crediting(): void
    {
        $card = $this->activeCard(self::INSTRUMENT_ID, '2503', default: true);
        $this->transport->tokenPaymentAnswer = ['id' => '7690095163406343404807', 'status' => 'DECLINED', 'errorInformation' => ['reason' => 'INSUFFICIENT_FUND']];

        $response = $this->createTopUp(50, [], ['saved_card_id' => $card->uuid])
            ->assertCreated()
            ->assertJsonPath('top_up.status', 'failed');

        $topUp = PaymentTopUp::query()->where('uuid', $response->json('top_up.id'))->sole();
        $this->assertSame('declined:INSUFFICIENT_FUND', $topUp->provider_status);
        $this->assertNull($this->transport->lastRequest('POST', '/pts/v2/payments/7690095163406343404807/captures'));
        $this->assertEqualsWithDelta($this->startingBalance, $this->balance(), 0.001);
    }

    public function test_someone_elses_card_cannot_be_used_or_deleted(): void
    {
        $other = User::query()->create([
            'name' => 'Alt Client', 'email' => 'other-card@example.com', 'password' => 'password',
            'preferred_locale' => 'ro', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $card = $this->activeCard(self::INSTRUMENT_ID, '2503', default: true, user: $other);

        $this->createTopUp(80, [], ['saved_card_id' => $card->uuid])->assertUnprocessable()->assertJsonValidationErrors('saved_card_id');
        $this->deleteJson('/api/v1/storefront/wallet/cards/'.$card->uuid, [], $this->auth())->assertNotFound();
        $this->assertSame(SavedPaymentCard::STATUS_ACTIVE, $card->fresh()->status);
    }

    public function test_deleting_the_default_card_hands_the_default_on_and_deletes_the_token(): void
    {
        $first = $this->activeCard(self::INSTRUMENT_ID, '2503', default: true);
        $second = $this->activeCard('9B1F0000000000000000000000000002', '2151', default: false, type: '002');

        $this->deleteJson('/api/v1/storefront/wallet/cards/'.$first->uuid, [], $this->auth())
            ->assertOk()
            ->assertJsonCount(1, 'cards')
            ->assertJsonPath('cards.0.id', $second->uuid)
            ->assertJsonPath('cards.0.is_default', true);

        $this->assertNotNull($this->transport->lastRequest('PATCH', '/tms/v2/customers/'.self::CUSTOMER_ID.'/payment-instruments/'.$second->payment_instrument_id));
        $this->assertNotNull($this->transport->lastRequest('DELETE', '/tms/v2/customers/'.self::CUSTOMER_ID.'/payment-instruments/'.self::INSTRUMENT_ID));
        $this->assertSame(SavedPaymentCard::STATUS_DELETED, $first->fresh()->status);
    }

    public function test_a_card_is_kept_when_cybersource_refuses_to_delete_it(): void
    {
        $card = $this->activeCard(self::INSTRUMENT_ID, '2503', default: true);
        $this->transport->failDeletes = true;

        $this->deleteJson('/api/v1/storefront/wallet/cards/'.$card->uuid, [], $this->auth())->assertUnprocessable();

        $this->assertSame(SavedPaymentCard::STATUS_ACTIVE, $card->fresh()->status);
    }

    public function test_deleting_the_account_deletes_the_tms_customer(): void
    {
        $card = $this->activeCard(self::INSTRUMENT_ID, '2503', default: true);

        app(\App\Services\AccountDeletionService::class)->delete($this->user->fresh(), 'test');

        $this->assertNotNull($this->transport->lastRequest('DELETE', '/tms/v2/customers/'.self::CUSTOMER_ID));
        $this->assertSame(SavedPaymentCard::STATUS_DELETED, $card->fresh()->status);
    }

    public function test_a_paid_top_up_emails_the_receipt_once(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        config(['services.cybersource.capture' => false]);
        $topUp = $this->paidTopUp(150);
        $this->submitResult($topUp)->assertOk();

        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\PaymentReceiptMail::class, 1);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\PaymentReceiptMail::class, function (\App\Mail\PaymentReceiptMail $mail) use ($topUp): bool {
            return $mail->hasTo('buyer-card@example.com')
                && $mail->receipt['amount'] === '150.00'
                && $mail->receipt['currency'] === 'MDL'
                && $mail->receipt['transaction_id'] === self::PAYMENT_ID
                && $mail->receipt['reference'] === $topUp->provider_reference
                && $mail->receipt['rrn'] === '602115262637';
        });
        $this->assertNotNull($topUp->fresh()->raw_details['receipt_sent_at'] ?? null);

        $html = (new \App\Mail\PaymentReceiptMail(app(\App\Services\Payments\PaymentReceiptService::class)->receipt($topUp->fresh())))->render();
        $this->assertStringContainsString('150.00 MDL', $html);
        $this->assertStringContainsString($topUp->provider_reference, $html);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\PaymentReceiptMail::class, function (\App\Mail\PaymentReceiptMail $mail): bool {
            $attachments = $mail->attachments();

            return count($attachments) === 1 && str_starts_with((string) $mail->pdf, '%PDF') && str_ends_with($mail->pdfName, '.pdf');
        });
    }

    public function test_the_customer_downloads_the_receipt_pdf_only_for_their_own_paid_top_up(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        config(['services.cybersource.capture' => false]);
        $topUp = $this->paidTopUp(150);

        $response = $this->get('/api/v1/storefront/wallet/top-ups/'.$topUp->uuid.'/receipt', $this->auth());
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('bon-plata-'.$topUp->provider_reference.'.pdf', (string) $response->headers->get('Content-Disposition'));

        $pending = $this->createdTopUp(40);
        $this->getJson('/api/v1/storefront/wallet/top-ups/'.$pending->uuid.'/receipt', $this->auth())->assertNotFound();

        $other = \App\Models\User::factory()->create();
        $topUp->forceFill(['user_id' => $other->id])->save();
        $this->getJson('/api/v1/storefront/wallet/top-ups/'.$topUp->uuid.'/receipt', $this->auth())->assertForbidden();
    }

    public function test_every_call_is_kept_redacted_and_exported_as_a_bank_test_case(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        config(['services.cybersource.capture' => false]);
        $topUp = $this->paidTopUp(150);

        $events = \App\Models\CyberSourceApiEvent::query()->where('payment_top_up_id', $topUp->id)->orderBy('id')->get();
        $this->assertSame(
            ['POST /uc/v1/sessions', 'GET /tss/v2/transactions/'.self::PAYMENT_ID, 'POST /uc/browser-result', 'POST /pts/v2/payments/'.self::PAYMENT_ID.'/captures', 'POST /mail/payment-receipt'],
            $events->map(fn ($e): string => $e->http_method.' '.$e->path)->unique()->values()->all(),
        );
        $this->assertSame('capture-1', $events->firstWhere('path', '/pts/v2/payments/'.self::PAYMENT_ID.'/captures')->request_id);

        // Nothing personal, no cryptogram, no JWT in the evidence.
        $all = json_encode($events->map->only(['request', 'response'])->all());
        $this->assertStringNotContainsString('buyer-card@example.com', $all);
        $this->assertStringNotContainsString('Popescu', $all);
        $this->assertStringNotContainsString('AAABBEg0VhI0VniQEjRWAAAAAAA=', $all);
        $this->assertStringNotContainsString('eyJ', $all);

        // Next day: the batch has sent the capture to clearing.
        $this->transport->transactions['capture-1'] = [
            'id' => 'capture-1',
            'clientReferenceInformation' => ['code' => $topUp->provider_reference.'-CP1'],
            'applicationInformation' => ['status' => 'TRANSMITTED', 'applications' => [['name' => 'ics_bill', 'status' => 'TRANSMITTED', 'rCode' => '1']]],
        ];
        $this->artisan('payments:track-captures')->assertSuccessful();
        $this->assertSame('TRANSMITTED', $topUp->fresh()->raw_details['capture_status']);
        $this->assertSame([], app(\App\Services\Payments\CyberSource\CaptureTrackingService::class)->candidates()->all());

        $dir = sys_get_temp_dir().'/bank-evidence-'.uniqid();
        $this->artisan('payments:evidence', ['top-up' => $topUp->provider_reference, '--case' => 'T-UC-01', '--number' => 1, '--out' => $dir])->assertSuccessful();
        $file = json_decode((string) file_get_contents($dir.'/scenario-01.json'), true);

        $this->assertSame('T-UC-01', $file['case']);
        $this->assertSame(['auth_request_id' => self::PAYMENT_ID, 'capture_request_id' => 'capture-1'], $file['bankIDs']);
        $this->assertSame('TRANSMITTED', $file['state']['capture_status']);
        $this->assertSame('transmitted', $file['state']['capture_state']);
        $this->assertSame(1, $file['receipt_count']);
        $this->assertSame('VERIFIED_TEST_PAYMENT', $file['case_status']);
        $this->assertContains('GET /tss/v2/transactions/capture-1', array_map(fn ($e) => $e['http_method'].' '.$e['path'], $file['evidence_events']));
    }

    public function test_a_capture_not_transmitted_after_36_hours_is_an_issue(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        config(['services.cybersource.capture' => false]);
        $topUp = $this->paidTopUp(150);
        $topUp->forceFill(['credited_at' => now()->subHours(40)])->save();

        $titles = app(\App\Services\Payments\PaymentHealthService::class)->issues()->pluck('title')->all();

        $this->assertContains('Capture netransmis în clearing > 36 h', $titles);
    }

    private function activeCard(string $instrumentId, string $last4, bool $default, string $type = '001', ?User $user = null, ?string $ntid = '016153570198200'): SavedPaymentCard
    {
        return SavedPaymentCard::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => ($user ?? $this->user)->id,
            'provider' => 'cybersource',
            'status' => SavedPaymentCard::STATUS_ACTIVE,
            'provider_reference' => 'FLM-AV-'.$instrumentId,
            'customer_id' => self::CUSTOMER_ID,
            'payment_instrument_id' => $instrumentId,
            'card_brand' => $type === '002' ? 'mastercard' : 'visa',
            'card_last4' => $last4,
            'expiration_month' => '12',
            'expiration_year' => '2029',
            'is_default' => $default,
            'verified_at' => now(),
            'raw' => $ntid !== null ? ['network_transaction_id' => $ntid] : null,
        ]);
    }

    /** GET /tss/v2/transactions/{id} of an approved 0.00 Account Verification with TOKEN_CREATE. */
    private function verification(string $reference): array
    {
        return [
            'id' => self::VERIFICATION_ID,
            'clientReferenceInformation' => ['code' => $reference],
            'applicationInformation' => ['status' => 'AUTHORIZED'],
            'orderInformation' => ['amountDetails' => ['totalAmount' => '0.00', 'authorizedAmount' => '0.00', 'currency' => 'MDL']],
            'paymentAccountInformation' => ['card' => ['type' => '001']],
            'paymentInformation' => ['card' => ['suffix' => '2503', 'expirationMonth' => '12', 'expirationYear' => '2029', 'type' => '001']],
            'tokenInformation' => [
                'customer' => ['id' => self::CUSTOMER_ID],
                'paymentInstrument' => ['id' => self::INSTRUMENT_ID],
                'instrumentIdentifier' => ['id' => '7032140000060772503', 'state' => 'ACTIVE'],
            ],
            'processorInformation' => ['networkTransactionId' => '016153570198200', 'responseCode' => '00'],
        ];
    }

    private function createTopUp(float $amount, array $headers = [], array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/storefront/wallet/top-ups', [
            ...$extra,
            'method' => 'card',
            'amount' => $amount,
            'billing_address' => [
                'full_name' => 'Ion Popescu', 'country_code' => 'MD', 'city' => 'Chișinău',
                'postal_code' => 'MD-2004', 'address_line1' => 'str. 31 August 1989, nr. 141',
            ],
        ], [...$this->auth(), ...$headers]);
    }

    private function createdTopUp(float $amount): PaymentTopUp
    {
        $uuid = $this->createTopUp($amount)->assertCreated()->json('top_up.id');

        return PaymentTopUp::query()->where('uuid', $uuid)->sole();
    }

    private function paidTopUp(float $amount): PaymentTopUp
    {
        $topUp = $this->createdTopUp($amount);
        $this->transport->transactions[self::PAYMENT_ID] = $this->transaction($topUp, number_format($amount, 2, '.', ''), eci: '05');
        $this->submitResult($topUp)->assertOk()->assertJsonPath('top_up.status', 'paid');

        return $topUp->fresh();
    }

    private function submitResult(PaymentTopUp $topUp, string $status = 'AUTHORIZED'): TestResponse
    {
        return $this->postJson('/api/v1/storefront/wallet/top-ups/'.$topUp->uuid.'/card-result', [
            'result_jwt' => $this->signedJwt(['id' => self::PAYMENT_ID, 'status' => $status, 'outcome' => $status]),
        ], $this->auth());
    }

    private function transaction(PaymentTopUp $topUp, string $amount, string $status = 'AUTHORIZED', ?string $eci = '05', ?string $cavv = 'AAABBEg0VhI0VniQEjRWAAAAAAA=', string $type = '001', ?string $xid = 'default'): array
    {
        $xid = $xid === 'default' ? ($cavv !== null ? 'MDAwMDAwMDAwMDAwMDAwMDAwMDA=' : null) : $xid;

        return [
            'id' => self::PAYMENT_ID,
            'clientReferenceInformation' => ['code' => $topUp->provider_reference],
            'applicationInformation' => ['status' => $status],
            'orderInformation' => ['amountDetails' => ['totalAmount' => $amount, 'authorizedAmount' => $amount, 'currency' => 'MDL']],
            'consumerAuthenticationInformation' => array_filter(['eciRaw' => $eci, 'cavv' => $cavv, 'xid' => $xid]),
            'paymentAccountInformation' => ['card' => ['type' => $type]],
            'processorInformation' => ['retrievalReferenceNumber' => '602115262637', 'networkTransactionId' => '016153570198200'],
        ];
    }

    private function realTransaction(PaymentTopUp $topUp, string $authRCode, string $eci, ?string $cavv, ?string $xid = 'default'): array
    {
        $xid = $xid === 'default' ? ($cavv !== null ? 'MDAwMDAwMDAwMDAwMDAwMDAwMDA=' : null) : $xid;

        return [
            'id' => self::PAYMENT_ID,
            'applicationInformation' => [
                'reasonCode' => $authRCode === '1' ? 100 : 203,
                'applications' => [
                    ['name' => 'ics_auth', 'reasonCode' => $authRCode === '1' ? '100' : '203', 'rCode' => $authRCode, 'rFlag' => $authRCode === '1' ? 'SOK' : 'DCARDREFUSED'],
                    ['name' => 'ics_pa_enroll', 'reasonCode' => '100', 'rCode' => '1', 'rFlag' => 'SOK'],
                ],
            ],
            'clientReferenceInformation' => ['code' => $topUp->provider_reference, 'applicationName' => 'unifiedCheckout'],
            'consumerAuthenticationInformation' => array_filter(['eciRaw' => $eci, 'cavv' => $cavv, 'xid' => $xid, 'paSpecificationVersion' => '2.2.0']),
            'orderInformation' => ['amountDetails' => ['totalAmount' => '200', 'currency' => 'MDL', 'authorizedAmount' => '200']],
            'paymentInformation' => ['card' => ['type' => '001', 'suffix' => '2701']],
            'processingInformation' => ['commerceIndicator' => '5', 'commerceIndicatorLabel' => 'vbv'],
            'processorInformation' => ['networkTransactionId' => '016153570198200', 'retrievalReferenceNumber' => '632312658331', 'responseCode' => '00'],
        ];
    }

    private function signedJwt(array $payload, $key = null): string
    {
        $header = $this->b64url(json_encode(['alg' => 'RS256', 'kid' => self::KID, 'typ' => 'JWT']));
        $body = $this->b64url(json_encode($payload));
        openssl_sign($header.'.'.$body, $signature, $key ?? $this->cyberSourceKey, OPENSSL_ALGO_SHA256);

        return $header.'.'.$body.'.'.$this->b64url($signature);
    }

    private function webhookSignature(string $body): string
    {
        $t = (string) time();
        $sig = base64_encode(hash_hmac('sha256', $t.'.'.$body, str_repeat('k', 32), true));

        return "t={$t};keyId=wh-key-id;sig={$sig}";
    }

    private function postWebhook(string $body, string $signature): TestResponse
    {
        return $this->call('POST', '/api/v1/webhooks/cybersource', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_V_C_SIGNATURE' => $signature,
        ], $body);
    }

    private function b64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function balance(): float
    {
        return (float) $this->user->wallet()->first()->balance_amount;
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.$this->token];
    }
}

/** Stands in for apitest.cybersource.com; records every request it receives. */
class FakeCyberSourceTransport implements Transport
{
    /** @var array<int, array{0: string, 1: string, 2: ?array}> */
    public array $requests = [];

    /** @var array<string, array> */
    public array $transactions = [];

    /** @var array<string, array<int, array>> */
    public array $searchResults = [];

    /** @var array<string, bool> "METHOD path" => throw UnknownStatusException once */
    public array $failNext = [];

    /** true: the payment was already settled, so CyberSource refuses voids. */
    public bool $rejectVoids = false;

    /** true: TMS refuses DELETE of payment instruments. */
    public bool $failDeletes = false;

    /** true: the saved-card authorization asks for a 3-D Secure challenge. */
    public bool $tokenChallenge = false;

    /** Answer of a saved-card authorization (default: AUTHORIZED). */
    public ?array $tokenPaymentAnswer = null;

    public function __construct(private string $base, private string $sessionJwt) {}

    public function baseUrl(): string
    {
        return $this->base;
    }

    public function request(string $method, string $path, ?array $body = null): array
    {
        $this->requests[] = [$method, $path, $body];

        if ($this->failNext[$method.' '.$path] ?? false) {
            unset($this->failNext[$method.' '.$path]);

            throw new UnknownStatusException("timeout $method $path");
        }

        if ($method === 'POST' && $path === '/uc/v1/sessions') {
            return [201, $this->sessionJwt];
        }

        if ($method === 'GET' && str_starts_with($path, '/tss/v2/transactions/')) {
            $id = substr($path, strlen('/tss/v2/transactions/'));

            return isset($this->transactions[$id]) ? [200, $this->transactions[$id]] : [404, ['reason' => 'NOT_FOUND']];
        }

        if ($method === 'POST' && $path === '/tss/v2/searches') {
            preg_match('/clientReferenceInformation\.code:([A-Za-z0-9-]+)/', (string) ($body['query'] ?? ''), $match);
            $found = $this->searchResults[$match[1] ?? ''] ?? [];

            return [201, ['count' => count($found), '_embedded' => ['transactionSummaries' => $found]]];
        }

        if ($method === 'POST' && str_ends_with($path, '/voids')) {
            return $this->rejectVoids
                ? [400, ['status' => 'INVALID_REQUEST', 'reason' => 'NOT_VOIDABLE', 'message' => 'The capture has already been settled']]
                : [201, ['id' => 'void-1', 'status' => 'VOIDED']];
        }

        if ($method === 'POST' && str_ends_with($path, '/reversals')) {
            return [201, ['id' => 'rev-1', 'status' => 'REVERSED']];
        }

        if ($method === 'POST' && str_ends_with($path, '/refunds')) {
            return [201, ['id' => 'refund-'.count($this->requests), 'status' => 'PENDING']];
        }

        if ($method === 'POST' && $path === '/risk/v1/authentication-setups') {
            return [201, ['id' => 'setup-1', 'status' => 'COMPLETED', 'consumerAuthenticationInformation' => [
                'accessToken' => 'ddc-access-token',
                'deviceDataCollectionUrl' => 'https://centinelapistag.cardinalcommerce.com/V1/Cruise/Collect',
                'referenceId' => 'ref-ddc-1',
            ]]];
        }

        if ($method === 'POST' && $path === '/pts/v2/payments') {
            $actions = (array) ($body['processingInformation']['actionList'] ?? []);
            if (in_array('CONSUMER_AUTHENTICATION', $actions, true) && $this->tokenChallenge) {
                return [201, ['id' => 'enroll-1', 'status' => 'PENDING_AUTHENTICATION', 'errorInformation' => ['reason' => 'CONSUMER_AUTHENTICATION_REQUIRED'],
                    'consumerAuthenticationInformation' => [
                        'stepUpUrl' => 'https://centinelapistag.cardinalcommerce.com/V2/Cruise/StepUp',
                        'accessToken' => 'step-up-token',
                        'authenticationTransactionId' => 'auth-tx-1',
                    ]]];
            }

            return [201, $this->tokenPaymentAnswer ?? ['id' => '7690095163406343404806', 'status' => 'AUTHORIZED',
                'clientReferenceInformation' => ['code' => $body['clientReferenceInformation']['code'] ?? null]]];
        }

        if ($method === 'POST' && str_ends_with($path, '/captures')) {
            return [201, ['id' => 'capture-1', 'status' => 'PENDING']];
        }

        if (str_starts_with($path, '/tms/v2/customers/')) {
            if ($method === 'DELETE') {
                return $this->failDeletes ? [409, ['errors' => [['type' => 'conflict']]]] : [204, null];
            }

            if ($method === 'PATCH') {
                return [200, ['id' => basename($path), 'default' => true, 'state' => 'ACTIVE']];
            }

            if ($method === 'GET' && str_contains($path, '/payment-instruments/')) {
                return [200, [
                    'id' => basename($path),
                    'default' => true,
                    'state' => 'ACTIVE',
                    'card' => ['expirationMonth' => '12', 'expirationYear' => '2029', 'type' => '001'],
                    '_embedded' => ['instrumentIdentifier' => ['id' => '7032140000060772503', 'card' => ['number' => '400000XXXXXX2503']]],
                ]];
            }
        }

        return [404, ['reason' => 'NOT_FAKED']];
    }

    public function lastRequest(string $method, string $path): ?array
    {
        foreach (array_reverse($this->requests) as [$m, $p, $b]) {
            if ($m === $method && $p === $path) {
                return $b ?? [];
            }
        }

        return null;
    }
}
