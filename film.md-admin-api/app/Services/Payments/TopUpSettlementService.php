<?php

namespace App\Services\Payments;

use App\Models\PaymentRefund;
use App\Models\PaymentTopUp;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Support\PaymentChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The provider-agnostic half of a wallet top-up: crediting the wallet exactly once when a
 * provider confirms the money arrived, and debiting it when a refund is confirmed.
 * Providers (pay.filmoteca.md, Victoriabank MIA, CyberSource) only decide *whether* a
 * payment or refund succeeded; this class owns what that means for the wallet.
 */
class TopUpSettlementService
{
    public function __construct(
        protected WalletService $wallets,
    ) {}

    public static function providerLabel(?string $provider): string
    {
        return match ($provider) {
            PaymentTopUp::PROVIDER_MIA => 'victoriabank.mia',
            PaymentTopUp::PROVIDER_CYBERSOURCE => 'victoriabank.cybersource',
            default => 'pay.filmoteca.md',
        };
    }

    /**
     * Credits the wallet for a confirmed top-up. Safe to call repeatedly: the row is
     * locked and `credited_at` makes every call after the first a no-op.
     */
    public function creditWallet(PaymentTopUp $topUp, array $details, ?string $providerStatus): void
    {
        DB::transaction(function () use ($topUp, $details, $providerStatus): void {
            $lockedTopUp = PaymentTopUp::query()
                ->whereKey($topUp->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedTopUp->credited_at !== null) {
                Log::channel('payments')->info('Top-up wallet credit skipped because top-up was already credited', [
                    'top_up_uuid' => $lockedTopUp->uuid,
                    'provider' => $lockedTopUp->provider,
                    'wallet_id' => $lockedTopUp->wallet_id,
                    'credited_at' => $lockedTopUp->credited_at?->toIso8601String(),
                    'status' => $lockedTopUp->status,
                ]);

                return;
            }

            $wallet = Wallet::query()
                ->whereKey($lockedTopUp->wallet_id)
                ->lockForUpdate()
                ->firstOrFail();

            $providerLabel = self::providerLabel($lockedTopUp->provider);
            $channel = PaymentChannel::ofTopUp($lockedTopUp);

            $credit = $this->wallets->credit(
                $wallet,
                (float) $lockedTopUp->amount,
                WalletTransaction::TYPE_TOP_UP,
                'Wallet top-up via '.$providerLabel,
                [
                    'payment_top_up_id' => $lockedTopUp->uuid,
                    'provider' => $providerLabel,
                    'payment_method' => $lockedTopUp->payment_method,
                    'channel' => $channel,
                    'channel_label' => PaymentChannel::label($channel, $lockedTopUp->card_brand, $lockedTopUp->card_last4),
                    'card_brand' => $lockedTopUp->card_brand,
                    'card_last4' => $lockedTopUp->card_last4,
                    'provider_reference' => $lockedTopUp->provider_reference,
                    'provider_order_id' => $lockedTopUp->provider_order_id,
                    'provider_checkout_id' => $lockedTopUp->provider_checkout_id,
                    'provider_rrn' => $lockedTopUp->provider_rrn,
                    'provider_status' => $providerStatus,
                    'details' => $details,
                ],
                $lockedTopUp,
            );

            if ($lockedTopUp->access_location !== null) {
                $credit->forceFill(['access_location' => $lockedTopUp->access_location])->save();
            }

            $lockedTopUp->forceFill([
                'status' => PaymentTopUp::STATUS_PAID,
                'provider_status' => $providerStatus,
                'raw_details' => $details,
                'credited_at' => now(),
            ])->save();

            Log::channel('payments')->info('Top-up wallet credit completed', [
                'top_up_uuid' => $lockedTopUp->uuid,
                'provider' => $lockedTopUp->provider,
                'wallet_id' => $wallet->id,
                'user_id' => $lockedTopUp->user_id,
                'amount' => $lockedTopUp->amount,
                'currency' => $lockedTopUp->currency,
                'provider_reference' => $lockedTopUp->provider_reference,
                'provider_order_id' => $lockedTopUp->provider_order_id,
                'provider_rrn' => $lockedTopUp->provider_rrn,
                'provider_status' => $providerStatus,
                'credited_at' => $lockedTopUp->credited_at?->toIso8601String(),
            ]);
        });
    }

