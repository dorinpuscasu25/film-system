<?php

namespace App\Services\Payments\CyberSource;

use App\Models\PaymentRefund;
use App\Models\PaymentTopUp;
use App\Models\SavedPaymentCard;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Payments\PaymentReceiptService;
use App\Services\Payments\TopUpPaymentProvider;
use App\Services\Payments\TopUpSettlementService;
use App\Support\PaymentChannel;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Victoriabank\CyberSource\Exception\UnknownStatusException;
use Victoriabank\CyberSource\Exception\VbRuleException;
use Victoriabank\CyberSource\Requests;
use Victoriabank\CyberSource\VbCyberSource;
use Victoriabank\CyberSource\Webhook;

/**
 * Card top-ups through Victoriabank / CyberSource Unified Checkout. Every payment is ONE request at
 * CyberSource with authorization and capture together (a sale: one request ID, authorization and
 * clearing not separated; Victoriabank 2026-12-09):
 *
 *   direct      scenario A: card / Apple Pay / Google Pay, 3-D Secure, nothing stored (uc_session_direct)
 *   add_card    first payment with a new card: Unified Checkout sale + 3-D Secure + TOKEN_CREATE in one
 *               request (uc_session_pay_and_save_card); the tokens and NTID are kept on the saved card
 *   saved_card  later payments: POST /pts/v2/payments from our server with the customer + payment
 *               instrument tokens, capture true, merchant-initiated (commerceIndicator recurring,
 *               storedCredentialUsed, previousTransactionId = NTID of the payment that saved the card);
 *               no form, no CVV, no 3-D Secure
 *
 * Top-ups opened before 2026-12-09 may still be in the old stages (STAGE_ADD_CARD: 0.00 verification,
 * STAGE_TOKEN_3DS: token payment with server-side 3-D Secure); they are finished the old way.
 *
 *   server  POST /uc/v1/sessions (autoProcessing, completeMandate CAPTURE|AUTH + 3DS)   initiateTopUp()
 *   browser VAS.UnifiedCheckout(jwt).createCheckout({autoProcessing:true}).mount()     → result JWT
 *   server  verify RS256 + GET /tss/v2/transactions/{id}, match reference/amount/3DS   submitResult()
 *   webhook uc.orders.transactionresults, then the same confirmation through the API    handleWebhook()
 *   cron    search by reference for sessions whose result never arrived (R10)          pollPendingTopUps()
 *
 * The browser never decides the outcome (R9); a payment without full 3-D Secure, or one that
 * does not belong to this top-up, is voided / reversed instead of credited (R4).
 */
class CyberSourcePaymentService implements TopUpPaymentProvider
{
    /** Unified Checkout sessions live 15 minutes; after that an unpaid top-up is abandoned. */
    public const SESSION_TTL_MINUTES = 15;

    /** How long a saved-card payment may wait for device data or the 3-D Secure challenge. */
    public const TOKEN_3DS_TTL_MINUTES = 20;

    public const FLOW_DIRECT = 'direct';

    public const FLOW_ADD_CARD = 'add_card';

    public const FLOW_SAVED_CARD = 'saved_card';

    public const STAGE_ADD_CARD = 'add_card';

    public const STAGE_PAY = 'pay';

    /**
     * Saved card, paid from our server with its TMS token and 3-D Secure (no Unified Checkout form,
     * so the customer is not asked for the CVV again; Victoriabank 2026-12-03):
     *   POST /risk/v1/authentication-setups → device data collection in a hidden iframe (Cardinal)
     *   POST /pts/v2/payments CONSUMER_AUTHENTICATION → approved, or a challenge in an iframe
     *   challenge → returnUrl (threeDsReturn) → POST /pts/v2/payments VALIDATE_CONSUMER_AUTHENTICATION
     */
    public const STAGE_TOKEN_3DS = 'token_3ds';

    public function __construct(
        protected CyberSourceSdkFactory $sdk,
        protected TopUpSettlementService $settlement,
        protected SavedCardService $cards,
        protected EvidenceRecorder $evidence,
        protected PaymentReceiptService $receipts,
    ) {}

    public function isAvailable(): bool
    {
        return (bool) config('services.cybersource.enabled') && $this->sdk->isConfigured();
    }

