<?php

namespace App\Services\Payments\CyberSource;

use App\Models\SavedPaymentCard;
use App\Models\User;
use App\Models\Wallet;
use App\Support\PaymentChannel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Victoriabank\CyberSource\Requests;
use Victoriabank\CyberSource\VbCyberSource;

/**
 * Cards kept as CyberSource TMS tokens (bank scenario B, customer-initiated top-ups only).
 *
 *   save      the first payment with the card: Unified Checkout sale + 3-D Secure + TOKEN_CREATE (one request),
 *             see CyberSourcePaymentService; its NTID is kept for the later merchant-initiated charges
 *   retrieve  GET    /tms/v2/customers/{customer}/payment-instruments/{pi}          refresh()
 *   update    PATCH  /tms/v2/customers/{customer}/payment-instruments/{pi}          makeDefault()
 *   delete    DELETE /tms/v2/customers/{customer}/payment-instruments/{pi}          delete()
 *             DELETE /tms/v2/customers/{customer} when the account is deleted       forgetUser()
 *
 * Later payments with a saved card are merchant-initiated sales with the tokens and that NTID (R5), no CVV.
 */
class SavedCardService
{
    public function __construct(protected CyberSourceSdkFactory $sdk) {}

    /** @return Collection<int, SavedPaymentCard> */
    public function activeCards(User $user): Collection
    {
        return SavedPaymentCard::query()
            ->where('user_id', $user->id)
            ->active()
            ->orderByDesc('is_default')
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get();
    }