    /**
     * Applies a refund the provider has confirmed: debits the customer-paid part of the
     * wallet, marks the refund succeeded and the top-up refunded once fully returned.
     */
    public function settleRefund(PaymentRefund $refund, mixed $rawResponse, ?string $providerStatus, string $description): PaymentRefund
    {
        return DB::transaction(function () use ($refund, $rawResponse, $providerStatus, $description): PaymentRefund {
            $lockedRefund = PaymentRefund::query()
                ->whereKey($refund->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRefund->status === PaymentRefund::STATUS_SUCCEEDED) {
                return $lockedRefund;
            }

            $lockedTopUp = PaymentTopUp::query()
                ->whereKey($lockedRefund->payment_top_up_id)
                ->lockForUpdate()
                ->firstOrFail();

            $wallet = Wallet::query()
                ->whereKey($lockedRefund->wallet_id)
                ->lockForUpdate()
                ->firstOrFail();

            $maxRefundable = $this->refundableAmount($lockedTopUp);
            if ((float) $lockedRefund->amount > $maxRefundable) {
                $lockedRefund->forceFill([
                    'status' => PaymentRefund::STATUS_FAILED,
                    'provider_status' => 'local_refund_limit_exceeded',
                    'raw_response' => $rawResponse,
                    'processed_at' => now(),
                ])->save();

                throw ValidationException::withMessages([
                    'amount' => [sprintf('Suma maximă disponibilă pentru refund este %.2f %s.', $maxRefundable, $lockedRefund->currency)],
                ]);
            }

            $transaction = $this->wallets->debitOwnCredit(
                $wallet,
                (float) $lockedRefund->amount,
                WalletTransaction::TYPE_REFUND,
                $description,
                [
                    'payment_refund_id' => $lockedRefund->uuid,
                    'payment_top_up_id' => $lockedTopUp->uuid,
                    'provider' => self::providerLabel($lockedTopUp->provider),
                    'provider_order_id' => $lockedRefund->provider_order_id,
                    'provider_checkout_id' => $lockedRefund->provider_checkout_id,
                    'provider_rrn' => $lockedRefund->provider_rrn,
                    'refund_reason' => $lockedRefund->reason,
                    'refund_kind' => $lockedRefund->kind,
                    'channel' => PaymentChannel::ofTopUp($lockedTopUp),
                    'card_brand' => $lockedTopUp->card_brand,
                    'card_last4' => $lockedTopUp->card_last4,
                ],
                $lockedRefund,
            );

            $lockedRefund->forceFill([
                'wallet_transaction_id' => $transaction->id,
                'status' => PaymentRefund::STATUS_SUCCEEDED,
                'provider_status' => $providerStatus,
                'raw_response' => $rawResponse,
                'processed_at' => now(),
            ])->save();

            if ($this->refundedAmount($lockedTopUp->fresh()) >= round((float) $lockedTopUp->amount, 2)) {
                $lockedTopUp->forceFill([
                    'status' => PaymentTopUp::STATUS_REFUNDED,
                ])->save();
            }

            Log::channel('payments')->info('Top-up refund settled', [
                'payment_refund_uuid' => $lockedRefund->uuid,
                'top_up_uuid' => $lockedTopUp->uuid,
                'provider' => $lockedTopUp->provider,
                'wallet_transaction_id' => $transaction->id,
                'amount' => $lockedRefund->amount,
                'currency' => $lockedRefund->currency,
            ]);

            return $lockedRefund->fresh();
        });
    }

