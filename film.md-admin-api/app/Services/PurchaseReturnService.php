<?php

namespace App\Services;

use App\Models\ContentEntitlement;
use App\Models\Offer;
use App\Models\ReportingSale;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Takes back a film purchase (it did not play, bought by mistake…): the credits go back to the
 * wallet in the same sources they were paid with, access to the film ends, and the sale is
 * zeroed in the rights reporting. Getting the money back on a card is a separate top-up refund.
 */
class PurchaseReturnService
{
    public function __construct(
        protected WalletService $wallets,
        protected RightsReportingService $reporting,
    ) {}

    /** The film access a wallet purchase paid for (admin works from the transactions list). */
    public function entitlementForPurchase(WalletTransaction $purchase): ?ContentEntitlement
    {
        if ($purchase->type !== WalletTransaction::TYPE_PURCHASE) {
            return null;
        }

        $sale = ReportingSale::query()->where('wallet_transaction_id', $purchase->id)->first();
        if ($sale?->content_entitlement_id !== null) {
            return ContentEntitlement::query()->find($sale->content_entitlement_id);
        }

        if ($purchase->reference_type !== (new Offer)->getMorphClass() || $purchase->reference_id === null) {
            return null;
        }

        $at = $purchase->processed_at ?? $purchase->created_at ?? now();

        return ContentEntitlement::query()
            ->where('user_id', $purchase->user_id)
            ->where('offer_id', $purchase->reference_id)
            ->where('price_amount', round(abs((float) $purchase->amount), 2))
            ->whereBetween('granted_at', [$at->copy()->subMinutes(10), $at->copy()->addMinutes(10)])
            ->orderBy('id')
            ->first();
    }

    public function isReturned(WalletTransaction $purchase): bool
    {
        return WalletTransaction::query()
            ->where('type', WalletTransaction::TYPE_REFUND)
            ->where('meta->purchase_transaction_id', $purchase->id)
            ->exists();
    }

    /**
     * @return array{entitlement: ContentEntitlement, transaction: WalletTransaction, sale: ?ReportingSale}
     */
    public function returnPurchase(ContentEntitlement $entitlement, string $reason, ?User $admin = null): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => ['Motivul este obligatoriu (cel mult 500 de caractere).']]);
        }

        return DB::transaction(function () use ($entitlement, $reason, $admin): array {
            $locked = ContentEntitlement::query()->whereKey($entitlement->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === ContentEntitlement::STATUS_REVOKED || $locked->revoked_at !== null) {
                throw ValidationException::withMessages(['entitlement' => ['Această achiziție a fost deja returnată.']]);
            }

            if ((float) $locked->price_amount <= 0) {
                throw ValidationException::withMessages(['entitlement' => ['Accesul a fost gratuit; nu există nimic de returnat.']]);
            }

            $sale = ReportingSale::query()->where('content_entitlement_id', $locked->id)->lockForUpdate()->first();
            $purchase = $sale?->wallet_transaction_id !== null
                ? WalletTransaction::query()->find($sale->wallet_transaction_id)
                : $this->reporting->purchaseTransactionForEntitlement($locked);

            if ($purchase === null || $purchase->type !== WalletTransaction::TYPE_PURCHASE) {
                throw ValidationException::withMessages(['entitlement' => ['Nu am găsit plata din portofel pentru această achiziție.']]);
            }

            if (WalletTransaction::query()->where('type', WalletTransaction::TYPE_REFUND)->where('meta->purchase_transaction_id', $purchase->id)->exists()) {
                throw ValidationException::withMessages(['entitlement' => ['Această achiziție a fost deja returnată.']]);
            }

            $wallet = Wallet::query()->whereKey($purchase->wallet_id)->lockForUpdate()->firstOrFail();

            $transaction = $this->wallets->returnPurchase(
                $wallet,
                $purchase,
                'Returnare achiziție',
                [
                    'content_entitlement_id' => $locked->id,
                    'content_id' => $locked->content_id,
                    'content_title' => $purchase->meta['content_title'] ?? null,
                    'content_slug' => $purchase->meta['content_slug'] ?? null,
                    'return_reason' => $reason,
                    'returned_by_admin_id' => $admin?->id,
                ],
                $locked,
            );

            $locked->forceFill([
                'status' => ContentEntitlement::STATUS_REVOKED,
                'revoked_at' => now(),
            ])->save();

            if ($sale !== null) {
                $this->reporting->markReturned($sale, now(), $admin?->id);
            }

            Log::channel('payments')->info('Purchase returned to wallet', [
                'entitlement_id' => $locked->id,
                'purchase_transaction_id' => $purchase->id,
                'return_transaction_id' => $transaction->id,
                'amount' => $transaction->amount,
                'reporting_sale_id' => $sale?->id,
                'admin_id' => $admin?->id,
            ]);

            return ['entitlement' => $locked->fresh(), 'transaction' => $transaction, 'sale' => $sale?->fresh()];
        });
    }
}