    /** The user's TMS customer, once a first card was saved (cards are added under it, R2). */
    public function customerId(User $user): ?string
    {
        $id = SavedPaymentCard::query()
            ->where('user_id', $user->id)
            ->whereNotNull('customer_id')
            ->whereNull('raw->customer_deleted_at')
            ->latest('id')
            ->value('customer_id');

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Stores the tokens of a verified 0.00 Account Verification. Returns the active card to pay with
     * (an existing one when the customer saved the same card again).
     *
     * @param  array<string, mixed>  $tokens  Requests::tokensFrom()
     * @param  array<string, mixed>  $tx  GET /tss/v2/transactions/{id} of the verification
     */
    public function activate(SavedPaymentCard $card, array $tokens, array $tx, string $verificationId): SavedPaymentCard
    {
        $customerId = (string) ($tokens['customerId'] ?? '');
        $instrumentId = (string) ($tokens['paymentInstrumentId'] ?? '');

        if ($customerId === '' || $instrumentId === '') {
            $this->fail($card, 'tokens_missing');

            throw ValidationException::withMessages(['card' => ['Cardul a fost verificat, dar banca nu a returnat tokenul. Încearcă din nou.']]);
        }

        $same = SavedPaymentCard::query()
            ->where('user_id', $card->user_id)
            ->active()
            ->whereKeyNot($card->id)
            ->where(function ($query) use ($instrumentId, $tokens): void {
                $query->where('payment_instrument_id', $instrumentId);
                if (filled($tokens['instrumentIdentifierId'] ?? null)) {
                    $query->orWhere('instrument_identifier_id', $tokens['instrumentIdentifierId']);
                }
            })
            ->first();

        if ($same !== null) {
            // The same card saved twice: keep the first one; a second payment instrument is removed.
            if ($same->payment_instrument_id !== $instrumentId) {
                $this->deleteRemote($customerId, $instrumentId, $card->uuid);
            }
            $card->forceFill(['status' => SavedPaymentCard::STATUS_FAILED, 'raw' => [...((array) $card->raw), 'duplicate_of' => $same->uuid]])->save();

            return $same;
        }

        $paymentCard = (array) ($tx['paymentInformation']['card'] ?? []);
        $type = $tokens['cardType'] ?? $paymentCard['type'] ?? $tx['paymentAccountInformation']['card']['type'] ?? null;
        $suffix = preg_replace('/\D/', '', (string) ($paymentCard['suffix'] ?? ''));

        $card->forceFill([
            'status' => SavedPaymentCard::STATUS_ACTIVE,
            'verification_id' => $verificationId,
            'customer_id' => $customerId,
            'payment_instrument_id' => $instrumentId,
            'instrument_identifier_id' => $tokens['instrumentIdentifierId'] ?? null,
            'card_brand' => PaymentChannel::brandFromCardType(is_string($type) ? $type : null),
            'card_last4' => strlen($suffix) >= 4 ? substr($suffix, -4) : null,
            'expiration_month' => $this->month($paymentCard['expirationMonth'] ?? null),
            'expiration_year' => $this->year($paymentCard['expirationYear'] ?? null),
            'verified_at' => now(),
            // NTID of the transaction that stored the card: previousTransactionId of every later MIT (R5).
            'raw' => [...((array) $card->raw), 'network_transaction_id' => $this->validNtid($tokens['networkTransactionId'] ?? null)],
        ])->save();

        // Retrieve the token we just got: it must be ACTIVE, and it fills in what the verification lacked.
        $this->refresh($card);

        return $card->fresh();
    }

    /**
     * NTID of the transaction that stored the card. Cards saved before 2026-12-09 (0.00 verification) did not
     * keep it: it is read once from that transaction (GET /tss/v2/transactions/{verification_id}) and kept.
     */
    public function networkTransactionId(SavedPaymentCard $card): ?string
    {
        $ntid = $this->validNtid(((array) $card->raw)['network_transaction_id'] ?? null);
        if ($ntid !== null || blank($card->verification_id)) {
            return $ntid;
        }

        try {
            $response = $this->vb()->getTransaction((string) $card->verification_id);
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('CyberSource NTID lookup failed', [
                'saved_card_uuid' => $card->uuid,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }

        $ntid = (int) ($response['httpStatus'] ?? 0) === 200 && is_array($response['data'] ?? null)
            ? $this->validNtid(Requests::tokensFrom($response['data'])['networkTransactionId'] ?? null)
            : null;

        if ($ntid !== null) {
            $card->forceFill(['raw' => [...((array) $card->raw), 'network_transaction_id' => $ntid]])->save();
        }

        return $ntid;
    }

    protected function validNtid(mixed $value): ?string
    {
        // Visa: 15 digits; Mastercard: MMDD + 9 characters, padded with spaces by CyberSource.
        $value = is_string($value) ? trim($value) : null;

        return $value !== null && preg_match(Requests::ntidPattern(), $value) ? $value : null;
    }

    public function fail(SavedPaymentCard $card, string $reason): void
    {
        $card->forceFill(['status' => SavedPaymentCard::STATUS_FAILED, 'raw' => [...((array) $card->raw), 'failure' => $reason]])->save();
    }

    /** Retrieve token: GET the payment instrument and keep brand / last 4 / expiry / state in sync. */
    public function refresh(SavedPaymentCard $card): SavedPaymentCard
    {
        if (blank($card->customer_id) || blank($card->payment_instrument_id)) {
            return $card;
        }

        try {
            $response = $this->vb()->send(null, 'GET', Requests::paymentInstrumentPath($card->customer_id, $card->payment_instrument_id));
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('CyberSource payment instrument retrieve failed', [
                'saved_card_uuid' => $card->uuid,
                'message' => $exception->getMessage(),
            ]);

            return $card;
        }

        $status = (int) ($response['httpStatus'] ?? 0);
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];

        if ($status === 404 || strtoupper((string) ($data['state'] ?? 'ACTIVE')) === 'CLOSED') {
            // Removed at CyberSource (or by the issuer): it can no longer pay.
            $card->forceFill(['status' => SavedPaymentCard::STATUS_DELETED, 'deleted_at' => now(), 'is_default' => false])->save();

            return $card->fresh();
        }

        if ($status !== 200) {
            return $card;
        }

        $remote = (array) ($data['card'] ?? []);
        $number = (string) ($data['_embedded']['instrumentIdentifier']['card']['number'] ?? '');
        $digits = preg_replace('/\D/', '', substr($number, -4));
        $type = $remote['type'] ?? null;

        $card->forceFill([
            'card_brand' => PaymentChannel::brandFromCardType(is_string($type) ? $type : null) ?? $card->card_brand,
            'card_last4' => strlen((string) $digits) === 4 ? $digits : $card->card_last4,
            'expiration_month' => $this->month($remote['expirationMonth'] ?? null) ?? $card->expiration_month,
            'expiration_year' => $this->year($remote['expirationYear'] ?? null) ?? $card->expiration_year,
            'instrument_identifier_id' => $data['_embedded']['instrumentIdentifier']['id'] ?? $data['instrumentIdentifier']['id'] ?? $card->instrument_identifier_id,
            'is_default' => array_key_exists('default', $data) ? (bool) $data['default'] : $card->is_default,
            'raw' => [...((array) $card->raw), 'retrieved_at' => now()->toIso8601String(), 'state' => $data['state'] ?? null],
        ])->save();

        return $card->fresh();
    }

    /**
     * Update token: make this card the customer's default payment instrument. The Unified Checkout
     * payment session works on the TMS customer, so the card the customer picked has to be the default.
     */
    public function makeDefault(SavedPaymentCard $card): SavedPaymentCard
    {
        if ($card->status !== SavedPaymentCard::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['card' => ['Cardul nu mai este disponibil.']]);
        }

        $hasOthers = SavedPaymentCard::query()
            ->where('user_id', $card->user_id)
            ->where('customer_id', $card->customer_id)
            ->active()
            ->whereKeyNot($card->id)
            ->exists();

        if (! $card->is_default && $hasOthers) {
            try {
                $response = $this->vb()->updatePaymentInstrument($card->customer_id, $card->payment_instrument_id, isDefault: true);
            } catch (\Throwable $exception) {
                Log::channel('payments')->warning('CyberSource payment instrument update failed', [
                    'saved_card_uuid' => $card->uuid,
                    'message' => $exception->getMessage(),
                ]);

                throw ValidationException::withMessages(['card' => ['Nu am putut selecta cardul. Încearcă din nou.']]);
            }

            if (! in_array((int) ($response['httpStatus'] ?? 0), [200, 201], true)) {
                if ((int) ($response['httpStatus'] ?? 0) === 404) {
                    $card->forceFill(['status' => SavedPaymentCard::STATUS_DELETED, 'deleted_at' => now(), 'is_default' => false])->save();
                }

                throw ValidationException::withMessages(['card' => ['Banca nu a acceptat selectarea cardului.']]);
            }
        }

        DB::transaction(function () use ($card): void {
            SavedPaymentCard::query()
                ->where('user_id', $card->user_id)
                ->where('customer_id', $card->customer_id)
                ->whereKeyNot($card->id)
                ->update(['is_default' => false]);
            $card->forceFill(['is_default' => true])->save();
        });

        return $card->fresh();
    }

    /** Delete token: the payment instrument goes at CyberSource first, then here. */
    public function delete(SavedPaymentCard $card): void
    {
        if ($card->status === SavedPaymentCard::STATUS_DELETED) {
            return;
        }

        if ($card->status === SavedPaymentCard::STATUS_ACTIVE) {
            // TMS refuses to delete the default instrument while the customer has others: hand the role on first.
            $next = SavedPaymentCard::query()
                ->where('user_id', $card->user_id)
                ->where('customer_id', $card->customer_id)
                ->active()
                ->whereKeyNot($card->id)
                ->orderByDesc('last_used_at')
                ->orderByDesc('id')
                ->first();

            if ($card->is_default && $next !== null) {
                $this->makeDefault($next);
            }

            if (! $this->deleteRemote((string) $card->customer_id, (string) $card->payment_instrument_id, $card->uuid)) {
                throw ValidationException::withMessages(['card' => ['Nu am putut șterge cardul. Încearcă din nou.']]);
            }
        }

        $card->forceFill(['status' => SavedPaymentCard::STATUS_DELETED, 'deleted_at' => now(), 'is_default' => false])->save();
    }

    /** Account deletion: the whole TMS customer (all of its cards) is removed at CyberSource. */
    public function forgetUser(User $user): void
    {
        $customers = SavedPaymentCard::query()->where('user_id', $user->id)->whereNotNull('customer_id')->distinct()->pluck('customer_id');

        foreach ($customers as $customerId) {
            try {
                $response = $this->vb()->deleteCustomer((string) $customerId);
                $ok = in_array((int) ($response['httpStatus'] ?? 0), [200, 204, 404], true);
            } catch (\Throwable $exception) {
                $ok = false;
            }

            if (! $ok) {
                Log::channel('payments')->critical('CyberSource customer could not be deleted with the account — delete it in Business Center', [
                    'user_id' => $user->id,
                    'customer_id' => $customerId,
                ]);
            }
        }

        SavedPaymentCard::query()->where('user_id', $user->id)->get()->each(function (SavedPaymentCard $card): void {
            $card->forceFill([
                'status' => SavedPaymentCard::STATUS_DELETED,
                'deleted_at' => $card->deleted_at ?? now(),
                'is_default' => false,
                'raw' => [...((array) $card->raw), 'customer_deleted_at' => now()->toIso8601String()],
            ])->save();
        });
    }

    protected function deleteRemote(string $customerId, string $instrumentId, string $cardUuid): bool
    {
        if ($customerId === '' || $instrumentId === '') {
            return true;
        }

        try {
            $response = $this->vb()->deletePaymentInstrument($customerId, $instrumentId);
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('CyberSource payment instrument delete failed', [
                'saved_card_uuid' => $cardUuid,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }

        // 404: already gone at CyberSource, which is what we wanted.
        $ok = in_array((int) ($response['httpStatus'] ?? 0), [200, 204, 404], true);

        if (! $ok) {
            Log::channel('payments')->warning('CyberSource payment instrument delete refused', [
                'saved_card_uuid' => $cardUuid,
                'http_status' => $response['httpStatus'] ?? null,
                'body' => $response['data'] ?? null,
            ]);
        }

        return $ok;
    }

    protected function month(mixed $value): ?string
    {
        $value = preg_replace('/\D/', '', (string) $value);

        return $value !== '' && (int) $value >= 1 && (int) $value <= 12 ? str_pad((string) (int) $value, 2, '0', STR_PAD_LEFT) : null;
    }

    protected function year(mixed $value): ?string
    {
        $value = preg_replace('/\D/', '', (string) $value);

        return strlen((string) $value) === 4 ? $value : (strlen((string) $value) === 2 ? '20'.$value : null);
    }

    protected function vb(): VbCyberSource
    {
        return $this->sdk->make(Wallet::DEFAULT_CURRENCY);
    }
}