    /**
     * $payload['saved_card']: a SavedPaymentCard of this user to pay with (saved_card flow);
     * $payload['save_card'] = true: keep the new card (add_card flow); otherwise a direct payment.
     */
    public function initiateTopUp(User $user, Wallet $wallet, array $payload, Request $request): PaymentTopUp
    {
        if (! $this->isAvailable()) {
            throw ValidationException::withMessages(['method' => ['Plata cu cardul este temporar indisponibilă.']]);
        }

        $savedCard = $payload['saved_card'] ?? null;
        if ($savedCard !== null && (! $savedCard instanceof SavedPaymentCard || (int) $savedCard->user_id !== (int) $user->id || $savedCard->status !== SavedPaymentCard::STATUS_ACTIVE)) {
            throw ValidationException::withMessages(['saved_card_id' => ['Cardul salvat nu mai este disponibil.']]);
        }

        $flow = match (true) {
            $savedCard !== null => self::FLOW_SAVED_CARD,
            (bool) ($payload['save_card'] ?? false) && $this->savedCardsEnabled() => self::FLOW_ADD_CARD,
            default => self::FLOW_DIRECT,
        };

        $amount = round((float) $payload['amount'], 2);
        $currency = strtoupper((string) ($payload['currency'] ?? $wallet->currency ?? Wallet::DEFAULT_CURRENCY));
        $origin = $this->targetOrigin($request);
        // Victoriabank wants authorization and clearing in one request: saving a card and paying with a
        // saved card are always sales; a direct payment follows the config (default: sale too).
        $capture = $flow !== self::FLOW_DIRECT || (bool) config('services.cybersource.capture', true);
        $paymentTypes = $flow === self::FLOW_DIRECT ? (array) config('services.cybersource.payment_types', ['PANENTRY']) : ['PANENTRY'];
        $locale = $this->locale((string) ($payload['locale'] ?? $user->preferred_locale ?? 'ro'));
        $billTo = $this->billTo($user, $payload['billing_address'] ?? null);

        $topUp = PaymentTopUp::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'provider' => PaymentTopUp::PROVIDER_CYBERSOURCE,
            'payment_method' => PaymentTopUp::METHOD_CARD,
            // Card until the confirmation says it was Apple Pay / Google Pay.
            'channel' => PaymentTopUp::CHANNEL_CARD,
            'billing_address_id' => $payload['billing_address_id'] ?? null,
            'saved_payment_card_id' => $savedCard?->id,
            'subscriber_id' => 'user-'.$user->id,
            'amount' => $amount,
            'currency' => $currency,
            'status' => PaymentTopUp::STATUS_PENDING,
            'description' => 'Suplinire cont Filmoteca.md',
            'billing_address' => $payload['billing_address'] ?? null,
            'access_location' => $payload['access_location'] ?? null,
        ]);

        // clientReferenceInformation.code: one per authorization attempt; follow-ons get suffixes (R10).
        // The random tail keeps references unique even when a test database starts its ids over.
        $reference = 'FLM'.str_pad((string) $topUp->id, 9, '0', STR_PAD_LEFT).'-'.strtoupper(Str::random(4));
        $topUp->update([
            'provider_reference' => $reference,
            'raw_request' => [
                'target_origin' => $origin,
                'capture' => $capture,
                'payment_types' => $paymentTypes,
                'flow' => $flow,
                'locale' => $locale,
                'bill_to' => $billTo,
            ],
        ]);

        if ($flow === self::FLOW_ADD_CARD) {
            // The card is saved by the payment itself (TOKEN_CREATE in the same sale): pending until it is paid.
            $card = SavedPaymentCard::query()->create([
                'uuid' => (string) Str::uuid(),
                'user_id' => $user->id,
                'provider' => PaymentTopUp::PROVIDER_CYBERSOURCE,
                'status' => SavedPaymentCard::STATUS_PENDING,
                'provider_reference' => $reference,
            ]);
            $topUp->forceFill(['saved_payment_card_id' => $card->id])->save();

            return $this->openSession($topUp, self::STAGE_PAY, fn (VbCyberSource $vb): array => $vb->createUcPayAndSaveCardSession(
                $origin, $reference, number_format($amount, 2, '.', ''), $billTo, $locale,
            ));
        }

        if ($flow === self::FLOW_SAVED_CARD) {
            return $this->chargeSavedCard($topUp, $savedCard);
        }

        return $this->openSession($topUp, self::STAGE_PAY, fn (VbCyberSource $vb): array => $vb->createUcDirectSession(
            $origin, $reference, number_format($amount, 2, '.', ''), $billTo, $locale, $paymentTypes, $capture,
        ));
    }

    public function savedCardsEnabled(): bool
    {
        return $this->isAvailable() && (bool) config('services.cybersource.saved_cards', true);
    }

    /**
     * Saved card: one POST /pts/v2/payments from our server with the TMS tokens, capture true (sale), merchant-
     * initiated with the stored credential (as in Victoriabank's reference request, 2026-12-09). No form, no CVV,
     * no 3-D Secure. The result is confirmed through GET /tss/v2/transactions like every payment (R9).
     */
    protected function chargeSavedCard(PaymentTopUp $topUp, SavedPaymentCard $card): PaymentTopUp
    {
        $topUp->forceFill([
            'saved_payment_card_id' => $card->id,
            'raw_request' => [...((array) $topUp->raw_request), 'mit' => true, 'capture' => true],
        ])->save();

        $ntid = $this->cards->networkTransactionId($card);
        if ($ntid === null) {
            Log::channel('payments')->error('CyberSource saved card has no network transaction ID', [
                'top_up_uuid' => $topUp->uuid,
                'saved_card_uuid' => $card->uuid,
            ]);
            $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'saved_card_without_ntid'])->save();

            throw ValidationException::withMessages(['saved_card_id' => ['Cardul salvat trebuie adăugat din nou. Plătește cu cardul introdus manual și bifează „Salvează cardul”.']]);
        }

        $topUp->forceFill(['status' => PaymentTopUp::STATUS_PROCESSING, 'provider_status' => 'charging'])->save();

        try {
            $result = $this->vb($topUp->currency)->chargeStoredCard(
                (string) $topUp->provider_reference,
                (string) $card->customer_id,
                (string) $card->payment_instrument_id,
                number_format((float) $topUp->amount, 2, '.', ''),
                null,
                'recurring',
                $ntid,
                $card->card_brand,
                null,
                true,
            );
        } catch (UnknownStatusException $exception) {
            // May have gone through: the poller finds it by reference (R10), never a second attempt.
            $this->markConfirming($topUp, 'charge_unknown');

            return $topUp->fresh();
        } catch (\Throwable $exception) {
            Log::channel('payments')->error('CyberSource saved-card charge refused before sending', [
                'top_up_uuid' => $topUp->uuid,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
                'violations' => $exception instanceof VbRuleException ? $exception->violations : null,
            ]);
            $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'charge_not_sent'])->save();

            throw ValidationException::withMessages(['payment' => ['Nu am putut iniția plata cu cardul. Încearcă din nou.']]);
        }

        $next = (string) ($result['outcome']['next'] ?? 'UNKNOWN');
        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        $paymentId = is_string($data['id'] ?? null) ? $data['id'] : '';

        Log::channel('payments')->info('CyberSource saved-card charge', [
            'top_up_uuid' => $topUp->uuid,
            'saved_card_uuid' => $card->uuid,
            'http_status' => $result['httpStatus'] ?? null,
            'status' => $data['status'] ?? null,
            'next' => $next,
            'payment_id' => $paymentId,
        ]);

        if ($paymentId !== '' && in_array($next, ['APPROVED', 'REVIEW', 'PARTIAL'], true)) {
            $this->markConfirming($topUp, 'charged', $paymentId);

            return $this->refreshStatus($topUp->fresh(), true);
        }

        $topUp->forceFill([
            'status' => PaymentTopUp::STATUS_FAILED,
            'provider_status' => strtolower($next).(($result['outcome']['reason'] ?? null) ? ':'.$result['outcome']['reason'] : ''),
            'raw_details' => [
                'payment_id' => $paymentId ?: null,
                'status' => $data['status'] ?? null,
                'next' => $next,
                'reason' => $result['outcome']['reason'] ?? null,
            ],
        ])->save();

        return $topUp->fresh();
    }

    /** Saved card, step 1 (top-ups opened before 2026-12-09 only): 3-D Secure setup with the TMS customer. */
    protected function openTokenPayment(PaymentTopUp $topUp, SavedPaymentCard $card): PaymentTopUp
    {
        try {
            // The setup works on the TMS customer's default instrument: the chosen card must be it.
            $card = $this->cards->makeDefault($card);
        } catch (ValidationException $exception) {
            $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'saved_card_unavailable'])->save();

            throw $exception;
        }

        $topUp->forceFill(['saved_payment_card_id' => $card->id])->save();

        try {
            $setup = $this->vb($topUp->currency)->setupPayerAuth((string) $topUp->provider_reference, (string) $card->customer_id);
        } catch (\Throwable $exception) {
            Log::channel('payments')->error('CyberSource payer authentication setup failed', [
                'top_up_uuid' => $topUp->uuid,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);
            $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'payer_auth_setup_error'])->save();

            throw ValidationException::withMessages(['payment' => ['Nu am putut iniția plata cu cardul. Încearcă din nou.']]);
        }

        $info = (array) ($setup['setup'] ?? []);
        if (! in_array((int) ($setup['httpStatus'] ?? 0), [200, 201], true) || blank($info['accessToken'] ?? null)
            || blank($info['deviceDataCollectionUrl'] ?? null) || blank($info['referenceId'] ?? null)) {
            Log::channel('payments')->error('CyberSource payer authentication setup rejected', [
                'top_up_uuid' => $topUp->uuid,
                'http_status' => $setup['httpStatus'] ?? null,
                'status' => is_array($setup['data'] ?? null) ? ($setup['data']['status'] ?? null) : null,
            ]);
            $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'payer_auth_setup_rejected'])->save();

            throw ValidationException::withMessages(['payment' => ['Banca a refuzat inițierea plății cu cardul.']]);
        }

        $topUp->forceFill([
            'status' => PaymentTopUp::STATUS_PROCESSING,
            'provider_status' => 'device_data_collection',
            'raw_response' => [
                ...((array) $topUp->raw_response),
                'stage' => self::STAGE_TOKEN_3DS,
                'token_step' => 'device',
                'session_jwt' => null,
                'ddc_url' => (string) $info['deviceDataCollectionUrl'],
                'ddc_access_token' => (string) $info['accessToken'],
                'reference_id' => (string) $info['referenceId'],
                'session_created_at' => now()->toIso8601String(),
            ],
        ])->save();

        Log::channel('payments')->info('CyberSource saved-card payment started', [
            'top_up_uuid' => $topUp->uuid,
            'saved_card_uuid' => $card->uuid,
            'provider_reference' => $topUp->provider_reference,
            'amount' => $topUp->amount,
        ]);

        return $topUp->fresh();
    }

    /**
     * Saved card, step 2 (after device data collection): authorization with the token and 3-D Secure
     * enrollment, from our server. Approved → confirmed through the API like every other payment;
     * challenge → the browser shows it in an iframe and the bank returns to threeDsReturn().
     *
     * @param  array<string, mixed>  $browser  what only the browser knows (screen, language, time zone)
     */
    public function authorizeWithToken(PaymentTopUp $topUp, array $browser, Request $request): PaymentTopUp
    {
        $raw = (array) $topUp->raw_response;
        if ($this->stage($topUp) !== self::STAGE_TOKEN_3DS || ($raw['token_step'] ?? null) !== 'device' || $topUp->isTerminal()) {
            return $topUp;
        }

        // One authorization per top-up, whatever the browser sends twice.
        $claimed = PaymentTopUp::query()->whereKey($topUp->id)->where('provider_status', 'device_data_collection')
            ->update(['provider_status' => 'authorizing', 'updated_at' => now()]);
        if ($claimed !== 1) {
            return $topUp->fresh();
        }

        $card = $topUp->savedCard;
        if ($card === null || $card->status !== SavedPaymentCard::STATUS_ACTIVE) {
            $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'saved_card_unavailable'])->save();

            return $topUp->fresh();
        }

        $accept = (string) $request->headers->get('Accept', '');
        $device = [
            'ipAddress' => (string) $request->ip(),
            // The page's own Accept header (this call is JSON).
            'httpAcceptContent' => str_contains($accept, 'text/html') ? $accept : 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'httpBrowserLanguage' => (string) ($browser['language'] ?? 'ro-RO'),
            'httpBrowserJavaEnabled' => (bool) ($browser['java_enabled'] ?? false),
            'httpBrowserJavaScriptEnabled' => true,
            'httpBrowserColorDepth' => (string) ($browser['color_depth'] ?? '24'),
            'httpBrowserScreenHeight' => (string) ($browser['screen_height'] ?? '800'),
            'httpBrowserScreenWidth' => (string) ($browser['screen_width'] ?? '1280'),
            'httpBrowserTimeDifference' => (string) ($browser['time_difference'] ?? '-120'),
            'userAgentBrowserValue' => mb_substr((string) $request->userAgent(), 0, 2048) ?: 'Mozilla/5.0',
        ];

        try {
            $result = $this->vb($topUp->currency)->authorize(
                (string) $topUp->provider_reference,
                (string) $card->customer_id,
                (string) $card->payment_instrument_id,
                number_format((float) $topUp->amount, 2, '.', ''),
                (array) (($topUp->raw_request ?? [])['bill_to'] ?? []),
                $device,
                (string) ($raw['reference_id'] ?? ''),
                $this->threeDsReturnUrl($topUp),
            );
        } catch (UnknownStatusException $exception) {
            // May have gone through: the poller finds it by reference (R10), never a second attempt.
            $this->markConfirming($topUp, 'authorization_unknown');

            return $topUp->fresh();
        } catch (\Throwable $exception) {
            Log::channel('payments')->error('CyberSource saved-card authorization refused before sending', [
                'top_up_uuid' => $topUp->uuid,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
                'violations' => $exception instanceof VbRuleException ? $exception->violations : null,
            ]);
            $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'authorization_not_sent'])->save();

            return $topUp->fresh();
        }

        return $this->applyTokenResult($topUp->fresh(), $result, 'authorize');
    }

    /**
     * The issuer's challenge page posted back to our returnUrl: validation + authorization (a new
     * authorization request), then the same confirmation as every other payment.
     *
     * @param  array<string, mixed>  $posted
     */
    public function threeDsReturn(PaymentTopUp $topUp, array $posted): PaymentTopUp
    {
        $raw = (array) $topUp->raw_response;
        $this->evidence->recordStep($topUp, '3ds-challenge-return', '/payments/cybersource/3ds-return', null, [
            'TransactionId' => $posted['TransactionId'] ?? $posted['transactionId'] ?? null,
            'MD' => $posted['MD'] ?? null,
            'fields' => array_keys($posted),
        ]);

        if ($this->stage($topUp) !== self::STAGE_TOKEN_3DS || ($raw['token_step'] ?? null) !== 'challenge' || $topUp->isTerminal()) {
            return $topUp;
        }

        // result_mismatch: what an earlier status check made of the pending authentication.
        $claimed = PaymentTopUp::query()->whereKey($topUp->id)->whereIn('provider_status', ['challenge_required', 'result_mismatch'])
            ->update(['provider_status' => 'validating', 'updated_at' => now()]);
        if ($claimed !== 1) {
            return $topUp->fresh();
        }

        $authenticationId = (string) ($raw['authentication_transaction_id'] ?? '');
        $postedId = (string) ($posted['TransactionId'] ?? $posted['transactionId'] ?? '');
        if ($postedId !== '' && $authenticationId !== '' && ! hash_equals($authenticationId, $postedId)) {
            Log::channel('payments')->warning('3-D Secure return for another authentication', ['top_up_uuid' => $topUp->uuid]);
        }

        $card = $topUp->savedCard;
        if ($card === null || $authenticationId === '') {
            $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'challenge_without_authentication'])->save();

            return $topUp->fresh();
        }

        try {
            $result = $this->vb($topUp->currency)->validateChallenge(
                (string) $topUp->provider_reference,
                (string) $card->customer_id,
                (string) $card->payment_instrument_id,
                number_format((float) $topUp->amount, 2, '.', ''),
                $authenticationId,
            );
        } catch (UnknownStatusException $exception) {
            $this->markConfirming($topUp, 'validation_unknown');

            return $topUp->fresh();
        } catch (\Throwable $exception) {
            Log::channel('payments')->error('CyberSource challenge validation refused before sending', [
                'top_up_uuid' => $topUp->uuid,
                'exception_message' => $exception->getMessage(),
            ]);
            $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'validation_not_sent'])->save();

            return $topUp->fresh();
        }

        return $this->applyTokenResult($topUp->fresh(), $result, 'validate');
    }

    /** @param  array<string, mixed>  $r  VbCyberSource::authorize() / validateChallenge() */
    protected function applyTokenResult(PaymentTopUp $topUp, array $r, string $step): PaymentTopUp
    {
        $next = (string) ($r['outcome']['next'] ?? 'UNKNOWN');
        $data = is_array($r['data'] ?? null) ? $r['data'] : [];
        $paymentId = is_string($data['id'] ?? null) ? $data['id'] : '';

        Log::channel('payments')->info('CyberSource saved-card '.$step, [
            'top_up_uuid' => $topUp->uuid,
            'http_status' => $r['httpStatus'] ?? null,
            'status' => $data['status'] ?? null,
            'next' => $next,
            'payment_id' => $paymentId,
        ]);

        if ($next === 'CHALLENGE' && $step === 'authorize') {
            $challenge = (array) ($r['challenge'] ?? []);
            if (blank($challenge['stepUpUrl'] ?? null) || blank($challenge['accessToken'] ?? null) || blank($challenge['authenticationTransactionId'] ?? null)) {
                $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'challenge_incomplete'])->save();

                return $topUp->fresh();
            }

            $topUp->forceFill([
                'provider_status' => 'challenge_required',
                'raw_response' => [
                    ...((array) $topUp->raw_response),
                    'token_step' => 'challenge',
                    'step_up_url' => (string) $challenge['stepUpUrl'],
                    'step_up_access_token' => (string) $challenge['accessToken'],
                    'authentication_transaction_id' => (string) $challenge['authenticationTransactionId'],
                    'challenge_at' => now()->toIso8601String(),
                ],
            ])->save();

            return $topUp->fresh();
        }

        $topUp->forceFill(['raw_response' => [...((array) $topUp->raw_response), 'token_step' => 'done']])->save();

        if ($paymentId !== '' && in_array($next, ['APPROVED', 'REVIEW', 'PARTIAL'], true)) {
            $this->rememberAuthorization3ds($topUp, $paymentId, (array) ($data['consumerAuthenticationInformation'] ?? []), 'pts_'.$step);

            // An authorization exists: decide from GET /tss/v2/transactions like every payment (R9:
            // 3-D Secure evidence incl. the Visa XID, amount, reference), then capture and credit.
            $this->markConfirming($topUp, 'authorized', $paymentId);

            return $this->refreshStatus($topUp->fresh(), true);
        }

        $topUp->forceFill([
            'status' => PaymentTopUp::STATUS_FAILED,
            'provider_status' => strtolower($next).(($r['outcome']['reason'] ?? null) ? ':'.$r['outcome']['reason'] : ''),
            'raw_details' => [
                'payment_id' => $paymentId ?: null,
                'status' => $data['status'] ?? null,
                'next' => $next,
                'reason' => $r['outcome']['reason'] ?? null,
                'step' => $step,
            ],
        ])->save();

        return $topUp->fresh();
    }

    protected function threeDsReturnUrl(PaymentTopUp $topUp): string
    {
        return route('payments.cybersource.3ds_return', ['topUp' => $topUp->uuid]);
    }

    /** Where the 3-D Secure return page may send its "done" message (the storefront that opened it). */
    public function storefrontOrigin(PaymentTopUp $topUp): string
    {
        return (string) (($topUp->raw_request ?? [])['target_origin'] ?? (config('services.cybersource.target_origins')[0] ?? ''));
    }

    /**
     * Creates a Unified Checkout session and keeps what the browser needs to mount it.
     *
     * @param  \Closure(VbCyberSource): array  $create
     */
    protected function openSession(PaymentTopUp $topUp, string $stage, \Closure $create): PaymentTopUp
    {
        try {
            $session = $create($this->vb($topUp->currency));
        } catch (\Throwable $exception) {
            Log::channel('payments')->error('CyberSource session creation failed', [
                'top_up_uuid' => $topUp->uuid,
                'stage' => $stage,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
                'violations' => $exception instanceof VbRuleException ? $exception->violations : null,
            ]);

            $topUp->update([
                'status' => PaymentTopUp::STATUS_FAILED,
                'provider_status' => $exception instanceof VbRuleException ? 'session_rule_violation' : 'session_error',
                'raw_response' => ['message' => $exception->getMessage(), 'stage' => $stage],
            ]);
            $this->failPendingCard($topUp, 'session_error');

            throw ValidationException::withMessages(['payment' => ['Nu am putut iniția plata cu cardul. Încearcă din nou.']]);
        }

        if (! ($session['ok'] ?? false)) {
            Log::channel('payments')->error('CyberSource session rejected', [
                'top_up_uuid' => $topUp->uuid,
                'stage' => $stage,
                'http_status' => $session['httpStatus'] ?? null,
                'response' => $session['data'] ?? null,
            ]);

            $topUp->update([
                'status' => PaymentTopUp::STATUS_FAILED,
                'provider_status' => 'session_rejected',
                'raw_response' => ['http_status' => $session['httpStatus'] ?? null, 'body' => $session['data'] ?? null, 'stage' => $stage],
            ]);
            $this->failPendingCard($topUp, 'session_rejected');

            throw ValidationException::withMessages(['payment' => ['Banca a refuzat inițierea plății cu cardul.']]);
        }

        $topUp->update([
            'status' => PaymentTopUp::STATUS_PROCESSING,
            'provider_status' => $stage === self::STAGE_ADD_CARD ? 'card_session_created' : 'session_created',
            'raw_response' => [
                ...((array) $topUp->raw_response),
                'stage' => $stage,
                'session_jwt' => $session['sessionJwt'],
                'client_library' => $session['clientLibrary'],
                'client_library_integrity' => $session['clientLibraryIntegrity'],
                'session_created_at' => now()->toIso8601String(),
            ],
        ]);

        Log::channel('payments')->info('CyberSource Unified Checkout session created', [
            'top_up_uuid' => $topUp->uuid,
            'user_id' => $topUp->user_id,
            'provider_reference' => $topUp->provider_reference,
            'flow' => $topUp->raw_request['flow'] ?? self::FLOW_DIRECT,
            'stage' => $stage,
            'amount' => $topUp->amount,
            'currency' => $topUp->currency,
            'target_origin' => $topUp->raw_request['target_origin'] ?? null,
            'capture' => $topUp->raw_request['capture'] ?? null,
        ]);

        return $topUp->fresh();
    }

    protected function stage(PaymentTopUp $topUp): string
    {
        return (string) (($topUp->raw_response ?? [])['stage'] ?? self::STAGE_PAY);
    }

    protected function failPendingCard(PaymentTopUp $topUp, string $reason): void
    {
        $card = $topUp->savedCard;
        if ($card !== null && $card->status === SavedPaymentCard::STATUS_PENDING) {
            $this->cards->fail($card, $reason);
        }
    }

    /**
     * Result of UC session 1 (0.00 Account Verification + TOKEN_CREATE). Verified → the card is kept and
     * the payment session with its token is opened in the same top-up. No 3-D Secure here by design (R6).
     */
    protected function completeCardVerification(PaymentTopUp $topUp, string $resultJwt, string $source): PaymentTopUp
    {
        $card = $topUp->savedCard;
        if ($card === null) {
            throw ValidationException::withMessages(['result_jwt' => ['Rezultatul plății nu a putut fi verificat.']]);
        }

        try {
            $result = $this->vb($topUp->currency)->confirmUcResult($resultJwt, (string) $card->provider_reference, '0.00', strtoupper((string) $topUp->currency));
        } catch (UnknownStatusException $exception) {
            $this->rememberVerificationResult($topUp, $resultJwt, 'verification_unknown');

            return $topUp->fresh();
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('CyberSource card verification result rejected', [
                'top_up_uuid' => $topUp->uuid,
                'source' => $source,
                'exception_message' => $exception->getMessage(),
            ]);

            if ($source === 'poller') {
                return $topUp;
            }

            throw ValidationException::withMessages(['result_jwt' => ['Rezultatul plății nu a putut fi verificat.']]);
        }

        $this->evidence->recordStep($topUp, 'verified-uc-result', '/uc/browser-result', (string) ($result['id'] ?? ''), is_array($result['result'] ?? null) ? $result['result'] : null, (string) $card->provider_reference);

        Log::channel('payments')->info('CyberSource card verification', [
            'top_up_uuid' => $topUp->uuid,
            'saved_card_uuid' => $card->uuid,
            'source' => $source,
            'verification_id' => $result['id'] ?? null,
            'state' => $result['state'] ?? null,
            'next' => $result['outcome']['next'] ?? null,
            'verified' => $result['verified'] ?? false,
            'has_token' => filled($result['tokens']['paymentInstrumentId'] ?? null),
        ]);

        if (($result['state'] ?? null) === 'PENDING') {
            // Not searchable yet: keep the signed result and let the poller try again.
            $this->rememberVerificationResult($topUp, $resultJwt, 'verification_not_searchable_yet');

            return $topUp->fresh();
        }

        if (! ($result['verified'] ?? false)) {
            $this->cards->fail($card, ($result['state'] ?? null) === 'MISMATCH' ? 'verification_mismatch' : 'verification_'.strtolower((string) ($result['outcome']['next'] ?? 'declined')));
            $topUp->forceFill([
                'status' => PaymentTopUp::STATUS_FAILED,
                'provider_status' => 'card_verification_'.strtolower((string) ($result['outcome']['next'] ?? 'declined')),
                'raw_details' => ['verification_id' => $result['id'] ?? null, 'next' => $result['outcome']['next'] ?? null, 'reason' => $result['outcome']['reason'] ?? null],
            ])->save();

            return $topUp->fresh();
        }

        try {
            $card = $this->cards->activate($card, (array) ($result['tokens'] ?? []), (array) ($result['transaction'] ?? []), (string) ($result['id'] ?? ''));
        } catch (ValidationException $exception) {
            $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'card_token_missing'])->save();

            return $topUp->fresh();
        }

        $topUp->forceFill([
            'saved_payment_card_id' => $card->id,
            'raw_response' => [...((array) $topUp->raw_response), 'verification_id' => $result['id'] ?? null, 'pending_result_jwt' => null],
        ])->save();

        try {
            return $this->chargeSavedCard($topUp->fresh(), $card);
        } catch (ValidationException) {
            // The card is saved; this top-up failed to continue. The customer can pay with the saved card.
            return $topUp->fresh();
        }
    }

    protected function rememberVerificationResult(PaymentTopUp $topUp, string $resultJwt, string $reason): void
    {
        $topUp->forceFill([
            'provider_status' => 'confirming:'.$reason,
            'raw_response' => [...((array) $topUp->raw_response), 'pending_result_jwt' => $resultJwt],
        ])->save();
    }

    /** The browser hands back the signed Unified Checkout result; we confirm it through the API (R9). */
    public function submitResult(PaymentTopUp $topUp, string $resultJwt): PaymentTopUp
    {
        if ($topUp->provider !== PaymentTopUp::PROVIDER_CYBERSOURCE) {
            throw ValidationException::withMessages(['top_up' => ['Această plată nu este o plată cu cardul.']]);
        }

        if ($topUp->credited_at !== null || $topUp->isTerminal()) {
            return $topUp;
        }

        if ($this->stage($topUp) === self::STAGE_ADD_CARD) {
            return $this->completeCardVerification($topUp, $resultJwt, 'browser');
        }

        try {
            $confirmation = $this->vb($topUp->currency)->confirmUcResult(
                $resultJwt,
                (string) $topUp->provider_reference,
                number_format((float) $topUp->amount, 2, '.', ''),
                strtoupper((string) $topUp->currency),
            );
        } catch (UnknownStatusException $exception) {
            $this->markConfirming($topUp, $exception->getMessage());

            return $topUp->fresh();
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('CyberSource result rejected', [
                'top_up_uuid' => $topUp->uuid,
                'exception_message' => $exception->getMessage(),
            ]);

            throw ValidationException::withMessages(['result_jwt' => ['Rezultatul plății nu a putut fi verificat.']]);
        }

        // Evidence: the signed result as Unified Checkout returned it (signature verified above).
        $this->evidence->recordStep($topUp, 'verified-uc-result', '/uc/browser-result', (string) ($confirmation['id'] ?? ''), is_array($confirmation['result'] ?? null) ? $confirmation['result'] : null);

        // Pay-and-save-card: the signed result names the new tokens; keep them for the card.
        if (is_array($confirmation['tokens'] ?? null) && filled($confirmation['tokens']['paymentInstrumentId'] ?? null)) {
            $topUp->forceFill(['raw_response' => [...((array) $topUp->raw_response), 'card_tokens' => $confirmation['tokens']]])->save();
        }

        // The signed result may carry the authentication data the transaction details leave out (XID).
        $result = is_array($confirmation['result'] ?? null) ? $confirmation['result'] : [];
        $resultCai = (array) ($result['details']['consumerAuthenticationInformation'] ?? $result['consumerAuthenticationInformation'] ?? []);
        if (filled($resultCai['xid'] ?? null)) {
            $this->rememberAuthorization3ds($topUp, (string) ($confirmation['id'] ?? ''), $resultCai, 'uc_result');
            $topUp = $topUp->fresh();
        }

        // The SDK verified the signature and fetched the transaction. The decision itself is taken
        // from the transaction (the source of truth, R9) with our normalisation: real result JWTs
        // carry a UC status (not AUTHORIZED) and real TSS answers have no applicationInformation.status.
        if (($confirmation['state'] ?? null) !== 'PENDING' && is_array($confirmation['transaction'] ?? null)) {
            $confirmation = $this->confirmationFromTransaction(
                $this->vb($topUp->currency),
                $topUp,
                (string) $confirmation['id'],
                $confirmation['transaction'],
            );
        }

        return $this->applyConfirmation($topUp, $confirmation, 'browser');
    }

    public function refreshStatus(PaymentTopUp $topUp, bool $force = false): PaymentTopUp
    {
        if ($topUp->provider !== PaymentTopUp::PROVIDER_CYBERSOURCE || ($topUp->isTerminal() && ! $force) || $topUp->credited_at !== null) {
            return $topUp;
        }

        if (! $force && $topUp->last_checked_at !== null && $topUp->last_checked_at->gt(now()->subSeconds(5))) {
            return $topUp;
        }

        // A saved-card authorization / validation is being sent right now: let it finish first.
        if (in_array($topUp->provider_status, ['authorizing', 'validating', 'charging'], true) && $topUp->updated_at?->gt(now()->subMinutes(2))) {
            return $topUp;
        }

        // Saved card waiting for the browser (device data) or the cardholder (3-D Secure challenge):
        // the transaction at the bank is only "pending authentication" (reason 475) and must not be
        // read as a result; the bank's return (threeDsReturn) moves it on. Give it up after a while.
        $raw = (array) $topUp->raw_response;
        // An authorization that was being sent ('authorizing', 'validating') is not waiting: if it
        // stalled, the bank is asked below like for any other payment.
        if ($this->stage($topUp) === self::STAGE_TOKEN_3DS
            && in_array($topUp->provider_status, ['device_data_collection', 'challenge_required', 'result_mismatch'], true)
            && in_array($raw['token_step'] ?? null, ['device', 'challenge'], true)) {
            $since = Carbon::parse($raw['challenge_at'] ?? $raw['session_created_at'] ?? $topUp->created_at);
            if ($since->lt(now()->subMinutes(self::TOKEN_3DS_TTL_MINUTES))) {
                $topUp->forceFill(['status' => PaymentTopUp::STATUS_CANCELED, 'provider_status' => $raw['token_step'] === 'challenge' ? 'challenge_expired' : 'device_expired'])->save();
            }

            return $topUp->fresh();
        }

        $topUp->forceFill(['last_checked_at' => now()])->save();

        if ($this->stage($topUp) === self::STAGE_ADD_CARD) {
            return $this->refreshCardVerification($topUp);
        }

        $vb = $this->vb($topUp->currency);

        try {
            $paymentId = $topUp->provider_checkout_id ?: $this->findPaymentId($vb, (string) $topUp->provider_reference);

            if ($paymentId === null) {
                // No transaction yet: the customer is still on the form, or walked away.
                if ($this->sessionStartedAt($topUp)->lt(now()->subMinutes(self::SESSION_TTL_MINUTES + 15))) {
                    $topUp->forceFill(['status' => PaymentTopUp::STATUS_CANCELED, 'provider_status' => 'session_expired'])->save();
                    $this->failPendingCard($topUp, 'session_expired');
                }

                return $topUp->fresh();
            }

            $response = $vb->getTransaction($paymentId);
        } catch (UnknownStatusException $exception) {
            return $topUp->fresh();
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('CyberSource status check failed', [
                'top_up_uuid' => $topUp->uuid,
                'exception_message' => $exception->getMessage(),
            ]);

            return $topUp->fresh();
        }

        if (($response['httpStatus'] ?? 0) !== 200 || ! is_array($response['data'] ?? null)) {
            return $topUp->fresh();
        }

        return $this->applyConfirmation($topUp, $this->confirmationFromTransaction($vb, $topUp, $paymentId, $response['data']), 'status');
    }

    /** Still on the "save card" step: retry a stored signed result, or give the session up after its TTL. */
    protected function refreshCardVerification(PaymentTopUp $topUp): PaymentTopUp
    {
        $pending = ($topUp->raw_response ?? [])['pending_result_jwt'] ?? null;

        if (is_string($pending) && $pending !== '') {
            $topUp = $this->completeCardVerification($topUp, $pending, 'poller');
        }

        if ($this->stage($topUp) === self::STAGE_ADD_CARD && ! $topUp->isTerminal()
            && $this->sessionStartedAt($topUp)->lt(now()->subMinutes(self::SESSION_TTL_MINUTES + 15))) {
            $topUp->forceFill(['status' => PaymentTopUp::STATUS_CANCELED, 'provider_status' => 'session_expired'])->save();
            $this->failPendingCard($topUp, 'session_expired');
        }

        return $topUp->fresh();
    }

    /** Start of the session on screen: in the add_card flow the payment session opens after the card was saved. */
    protected function sessionStartedAt(PaymentTopUp $topUp): CarbonInterface
    {
        if (($topUp->raw_request['flow'] ?? self::FLOW_DIRECT) !== self::FLOW_ADD_CARD) {
            return $topUp->created_at;
        }

        $at = ($topUp->raw_response ?? [])['session_created_at'] ?? null;

        try {
            return is_string($at) && $at !== '' ? Carbon::parse($at) : $topUp->created_at;
        } catch (\Throwable) {
            return $topUp->created_at;
        }
    }

    public function pollPendingTopUps(int $limit = 50): array
    {
        $stats = ['checked' => 0, 'paid' => 0, 'failed' => 0, 'canceled' => 0, 'processing' => 0, 'refunds_reconciled' => 0];

        PaymentTopUp::query()
            ->where('provider', PaymentTopUp::PROVIDER_CYBERSOURCE)
            ->whereIn('status', [PaymentTopUp::STATUS_PENDING, PaymentTopUp::STATUS_PROCESSING])
            ->whereNotNull('provider_reference')
            // R10: give the gateway at least 60 s before searching.
            ->where('created_at', '<=', now()->subMinute())
            ->where('created_at', '>=', now()->subDays(2))
            ->oldest('id')
            ->limit(max(1, $limit))
            ->get()
            ->each(function (PaymentTopUp $topUp) use (&$stats): void {
                $refreshed = $this->refreshStatus($topUp, true);
                $stats['checked']++;

                if (isset($stats[$refreshed->status])) {
                    $stats[$refreshed->status]++;
                }
            });

        PaymentRefund::query()
            ->where('provider', PaymentTopUp::PROVIDER_CYBERSOURCE)
            ->where('status', PaymentRefund::STATUS_REQUESTED)
            ->where('created_at', '<=', now()->subMinute())
            ->oldest('id')
            ->limit(20)
            ->get()
            ->each(function (PaymentRefund $refund) use (&$stats): void {
                if ($this->reconcileRefund($refund)) {
                    $stats['refunds_reconciled']++;
                }
            });

        return $stats;
    }

    public function refundTopUp(PaymentTopUp $topUp, float $amount, string $reason, ?User $admin = null): PaymentRefund
    {
        $amount = round(abs($amount), 2);
        $reason = trim($reason);

        if ($topUp->provider !== PaymentTopUp::PROVIDER_CYBERSOURCE) {
            throw ValidationException::withMessages(['top_up' => ['Tranzacția nu a fost plătită cu cardul prin Victoriabank.']]);
        }

        if ($topUp->status !== PaymentTopUp::STATUS_PAID) {
            throw ValidationException::withMessages(['top_up' => ['Doar plățile achitate pot fi rambursate.']]);
        }

        // A sale is refunded on its payment id; an AUTH + capture is refunded on the capture id.
        $refundableId = (string) ($topUp->raw_details['capture_id'] ?? $topUp->provider_checkout_id ?? '');
        if ($refundableId === '') {
            throw ValidationException::withMessages(['top_up' => ['Lipsește ID-ul tranzacției CyberSource.']]);
        }

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => ['Suma refundului trebuie să fie pozitivă.']]);
        }

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => ['Motivul refundului este obligatoriu (cel mult 500 de caractere).']]);
        }

        $maxRefundable = $this->settlement->refundableAmount($topUp);
        if ($amount > $maxRefundable) {
            throw ValidationException::withMessages([
                'amount' => [sprintf('Suma maximă disponibilă pentru refund este %.2f %s.', $maxRefundable, $topUp->currency)],
            ]);
        }

        $refundReference = $topUp->provider_reference.'-RF'.($topUp->refunds()->count() + 1);

        $refund = PaymentRefund::query()->create([
            'uuid' => (string) Str::uuid(),
            'payment_top_up_id' => $topUp->id,
            'user_id' => $topUp->user_id,
            'wallet_id' => $topUp->wallet_id,
            'provider' => PaymentTopUp::PROVIDER_CYBERSOURCE,
            'requested_by_admin_id' => $admin?->id,
            'provider_order_id' => $refundReference,
            'provider_checkout_id' => $refundableId,
            'provider_rrn' => (string) ($topUp->provider_rrn ?? ''),
            'amount' => $amount,
            'currency' => $topUp->currency,
            'reason' => $reason,
            'status' => PaymentRefund::STATUS_REQUESTED,
            'raw_request' => ['reference' => $refundReference, 'refunded_id' => $refundableId, 'amount' => $amount],
        ]);

        // A full refund on the same day is a void (before settlement): no refund fee, the money
        // never leaves the customer's account. Once settled, CyberSource refuses the void → refund.
        $isFull = abs($amount - round((float) $topUp->amount, 2)) < 0.005 && $this->settlement->refundedAmount($topUp) <= 0;
        if ($isFull) {
            $voided = $this->tryVoid($topUp, $refund, $refundableId, $refundReference);
            if ($voided !== null) {
                return $voided;
            }
        }

        try {
            $response = $this->vb($topUp->currency)->refund($refundableId, $refundReference, number_format($amount, 2, '.', ''));
        } catch (UnknownStatusException $exception) {
            Log::channel('payments')->warning('CyberSource refund outcome unknown; will reconcile', [
                'payment_refund_uuid' => $refund->uuid,
                'message' => $exception->getMessage(),
            ]);
            $refund->forceFill(['provider_status' => 'unknown', 'raw_response' => ['message' => $exception->getMessage()]])->save();

            return $refund->fresh();
        } catch (VbRuleException $exception) {
            $refund->forceFill(['status' => PaymentRefund::STATUS_FAILED, 'provider_status' => 'rule_violation', 'processed_at' => now()])->save();

            throw ValidationException::withMessages(['refund' => ['Cererea de refund nu respectă regulile băncii: '.$exception->getMessage()]]);
        }

        $status = is_array($response['data'] ?? null) ? ($response['data']['status'] ?? null) : null;

        if (in_array($response['httpStatus'] ?? 0, [200, 201], true) && in_array($status, ['PENDING', 'TRANSMITTED', 'REFUNDED'], true)) {
            $refund->forceFill(['provider_checkout_id' => $response['data']['id'] ?? $refundableId])->save();

            return $this->settlement->settleRefund($refund, $response['data'], $status, 'Victoriabank card refund');
        }

        $refund->forceFill([
            'status' => PaymentRefund::STATUS_FAILED,
            'provider_status' => strtolower((string) ($status ?? 'http_'.($response['httpStatus'] ?? 0))),
            'raw_response' => $response['data'] ?? null,
            'processed_at' => now(),
        ])->save();

        $message = is_array($response['data'] ?? null) ? ($response['data']['message'] ?? $response['data']['errorInformation']['message'] ?? null) : null;

        throw ValidationException::withMessages(['refund' => [is_string($message) && $message !== '' ? $message : 'Banca a refuzat refundul.']]);
    }

    /**
     * Same-day void of the whole payment. Returns the settled refund when the void went through,
     * the refund left "requested" when its outcome is unknown (reconciled later, never refunded
     * twice), or null when CyberSource refused the void (already settled) and a refund must follow.
     */
    protected function tryVoid(PaymentTopUp $topUp, PaymentRefund $refund, string $refundableId, string $reference): ?PaymentRefund
    {
        $vb = $this->vb($topUp->currency);
        $captureId = $topUp->raw_details['capture_id'] ?? null;
        $paymentId = (string) $topUp->provider_checkout_id;

        try {
            $response = $captureId !== null
                ? $vb->voidCapture((string) $captureId, $reference)
                : $vb->voidPayment($paymentId, $reference);
        } catch (UnknownStatusException $exception) {
            Log::channel('payments')->warning('CyberSource void outcome unknown; will reconcile', [
                'payment_refund_uuid' => $refund->uuid,
                'message' => $exception->getMessage(),
            ]);
            $refund->forceFill(['provider_status' => 'unknown', 'raw_response' => ['message' => $exception->getMessage(), 'operation' => 'void']])->save();

            return $refund->fresh();
        } catch (VbRuleException) {
            return null;
        }

        $status = is_array($response['data'] ?? null) ? ($response['data']['status'] ?? null) : null;
        if (! in_array($response['httpStatus'] ?? 0, [200, 201], true) || $status !== 'VOIDED') {
            Log::channel('payments')->info('CyberSource void refused, refunding instead', [
                'payment_refund_uuid' => $refund->uuid,
                'http_status' => $response['httpStatus'] ?? null,
                'status' => $status,
            ]);

            return null;
        }

        if ($captureId !== null) {
            // AUTH + capture: after voiding the capture the amount stays authorized; release it.
            try {
                $vb->reverse($paymentId, $topUp->provider_reference.'-RV1', number_format((float) $topUp->amount, 2, '.', ''), 'Refunded');
            } catch (\Throwable $exception) {
                Log::channel('payments')->warning('CyberSource reversal after void failed (the hold expires on its own)', [
                    'payment_refund_uuid' => $refund->uuid,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        $refund->forceFill(['provider_checkout_id' => $response['data']['id'] ?? $refundableId])->save();

        return $this->settlement->settleRefund($refund, ['operation' => 'void', 'response' => $response['data']], 'VOIDED', 'Victoriabank card refund (void)');
    }

    /**
     * POST webhook (uc.orders.transactionresults and payment events). Only a signal: the state
     * changes after the transaction is confirmed through the API, exactly like the poller does.
     *
     * @return int HTTP status for CyberSource
     */
    public function handleWebhook(string $rawBody, ?string $signatureHeader): int
    {
        $config = (array) config('services.cybersource', []);

        try {
            $valid = Webhook::verifySignature($signatureHeader, $rawBody, (string) ($config['webhook_key'] ?? ''), $config['webhook_key_id'] ?? null);
        } catch (\Throwable) {
            $valid = false;
        }

        if (! $valid) {
            Log::channel('payments')->warning('CyberSource webhook rejected: invalid signature');

            return 401;
        }

        try {
            $event = $this->decodeWebhook($rawBody);
        } catch (\Throwable $exception) {
            // Still acknowledged: the poller settles the payment from the API either way.
            Log::channel('payments')->warning('CyberSource webhook could not be decoded', ['message' => $exception->getMessage()]);

            return 200;
        }

        $payload = is_array($event['payload'] ?? null) ? $event['payload'] : [];
        $paymentId = (string) ($payload['id'] ?? $payload['details']['id'] ?? '');
        $reference = (string) ($payload['details']['clientReferenceInformation']['code'] ?? $payload['clientReferenceInformation']['code'] ?? '');

        Log::channel('payments')->info('CyberSource webhook received', [
            'event_type' => $event['eventType'] ?? null,
            'webhook_id' => $event['webhookId'] ?? null,
            'payment_id' => $paymentId,
            'reference' => $reference,
        ]);

        $topUp = $this->topUpForWebhook($paymentId, $reference);
        if ($topUp === null) {
            return 200;
        }

        $topUp->forceFill(['raw_callback' => ['event' => $event['eventType'] ?? null, 'payment_id' => $paymentId, 'received_at' => now()->toIso8601String()]])->save();

        if ($topUp->credited_at !== null || $topUp->isTerminal()) {
            return 200;   // duplicate delivery: already settled
        }

        if ($paymentId === '') {
            $this->refreshStatus($topUp, true);

            return 200;
        }

        // Confirm through the API before changing anything (§12).
        try {
            $vb = $this->vb($topUp->currency);
            $response = $vb->getTransaction($paymentId);
        } catch (\Throwable) {
            return 200;
        }

        if (($response['httpStatus'] ?? 0) === 200 && is_array($response['data'] ?? null)) {
            $this->applyConfirmation($topUp, $this->confirmationFromTransaction($vb, $topUp, $paymentId, $response['data']), 'webhook');
        }

        return 200;
    }

    /**
     * Data the browser needs to mount Unified Checkout, while the session can still be used.
     */
    public function sessionData(PaymentTopUp $topUp): ?array
    {
        if ($topUp->provider !== PaymentTopUp::PROVIDER_CYBERSOURCE || $topUp->isTerminal() || filled($topUp->provider_checkout_id)) {
            return null;
        }

        $raw = (array) ($topUp->raw_response ?? []);
        $card = $topUp->savedCard;

        if (($raw['stage'] ?? null) === self::STAGE_TOKEN_3DS) {
            if (! in_array($raw['token_step'] ?? null, ['device', 'challenge'], true) || $this->sessionStartedAt($topUp)->lt(now()->subMinutes(self::SESSION_TTL_MINUTES))) {
                return null;
            }

            return [
                'session_jwt' => null,
                'client_library' => null,
                'client_library_integrity' => null,
                'stage' => self::STAGE_TOKEN_3DS,
                'flow' => $topUp->raw_request['flow'] ?? self::FLOW_SAVED_CARD,
                'saved_card' => $card !== null && $card->status === SavedPaymentCard::STATUS_ACTIVE ? $card->toClientArray() : null,
                'token' => $raw['token_step'] === 'device'
                    ? ['step' => 'device', 'ddc_url' => $raw['ddc_url'] ?? null, 'access_token' => $raw['ddc_access_token'] ?? null]
                    : ['step' => 'challenge', 'step_up_url' => $raw['step_up_url'] ?? null, 'access_token' => $raw['step_up_access_token'] ?? null],
            ];
        }

        if (blank($raw['session_jwt'] ?? null) || $this->sessionStartedAt($topUp)->lt(now()->subMinutes(self::SESSION_TTL_MINUTES))) {
            return null;
        }

        return [
            'session_jwt' => $raw['session_jwt'],
            'client_library' => $raw['client_library'] ?? null,
            'client_library_integrity' => $raw['client_library_integrity'] ?? null,
            // add_card: the form saves the card (0.00, no charge); pay: the payment itself.
            'stage' => $raw['stage'] ?? self::STAGE_PAY,
            'flow' => $topUp->raw_request['flow'] ?? self::FLOW_DIRECT,
            'saved_card' => $card !== null && $card->status === SavedPaymentCard::STATUS_ACTIVE ? $card->toClientArray() : null,
        ];
    }

    public function reconcileRefund(PaymentRefund $refund): bool
    {
        if ($refund->status !== PaymentRefund::STATUS_REQUESTED || blank($refund->provider_order_id)) {
            return false;
        }

        try {
            $found = $this->vb($refund->currency)->searchByReference((string) $refund->provider_order_id, ['from' => 'NOW/DAY-7DAYS']);
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('CyberSource refund reconciliation failed', [
                'payment_refund_uuid' => $refund->uuid,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }

        $credit = collect($found['transactions'] ?? [])->first(function (array $summary): bool {
            $apps = collect($summary['applicationInformation']['applications'] ?? []);

            return $apps->contains(fn (array $app): bool => in_array($app['name'] ?? null, ['ics_credit', 'ics_void'], true) && ($app['rCode'] ?? null) === '1');
        });

        if ($credit === null) {
            if ($refund->created_at->lt(now()->subDay())) {
                $refund->forceFill(['status' => PaymentRefund::STATUS_FAILED, 'provider_status' => 'not_found_by_search', 'processed_at' => now()])->save();
            }

            return false;
        }

        $refund->forceFill(['provider_checkout_id' => $credit['id'] ?? $refund->provider_checkout_id])->save();
        $this->settlement->settleRefund($refund, ['search' => $credit], 'reconciled', 'Victoriabank card refund');

        return true;
    }

    /**
     * @param  array<string, mixed>  $c  confirmUcResult() result (or the same shape from confirmationFromTransaction())
     */
    protected function applyConfirmation(PaymentTopUp $topUp, array $c, string $source): PaymentTopUp
    {
        $paymentId = (string) ($c['id'] ?? '');
        $next = (string) ($c['outcome']['next'] ?? 'UNKNOWN');

        Log::channel('payments')->info('CyberSource confirmation', [
            'top_up_uuid' => $topUp->uuid,
            'source' => $source,
            'payment_id' => $paymentId,
            'state' => $c['state'] ?? null,
            'next' => $next,
            'paid' => $c['paid'] ?? false,
            'must_release' => $c['mustRelease'] ?? false,
            'eci' => $c['evidence']['eci'] ?? null,
            'full_3ds' => $c['evidence']['full3ds'] ?? null,
        ]);

        if (($c['state'] ?? null) === 'PENDING') {
            $this->markConfirming($topUp, 'transaction_not_searchable_yet', $paymentId);

            return $topUp->fresh();
        }

        if (($c['state'] ?? null) === 'MISMATCH') {
            // A valid payment that is not this top-up's (e.g. an old session finished later): release it.
            Log::channel('payments')->critical('CyberSource result does not match the top-up', [
                'top_up_uuid' => $topUp->uuid,
                'payment_id' => $paymentId,
                'reference' => $c['transaction']['clientReferenceInformation']['code'] ?? null,
            ]);

            if (in_array($next, ['APPROVED', 'REVIEW', 'PARTIAL'], true)) {
                $this->release($topUp, $paymentId, $c['authorizedAmount'] ?? null, 'MS');
            }

            $topUp->forceFill(['provider_status' => 'result_mismatch'])->save();

            return $topUp->fresh();
        }

        if ($paymentId !== '' && ! $this->paymentIdTaken($paymentId, $topUp)) {
            $topUp->forceFill([
                'provider_checkout_id' => $paymentId,
                'provider_rrn' => $c['transaction']['processorInformation']['retrievalReferenceNumber'] ?? $topUp->provider_rrn,
            ])->save();
        }

        $this->rememberChannel($topUp, (array) ($c['transaction'] ?? []));

        if ($c['paid'] ?? false) {
            return $this->settlePaid($topUp->fresh(), $paymentId, $c);
        }

        if ($c['mustRelease'] ?? false) {
            $this->failPendingCard($topUp, 'payment_released');
            $this->release($topUp, $paymentId, $c['authorizedAmount'] ?? $topUp->amount, 'RV');
            $topUp->forceFill([
                'status' => PaymentTopUp::STATUS_FAILED,
                'provider_status' => ($c['mustReverse'] ?? false) ? 'released_without_full_3ds' : 'released_'.strtolower($next),
                'raw_details' => $this->details($c),
            ])->save();

            return $topUp->fresh();
        }

        if (in_array($next, ['DECLINED', 'AUTH_FAILED', 'FIX_REQUEST'], true)) {
            $this->failPendingCard($topUp, 'payment_'.strtolower($next));
            $topUp->forceFill([
                'status' => PaymentTopUp::STATUS_FAILED,
                'provider_status' => strtolower($next).($c['outcome']['reason'] ?? null ? ':'.$c['outcome']['reason'] : ''),
                'raw_details' => $this->details($c),
            ])->save();

            return $topUp->fresh();
        }

        $this->markConfirming($topUp, 'outcome_'.strtolower($next), $paymentId);

        return $topUp->fresh();
    }

    protected function settlePaid(PaymentTopUp $topUp, string $paymentId, array $c): PaymentTopUp
    {
        $details = $this->details($c);

        if (! (bool) ($topUp->raw_request['capture'] ?? true) && blank($topUp->raw_details['capture_id'] ?? null)) {
            // AUTH mode: capture before crediting, so the wallet only holds money that will settle.
            try {
                $capture = $this->vb($topUp->currency)->capture($paymentId, $topUp->provider_reference.'-CP1', number_format((float) $topUp->amount, 2, '.', ''));
            } catch (UnknownStatusException $exception) {
                $this->markConfirming($topUp, 'capture_unknown', $paymentId);

                return $topUp->fresh();
            }

            if (! in_array($capture['httpStatus'] ?? 0, [200, 201], true) || ! in_array($capture['data']['status'] ?? null, ['PENDING', 'TRANSMITTED'], true)) {
                $this->release($topUp, $paymentId, $topUp->amount, 'RV');
                $topUp->forceFill(['status' => PaymentTopUp::STATUS_FAILED, 'provider_status' => 'capture_failed', 'raw_details' => $details])->save();

                return $topUp->fresh();
            }

            $details['capture_id'] = $capture['data']['id'] ?? null;
            $topUp->forceFill(['raw_details' => $details])->save();
        }

        $this->settlement->creditWallet($topUp, $details, (string) ($c['status'] ?? 'AUTHORIZED'));
        $this->saveCardFromPayment($topUp->fresh(), $paymentId, (array) ($c['transaction'] ?? []));
        $this->rememberCardUse($topUp->fresh(), (array) ($c['transaction'] ?? []));

        // The customer's payment receipt, once per top-up (bank test case: "bon de plată" by email).
        $this->receipts->sendFor($topUp);

        return $topUp->fresh();
    }

    /**
     * add_card: the sale that was just paid also created the TMS tokens (TOKEN_CREATE); the pending card
     * becomes active with them and with the NTID of this payment (previousTransactionId of later MITs).
     * The payment stands even if the card cannot be kept.
     */
    protected function saveCardFromPayment(PaymentTopUp $topUp, string $paymentId, array $tx): void
    {
        $card = $topUp->savedCard;
        if (($topUp->raw_request['flow'] ?? null) !== self::FLOW_ADD_CARD || $card === null || $card->status !== SavedPaymentCard::STATUS_PENDING) {
            return;
        }

        $fromTx = Requests::tokensFrom($tx);
        $tokens = (array) (($topUp->raw_response ?? [])['card_tokens'] ?? []);
        foreach ($fromTx as $key => $value) {
            if (blank($tokens[$key] ?? null) && filled($value)) {
                $tokens[$key] = $value;
            }
        }

        try {
            $this->cards->activate($card, $tokens, $tx, $paymentId);
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('CyberSource card could not be saved from the payment', [
                'top_up_uuid' => $topUp->uuid,
                'saved_card_uuid' => $card->uuid,
                'exception_message' => $exception->getMessage(),
            ]);
        }
    }

    /** The saved card a token payment used (the transaction names the payment instrument). */
    protected function rememberCardUse(PaymentTopUp $topUp, array $tx): void
    {
        $instrumentId = $tx['paymentInformation']['paymentInstrument']['id'] ?? null;
        $card = null;

        if (is_string($instrumentId) && $instrumentId !== '') {
            $card = SavedPaymentCard::query()->where('user_id', $topUp->user_id)->where('payment_instrument_id', $instrumentId)->first();
        }

        $card ??= $topUp->savedCard;

        if ($card === null || $card->status !== SavedPaymentCard::STATUS_ACTIVE) {
            return;
        }

        $card->forceFill(['last_used_at' => now()])->save();

        if ((int) $topUp->saved_payment_card_id !== (int) $card->id) {
            $topUp->forceFill(['saved_payment_card_id' => $card->id])->save();
        }
    }

    /**
     * Card or wallet, brand and the last 4 digits (PCI allows them), as the transaction reports them.
     * For Apple Pay / Google Pay the digits are those of the device token the wallet showed.
     */
    protected function rememberChannel(PaymentTopUp $topUp, array $tx): void
    {
        if ($tx === []) {
            return;
        }

        $card = (array) ($tx['paymentInformation']['card'] ?? []);
        $type = $card['type'] ?? $tx['paymentAccountInformation']['card']['type'] ?? $tx['paymentInformation']['tokenizedCard']['type'] ?? null;
        $suffix = preg_replace('/\D/', '', (string) ($card['suffix'] ?? ''));

        $topUp->forceFill([
            'channel' => PaymentChannel::fromPaymentSolution($tx['processingInformation']['paymentSolution'] ?? null),
            'card_brand' => PaymentChannel::brandFromCardType(is_string($type) ? $type : null) ?? $topUp->card_brand,
            'card_last4' => strlen($suffix) >= 4 ? substr($suffix, -4) : $topUp->card_last4,
        ])->save();
    }

    /** Void a sale (CAPTURE) or reverse an authorization (AUTH). Never a new attempt. */
    protected function release(PaymentTopUp $topUp, string $paymentId, mixed $amount, string $suffix): void
    {
        if ($paymentId === '') {
            return;
        }

        $vb = $this->vb($topUp->currency);
        $capture = (bool) ($topUp->raw_request['capture'] ?? true);

        try {
            $response = $capture
                ? $vb->voidPayment($paymentId, $topUp->provider_reference.'-VD'.($suffix === 'MS' ? '9' : '1'))
                : $vb->reverse($paymentId, $topUp->provider_reference.'-'.$suffix.'1', number_format((float) ($amount ?? $topUp->amount), 2, '.', ''));

            Log::channel('payments')->info('CyberSource payment released', [
                'top_up_uuid' => $topUp->uuid,
                'payment_id' => $paymentId,
                'operation' => $capture ? 'void' : 'reversal',
                'http_status' => $response['httpStatus'] ?? null,
                'status' => $response['data']['status'] ?? null,
            ]);
        } catch (\Throwable $exception) {
            Log::channel('payments')->critical('CyberSource payment could not be released — needs manual void/reversal', [
                'top_up_uuid' => $topUp->uuid,
                'payment_id' => $paymentId,
                'message' => $exception->getMessage(),
            ]);
            // Picked up by payments:health, which alerts the team.
            $topUp->forceFill(['raw_callback' => [...((array) $topUp->raw_callback), 'release_failed' => ['payment_id' => $paymentId, 'at' => now()->toIso8601String()]]])->save();
        }
    }

    /**
     * Same decision as the SDK's confirmUcResult(), from GET /tss/v2/transactions/{id} alone
     * (used by the poller and the webhook, when there is no browser result).
     */
    protected function confirmationFromTransaction(VbCyberSource $vb, PaymentTopUp $topUp, string $paymentId, array $tx): array
    {
        $amounts = $tx['orderInformation']['amountDetails'] ?? [];
        $normalize = static function (mixed $value): ?string {
            try {
                return Requests::amount(is_numeric($value) && ! is_string($value) ? (string) $value : $value, true);
            } catch (\Throwable) {
                return null;
            }
        };

        $matched = ($tx['clientReferenceInformation']['code'] ?? null) === $topUp->provider_reference
            && $normalize($amounts['totalAmount'] ?? $amounts['authorizedAmount'] ?? null) === number_format((float) $topUp->amount, 2, '.', '')
            && strtoupper((string) ($amounts['currency'] ?? '')) === strtoupper((string) $topUp->currency);

        $status = $this->transactionStatus($tx);

        if (in_array($status, ['REVERSED', 'VOIDED'], true)) {
            // Already released (by us, or by CyberSource's own timeout protection).
            return [
                'state' => $matched ? 'MATCHED' : 'MISMATCH',
                'id' => $paymentId,
                'status' => $status,
                'outcome' => ['next' => 'DECLINED', 'reason' => strtolower($status)],
                'evidence' => $vb->evidence($this->withPaddedEci($tx)),
                'mustReverse' => false,
                'mustRelease' => false,
                'paid' => false,
                'authorizedAmount' => $amounts['authorizedAmount'] ?? $amounts['totalAmount'] ?? null,
                'transaction' => $tx,
            ];
        }

        $outcome = Requests::interpretPayment(201, ['status' => $status, 'errorInformation' => $tx['errorInformation'] ?? null]);
        $evidence = $this->walletAware($this->bankEvidence($this->withAuthorizationXid($vb->evidence($this->withPaddedEci($tx)), $topUp, $paymentId)), $tx);
        if ((bool) (($topUp->raw_request ?? [])['mit'] ?? false)) {
            // Merchant-initiated charge of a saved card: no 3-D Secure by definition (R5); the card was
            // authenticated on the payment that saved it.
            $evidence['by'] = 'mit';
            $evidence['full3ds'] = true;
        }
        $mustReverse = in_array($outcome['next'], ['APPROVED', 'REVIEW'], true) && ! $evidence['full3ds'];

        return [
            'state' => $matched ? 'MATCHED' : 'MISMATCH',
            'id' => $paymentId,
            'status' => $status,
            'outcome' => $outcome,
            'evidence' => $evidence,
            'mustReverse' => $mustReverse,
            'mustRelease' => $mustReverse || $outcome['next'] === 'PARTIAL' || ($outcome['riskDeclined'] ?? false) === true,
            'paid' => $matched && $outcome['next'] === 'APPROVED' && ! $mustReverse,
            'authorizedAmount' => $amounts['authorizedAmount'] ?? $amounts['totalAmount'] ?? null,
            'transaction' => $tx,
        ];
    }

    /**
     * Payment status of a GET /tss/v2/transactions/{id} answer. The real API has no
     * applicationInformation.status; the result is in applicationInformation.applications
     * (ics_auth rCode "1" = authorized). Seen on apitest.cybersource.com, 2026-11-19.
     */
    protected function transactionStatus(array $tx): ?string
    {
        $info = (array) ($tx['applicationInformation'] ?? []);
        // A sale (authorization + capture in one request) reports the state of its capture here:
        // PENDING until the daily batch, then TRANSMITTED / SETTLED. The authorization result is in
        // the applications (seen on apitest.cybersource.com, 2026-12-09).
        if (is_string($info['status'] ?? null) && $info['status'] !== ''
            && ! in_array(strtoupper($info['status']), ['PENDING', 'TRANSMITTED', 'SETTLED'], true)) {
            return $info['status'];
        }

        $apps = collect($info['applications'] ?? [])->filter(fn ($app): bool => is_array($app))->keyBy(fn (array $app): string => (string) ($app['name'] ?? ''));
        $ok = fn (string $name): bool => (string) ($apps[$name]['rCode'] ?? '') === '1';
        $failed = fn (string $name): bool => isset($apps[$name]) && (string) ($apps[$name]['rCode'] ?? '') === '0';
        $reason = (string) ($info['reasonCode'] ?? ($apps['ics_auth']['reasonCode'] ?? ''));

        if ($ok('ics_void')) {
            return 'VOIDED';
        }
        if ($ok('ics_auth_reversal')) {
            return 'REVERSED';
        }
        if ($ok('ics_auth')) {
            // 480 = accepted but flagged for review by Decision Manager.
            return $reason === '480' ? 'AUTHORIZED_PENDING_REVIEW' : 'AUTHORIZED';
        }
        if ($failed('ics_pa_enroll') || $failed('ics_pa_validate')) {
            return 'AUTHENTICATION_FAILED';
        }
        if ($reason === '475') {
            return 'PENDING_AUTHENTICATION';
        }
        if ($failed('ics_auth')) {
            return 'DECLINED';
        }

        return null;
    }

    /**
     * GET /tss/v2/transactions shows the XID only after a challenge (ics_pa_validate); after a frictionless
     * authentication (ics_pa_enroll) it leaves it out although the authorization carried it. The XID is
     * then taken from the authorization answer we kept for this very payment (auth_3ds, never the browser's word
     * alone: the saved-card authorization answer from CyberSource, or the signed Unified Checkout result).
     */
    protected function withAuthorizationXid(array $evidence, PaymentTopUp $topUp, string $paymentId): array
    {
        if (filled($evidence['xid'] ?? null)) {
            return $evidence;
        }

        $auth = (array) (((array) $topUp->raw_response)['auth_3ds'] ?? []);
        if (($auth['payment_id'] ?? null) === $paymentId && ($auth['xid'] ?? false) === true && ($auth['cavv'] ?? false) === true) {
            $evidence['xid'] = '[present in the authorization]';
            $evidence['xid_source'] = (string) ($auth['source'] ?? 'authorization');
        }

        return $evidence;
    }

    /** What the authorization answer says about 3-D Secure, kept for withAuthorizationXid(). */
    protected function rememberAuthorization3ds(PaymentTopUp $topUp, string $paymentId, array $cai, string $source): void
    {
        if ($paymentId === '' || $cai === []) {
            return;
        }

        $topUp->forceFill(['raw_response' => [...((array) $topUp->raw_response), 'auth_3ds' => [
            'payment_id' => $paymentId,
            'source' => $source,
            'xid' => filled($cai['xid'] ?? null),
            'cavv' => filled($cai['cavv'] ?? null) || filled($cai['ucafAuthenticationData'] ?? null),
            'eci' => $cai['eciRaw'] ?? $cai['eci'] ?? null,
            'pares_status' => $cai['paresStatus'] ?? null,
            'commerce_indicator' => $cai['ecommerceIndicator'] ?? null,
        ]]])->save();
    }

    /**
     * Victoriabank (2026-12-01): a correct full 3-D Secure Visa payment carries the XID next to the
     * CAVV; Mastercard needs AAV/CAVV only. Without it the payment is not counted (and is released).
     */
    protected function bankEvidence(array $evidence): array
    {
        if (($evidence['full3ds'] ?? false) && ($evidence['brand'] ?? null) === 'visa'
            && blank($evidence['xid'] ?? null) && (bool) config('services.cybersource.require_visa_xid', true)) {
            $evidence['full3ds'] = false;
            $evidence['missing'] = 'xid';
        }

        return $evidence;
    }

    /**
     * Apple Pay (001) and Google Pay (012) arrive as network tokens with a device cryptogram
     * instead of a 3-D Secure CAVV (Google Pay PAN_ONLY still goes through 3DS and keeps its
     * CAVV). Guide §15: the wallet cryptogram is the authentication evidence; applying R4 to it
     * is provisional until the bank confirms — hence the config switch.
     */
    protected function walletAware(array $evidence, array $tx): array
    {
        $solution = (string) ($tx['processingInformation']['paymentSolution'] ?? '');
        $wallet = ['001' => 'apple_pay', '012' => 'google_pay'][$solution] ?? null;

        if ($wallet === null) {
            return $evidence;
        }

        $evidence['wallet'] = $wallet;

        if (! $evidence['full3ds'] && (bool) config('services.cybersource.wallet_cryptogram_as_3ds', true)) {
            $evidence['full3ds'] = true;
            $evidence['by'] = 'wallet_cryptogram';
        }

        return $evidence;
    }

    /** ECI comes back as "5" / "2" from the real API; the bank's rule table expects "05" / "02". */
    protected function withPaddedEci(array $tx): array
    {
        foreach (['eciRaw', 'eci'] as $key) {
            $value = $tx['consumerAuthenticationInformation'][$key] ?? null;
            if ((is_string($value) || is_int($value)) && preg_match('/^\d$/', (string) $value) === 1) {
                $tx['consumerAuthenticationInformation'][$key] = '0'.$value;
            }
        }

        return $tx;
    }

    /** First authorization (ics_auth) carrying our reference, from POST /tss/v2/searches. */
    protected function findPaymentId(VbCyberSource $vb, string $reference): ?string
    {
        if ($reference === '') {
            return null;
        }

        $found = $vb->searchByReference($reference);

        $auth = collect($found['transactions'] ?? [])->first(function (array $summary) use ($reference): bool {
            $apps = collect($summary['applicationInformation']['applications'] ?? []);

            return ($summary['clientReferenceInformation']['code'] ?? null) === $reference
                && ($apps->isEmpty() || $apps->contains(fn (array $app): bool => ($app['name'] ?? null) === 'ics_auth'));
        });

        return is_array($auth) && filled($auth['id'] ?? null) ? (string) $auth['id'] : null;
    }

    protected function topUpForWebhook(string $paymentId, string $reference): ?PaymentTopUp
    {
        $query = PaymentTopUp::query()->where('provider', PaymentTopUp::PROVIDER_CYBERSOURCE);

        if ($reference !== '') {
            $topUp = (clone $query)->where('provider_reference', $reference)->first();
            if ($topUp !== null) {
                return $topUp;
            }
        }

        if ($paymentId !== '') {
            $topUp = (clone $query)->where('provider_checkout_id', $paymentId)->first();
            if ($topUp !== null) {
                return $topUp;
            }

            // Encrypted UC events may carry only the id: read the reference from the transaction.
            try {
                $tx = $this->sdk->make('MDL')->getTransaction($paymentId);
                $code = $tx['data']['clientReferenceInformation']['code'] ?? null;

                if (is_string($code) && $code !== '') {
                    return (clone $query)->where('provider_reference', $code)->first();
                }
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    protected function decodeWebhook(string $rawBody): array
    {
        $path = (string) config('services.cybersource.webhook_mle_private_key_path', '');
        $json = json_decode($rawBody, true);

        if ($path === '' || ! is_readable($path)) {
            if (is_array($json) && is_array($json['payload'] ?? null)) {
                return $json;
            }

            throw new \RuntimeException('Encrypted webhook but no MLE private key configured');
        }

        return $this->vb('MDL')->decryptWebhook(
            $rawBody,
            (string) file_get_contents($path),
            config('services.cybersource.webhook_mle_private_key_passphrase'),
        );
    }

    protected function markConfirming(PaymentTopUp $topUp, string $reason, ?string $paymentId = null): void
    {
        $topUp->forceFill(['provider_status' => 'confirming:'.$reason])->save();

        if ($paymentId !== null && $paymentId !== '' && blank($topUp->provider_checkout_id) && ! $this->paymentIdTaken($paymentId, $topUp)) {
            $topUp->forceFill(['provider_checkout_id' => $paymentId])->save();
        }
    }

    protected function paymentIdTaken(string $paymentId, PaymentTopUp $topUp): bool
    {
        return PaymentTopUp::query()
            ->where('provider_checkout_id', $paymentId)
            ->whereKeyNot($topUp->id)
            ->exists();
    }

    protected function details(array $c): array
    {
        return [
            'payment_id' => $c['id'] ?? null,
            'status' => $c['status'] ?? null,
            'next' => $c['outcome']['next'] ?? null,
            'reason' => $c['outcome']['reason'] ?? null,
            'eci' => $c['evidence']['eci'] ?? null,
            'brand' => $c['evidence']['brand'] ?? null,
            'full_3ds' => $c['evidence']['full3ds'] ?? null,
            'authorized_amount' => $c['authorizedAmount'] ?? null,
            'payment_solution' => $c['transaction']['processingInformation']['paymentSolution'] ?? null,
            'wallet' => $c['evidence']['wallet'] ?? null,
            'evidence_by' => $c['evidence']['by'] ?? '3ds',
            'has_xid' => filled($c['evidence']['xid'] ?? null),
            'payment_instrument_id' => $c['transaction']['paymentInformation']['paymentInstrument']['id'] ?? null,
            // Printed on the customer's receipt.
            'approval_code' => $c['transaction']['processorInformation']['approvalCode'] ?? null,
            'rrn' => $c['transaction']['processorInformation']['retrievalReferenceNumber'] ?? null,
        ];
    }

    protected function vb(?string $currency): VbCyberSource
    {
        return $this->sdk->make((string) ($currency ?: Wallet::DEFAULT_CURRENCY));
    }

    /**
     * targetOrigins comes from config (§5.4). The request's Origin only picks one of the
     * configured values; it is never trusted on its own.
     */
    protected function targetOrigin(Request $request): string
    {
        $allowed = (array) config('services.cybersource.target_origins', []);
        $origin = rtrim((string) $request->headers->get('Origin', ''), '/');

        return in_array($origin, $allowed, true) ? $origin : (string) ($allowed[0] ?? '');
    }

    protected function billTo(User $user, ?array $address): array
    {
        $name = trim((string) ($address['full_name'] ?? $user->name ?? ''));
        $parts = preg_split('/\s+/', $name, 2) ?: [];

        return array_filter([
            'firstName' => $parts[0] ?? null,
            'lastName' => $parts[1] ?? ($parts[0] ?? null),
            'address1' => $address['address_line1'] ?? null,
            'address2' => $address['address_line2'] ?? null,
            'locality' => $address['city'] ?? null,
            'administrativeArea' => $address['administrative_area'] ?? null,
            'postalCode' => $address['postal_code'] ?? null,
            'country' => isset($address['country_code']) ? strtoupper((string) $address['country_code']) : null,
            'email' => $user->email,
        ], fn ($value): bool => is_string($value) && trim($value) !== '');
    }

    protected function locale(string $locale): string
    {
        return match (strtolower(substr($locale, 0, 2))) {
            'en' => 'en_US',
            'ru' => 'ru_RU',
            default => 'ro_RO',
        };
    }
}