    /**
     * Records money that left outside our API calls:
     *  - manual_refund: the refund was made directly at the bank / processor (e.g. pay.filmoteca.md,
     *    which no longer answers). Same limits as a normal refund: only unspent customer credit.
     *  - chargeback: the customer's bank took the money back. It is recorded in full (it already
     *    left), and the wallet loses as much customer-paid credit as it still has.
     */
    public function recordManualRefund(
        PaymentTopUp $topUp,
        float $amount,
        string $reason,
        string $kind,
        ?string $externalReference = null,
        ?User $admin = null,
    ): PaymentRefund {
        $amount = round(abs($amount), 2);
        $reason = trim($reason);

        if (! in_array($kind, [PaymentRefund::KIND_MANUAL, PaymentRefund::KIND_CHARGEBACK], true)) {
            throw ValidationException::withMessages(['kind' => ['Tip de înregistrare necunoscut.']]);
        }

        if (! in_array($topUp->status, [PaymentTopUp::STATUS_PAID, PaymentTopUp::STATUS_REFUNDED], true) || $topUp->credited_at === null) {
            throw ValidationException::withMessages(['top_up' => ['Doar plățile achitate pot avea rambursări.']]);
        }

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => ['Suma trebuie să fie pozitivă.']]);
        }

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => ['Motivul este obligatoriu (cel mult 500 de caractere).']]);
        }

        $notYetReturned = round((float) $topUp->amount - $this->refundedAmount($topUp), 2);
        if ($amount > $notYetReturned) {
            throw ValidationException::withMessages([
                'amount' => [sprintf('Din această plată au rămas nereturnați %.2f %s.', $notYetReturned, $topUp->currency)],
            ]);
        }

        $refund = PaymentRefund::query()->create([
            'uuid' => (string) Str::uuid(),
            'payment_top_up_id' => $topUp->id,
            'user_id' => $topUp->user_id,
            'wallet_id' => $topUp->wallet_id,
            'provider' => $topUp->provider,
            'kind' => $kind,
            'external_reference' => $externalReference !== null && trim($externalReference) !== '' ? trim($externalReference) : null,
            'requested_by_admin_id' => $admin?->id,
            'provider_order_id' => $topUp->provider_order_id,
            'provider_checkout_id' => (string) ($topUp->provider_checkout_id ?? ''),
            'provider_rrn' => (string) ($topUp->provider_rrn ?? ''),
            'amount' => $amount,
            'currency' => $topUp->currency,
            'reason' => $reason,
            'status' => PaymentRefund::STATUS_REQUESTED,
            'raw_request' => ['recorded_manually' => true, 'kind' => $kind],
        ]);

        if ($kind === PaymentRefund::KIND_MANUAL) {
            return $this->settleRefund($refund, ['recorded_manually' => true], 'manual', 'Manual refund recorded by admin');
        }

        return DB::transaction(function () use ($refund): PaymentRefund {
            $lockedRefund = PaymentRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            $lockedTopUp = PaymentTopUp::query()->whereKey($lockedRefund->payment_top_up_id)->lockForUpdate()->firstOrFail();
            $wallet = Wallet::query()->whereKey($lockedRefund->wallet_id)->lockForUpdate()->firstOrFail();

            // The money is gone either way; take back what the customer has not spent yet.
            $walletDebit = min((float) $lockedRefund->amount, $this->ownCreditBalance($wallet));
            $transaction = null;

            if ($walletDebit > 0) {
                $transaction = $this->wallets->debitOwnCredit(
                    $wallet,
                    $walletDebit,
                    WalletTransaction::TYPE_REFUND,
                    'Chargeback',
                    [
                        'payment_refund_id' => $lockedRefund->uuid,
                        'payment_top_up_id' => $lockedTopUp->uuid,
                        'provider' => self::providerLabel($lockedTopUp->provider),
                        'kind' => PaymentRefund::KIND_CHARGEBACK,
                        'refund_reason' => $lockedRefund->reason,
                        'channel' => PaymentChannel::ofTopUp($lockedTopUp),
                        'card_brand' => $lockedTopUp->card_brand,
                        'card_last4' => $lockedTopUp->card_last4,
                    ],
                    $lockedRefund,
                );
            }

            $lockedRefund->forceFill([
                'wallet_transaction_id' => $transaction?->id,
                'status' => PaymentRefund::STATUS_SUCCEEDED,
                'provider_status' => 'chargeback',
                'raw_response' => [
                    'wallet_debited' => round($walletDebit, 2),
                    'not_recovered' => round((float) $lockedRefund->amount - $walletDebit, 2),
                ],
                'processed_at' => now(),
            ])->save();

            if ($this->refundedAmount($lockedTopUp->fresh()) >= round((float) $lockedTopUp->amount, 2)) {
                $lockedTopUp->forceFill(['status' => PaymentTopUp::STATUS_REFUNDED])->save();
            }

            Log::channel('payments')->warning('Chargeback recorded', [
                'payment_refund_uuid' => $lockedRefund->uuid,
                'top_up_uuid' => $lockedTopUp->uuid,
                'amount' => $lockedRefund->amount,
                'wallet_debited' => round($walletDebit, 2),
            ]);

            return $lockedRefund->fresh();
        });
    }

    public function refundedAmount(PaymentTopUp $topUp): float
    {
        return round((float) $topUp->refunds()
            ->where('status', PaymentRefund::STATUS_SUCCEEDED)
            ->sum('amount'), 2);
    }

    public function refundableAmount(PaymentTopUp $topUp): float
    {
        $topUp->loadMissing('wallet');
        $alreadyRefunded = $this->refundedAmount($topUp);
        $remainingTopUpAmount = max(0, round((float) $topUp->amount - $alreadyRefunded, 2));
        $ownBalance = $this->ownCreditBalance($topUp->wallet);

        return round(min($remainingTopUpAmount, $ownBalance), 2);
    }

    public function ownCreditBalance(?Wallet $wallet): float
    {
        if ($wallet === null) {
            return 0.0;
        }

        $meta = $wallet->meta ?? [];

        return round((float) ($meta['own_credit_balance'] ?? $wallet->balance_amount ?? 0), 2);
    }
}
