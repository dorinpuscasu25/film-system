<?php

namespace App\Services;

use App\Models\Content;
use App\Models\ContentEntitlement;
use App\Models\Offer;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StorefrontPurchaseService
{
    public function __construct(
        protected WalletService $wallets,
        protected RightsReportingService $reporting,
    ) {}

    /**
     * @return array{wallet: Wallet, transaction: WalletTransaction|null, entitlement: ContentEntitlement, already_owned: bool}
     */
    public function purchase(User $user, Offer $offer, ?string $accessLocation = null, string $salesChannel = 'web', ?string $ipCountry = null): array
    {
        $accessLocation = in_array($accessLocation, ContentEntitlement::ACCESS_LOCATIONS, true)
            ? $accessLocation
            : null;

        $offer->loadMissing('content');
        $content = $offer->content;

        if ($content === null || $content->status !== Content::STATUS_PUBLISHED) {
            throw ValidationException::withMessages([
                'offer' => ['This title is not available for purchase.'],
            ]);
        }

        if (! $offer->isCurrentlyAvailable()) {
            throw ValidationException::withMessages([
                'offer' => ['This offer is not active right now.'],
            ]);
        }

        $this->wallets->ensureWallet($user);

        return DB::transaction(function () use ($user, $offer, $content, $accessLocation, $salesChannel, $ipCountry): array {
            $wallet = $this->wallets->lockWallet($user);
            $lockedOffer = Offer::query()
                ->with('content')
                ->lockForUpdate()
                ->findOrFail($offer->id);
            $now = now();
            if ($lockedOffer->offer_type === Offer::TYPE_RENTAL && ($lockedOffer->accessHours() ?? 0) <= 0) {
                throw ValidationException::withMessages(['offer' => ['Această închiriere nu are o durată de vizionare validă.']]);
            }

            $existingEntitlement = ContentEntitlement::query()
                ->where('user_id', $user->id)
                ->where('content_id', $content->id)
                ->where('offer_id', $lockedOffer->id)
                ->active($now)
                ->latest('granted_at')
                ->first();

            if ($existingEntitlement !== null) {
                return [
                    'wallet' => $wallet->fresh(),
                    'transaction' => null,
                    'entitlement' => $existingEntitlement->loadMissing('content.taxonomies', 'offer'),
                    'already_owned' => true,
                ];
            }

            $transaction = null;
            $priceAmount = round((float) $lockedOffer->price_amount, 2);

            if ($priceAmount > 0) {
                $transaction = $this->wallets->debit(
                    $wallet,
                    $priceAmount,
                    WalletTransaction::TYPE_PURCHASE,
                    sprintf('Purchase access for %s', $content->original_title),
                    [
                        'content_id' => $content->id,
                        'content_title' => $content->original_title,
                        'content_slug' => $content->slug,
                        'offer_id' => $lockedOffer->id,
                        'offer_name' => $lockedOffer->name,
                        'quality' => $lockedOffer->quality,
                        'offer_type' => $lockedOffer->offer_type,
                        'access_location' => $accessLocation,
                    ],
                    $lockedOffer,
                );
            } else {
                $transaction = $this->wallets->recordTransaction(
                    $wallet,
                    WalletTransaction::TYPE_PURCHASE,
                    0,
                    sprintf('Claim free access for %s', $content->original_title),
                    [
                        'content_id' => $content->id,
                        'content_title' => $content->original_title,
                        'content_slug' => $content->slug,
                        'offer_id' => $lockedOffer->id,
                        'offer_name' => $lockedOffer->name,
                        'quality' => $lockedOffer->quality,
                        'offer_type' => $lockedOffer->offer_type,
                        'access_location' => $accessLocation,
                        'is_free_claim' => true,
                    ],
                    $lockedOffer,
                );
            }

            if ($transaction !== null && $accessLocation !== null) {
                $transaction->forceFill(['access_location' => $accessLocation])->save();
            }

            $entitlement = ContentEntitlement::query()->create([
                'user_id' => $user->id,
                'content_id' => $content->id,
                'offer_id' => $lockedOffer->id,
                'access_type' => $lockedOffer->offer_type,
                'quality' => $lockedOffer->quality,
                'status' => ContentEntitlement::STATUS_ACTIVE,
                'currency' => $lockedOffer->currency ?: Wallet::DEFAULT_CURRENCY,
                'access_location' => $accessLocation,
                'price_amount' => $priceAmount,
                'granted_at' => $now,
                'starts_at' => $lockedOffer->offer_type === Offer::TYPE_RENTAL ? null : $now,
                'expires_at' => $lockedOffer->offer_type === Offer::TYPE_RENTAL ? null : $this->resolveExpiry($lockedOffer, $now),
                'activation_deadline_at' => $lockedOffer->offer_type === Offer::TYPE_RENTAL ? $now->copy()->addDays(ContentEntitlement::ACTIVATION_WINDOW_DAYS) : null,
                // Snapshot the purchased duration: later plan edits must not alter it.
                'rental_duration_seconds' => $lockedOffer->offer_type === Offer::TYPE_RENTAL ? max(1, (int) $lockedOffer->accessHours()) * 3600 : null,
                'meta' => [
                    'content_slug' => $content->slug,
                    'offer_name' => $lockedOffer->name,
                    'playback_url' => $lockedOffer->playback_url,
                    'sales_channel' => $salesChannel,
                    // Supporting evidence for the RM / export classification (spec §16.16).
                    'ip_country' => $ipCountry !== null ? strtoupper($ipCountry) : null,
                ],
            ]);

            $this->reporting->capturePurchase($entitlement, $transaction);

            return [
                'wallet' => $wallet->fresh(),
                'transaction' => $transaction?->fresh(),
                'entitlement' => $entitlement->loadMissing('content.taxonomies', 'offer'),
                'already_owned' => false,
            ];
        });
    }

    public function resolveActiveEntitlement(User $user, Content $content, ?string $quality = null): ?ContentEntitlement
    {
        return ContentEntitlement::query()
            ->where('user_id', $user->id)
            ->where('content_id', $content->id)
            ->when($quality !== null, fn ($q) => $q->where('quality', $quality))
            ->with('offer')
            ->active()
            ->orderByRaw("case quality when '4K' then 5 when 'Full HD' then 4 when 'HD' then 3 when 'SD' then 2 else 1 end desc")
            ->orderByRaw("case when access_type = 'lifetime' then 0 else 1 end")
            ->orderByDesc('expires_at')
            ->orderByDesc('granted_at')
            ->first();
    }

    protected function resolveExpiry(Offer $offer, CarbonInterface $now): ?CarbonInterface
    {
        if ($offer->offer_type === Offer::TYPE_LIFETIME) {
            return null;
        }

        // A rental runs for its hours, or for its days counted in hours; free offers without a length never end.
        $hours = max((int) ($offer->accessHours() ?? 0), 0);

        return $hours > 0
            ? $now->copy()->addHours($hours)
            : null;
    }
}
