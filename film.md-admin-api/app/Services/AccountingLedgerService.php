<?php

namespace App\Services;

use App\Models\AppleIapTransaction;
use App\Models\PaymentRefund;
use App\Models\PaymentTopUp;
use App\Support\PaymentChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AccountingLedgerService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     items: Collection<int, array<string, mixed>>,
     *     summary: array<string, mixed>,
     *     options: array<string, mixed>
     * }
     */
    public function build(array $filters = []): array
    {
        $direction = (string) Arr::get($filters, 'direction', 'all');
        $status = (string) Arr::get($filters, 'status', 'accounted');
        $channel = trim((string) Arr::get($filters, 'channel', ''));
        $bankChannels = $channel !== PaymentChannel::APP_STORE;

        $items = collect();

        if ($bankChannels && $direction !== 'outflow' && $status !== PaymentRefund::STATUS_SUCCEEDED) {
            $items = $items->merge(
                $this->topUpQuery($filters)
                    ->get()
                    ->map(fn (PaymentTopUp $topUp): array => $this->topUpRow($topUp)),
            );
        }

        if ($bankChannels && $direction !== 'inflow' && ! in_array($status, [
            PaymentTopUp::STATUS_PAID,
            PaymentTopUp::STATUS_REFUNDED,
            PaymentTopUp::STATUS_PENDING,
            PaymentTopUp::STATUS_REDIRECT_CREATED,
            PaymentTopUp::STATUS_PROCESSING,
            PaymentTopUp::STATUS_CANCELED,
        ], true)) {
            $items = $items->merge(
                $this->refundQuery($filters)
                    ->get()
                    ->map(fn (PaymentRefund $refund): array => $this->refundRow($refund)),
            );
        }

        if (($channel === '' || $channel === PaymentChannel::APP_STORE) && $this->appStoreApplies($filters, $status)) {
            $items = $items->merge($this->appStoreRows($filters, $direction));
        }

        $items = $items
            ->sortByDesc(fn (array $row): string => (string) ($row['processed_at'] ?? ''))
            ->values();

        return [
            'items' => $items,
            'summary' => $this->summary($items),
            'options' => $this->options(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function topUpQuery(array $filters): Builder
    {
        $query = PaymentTopUp::query()
            ->with(['user', 'billingAddress'])
            ->latest('credited_at')
            ->latest('id');

        $this->applyDateFilters($query, $filters, 'COALESCE(credited_at, created_at)');
        $this->applyTopUpBillingFilters($query, $filters);
        $this->applyChannelFilter($query, $filters);
        $this->applyTopUpStatusFilter($query, (string) Arr::get($filters, 'status', 'accounted'));
        $this->applyTopUpSearch($query, trim((string) Arr::get($filters, 'search', '')));

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function refundQuery(array $filters): Builder
    {
        $query = PaymentRefund::query()
            ->with(['user', 'topUp.billingAddress'])
            ->latest('processed_at')
            ->latest('id');

        $this->applyDateFilters($query, $filters, 'COALESCE(processed_at, created_at)');
        $this->applyRefundBillingFilters($query, $filters);
        $channel = trim((string) Arr::get($filters, 'channel', ''));
        if ($channel !== '') {
            $query->whereHas('topUp', fn (Builder $topUpQuery) => $this->applyChannelFilter($topUpQuery, $filters));
        }
        $this->applyRefundStatusFilter($query, (string) Arr::get($filters, 'status', 'accounted'));
        $this->applyRefundSearch($query, trim((string) Arr::get($filters, 'search', '')));

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function applyDateFilters(Builder $query, array $filters, string $columnExpression): void
    {
        $from = $this->dateFilter($filters, 'from', true);
        $to = $this->dateFilter($filters, 'to', false);

        if ($from !== null) {
            $query->whereRaw("{$columnExpression} >= ?", [$from]);
        }

        if ($to !== null) {
            $query->whereRaw("{$columnExpression} <= ?", [$to]);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function dateFilter(array $filters, string $key, bool $startOfDay): ?Carbon
    {
        $value = trim((string) Arr::get($filters, $key, ''));

        if ($value === '') {
            return null;
        }

        $date = Carbon::parse($value);

        return $startOfDay ? $date->startOfDay() : $date->endOfDay();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function applyTopUpBillingFilters(Builder $query, array $filters): void
    {
        $countryCode = strtoupper(trim((string) Arr::get($filters, 'country_code', '')));
        $region = trim((string) Arr::get($filters, 'administrative_area', ''));
        $market = (string) Arr::get($filters, 'market', 'all');

        if ($countryCode !== '') {
            $query->where('billing_address->country_code', $countryCode);
        }

        if ($region !== '') {
            $query->where('billing_address->administrative_area', $region);
        }

        if ($market === 'domestic') {
            $query->where('billing_address->country_code', 'MD');
        } elseif ($market === 'international') {
            $query->where('billing_address->country_code', '!=', 'MD');
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function applyRefundBillingFilters(Builder $query, array $filters): void
    {
        $countryCode = strtoupper(trim((string) Arr::get($filters, 'country_code', '')));
        $region = trim((string) Arr::get($filters, 'administrative_area', ''));
        $market = (string) Arr::get($filters, 'market', 'all');

        if ($countryCode === '' && $region === '' && $market === 'all') {
            return;
        }

        $query->whereHas('topUp', function (Builder $topUpQuery) use ($countryCode, $region, $market): void {
            if ($countryCode !== '') {
                $topUpQuery->where('billing_address->country_code', $countryCode);
            }

            if ($region !== '') {
                $topUpQuery->where('billing_address->administrative_area', $region);
            }

            if ($market === 'domestic') {
                $topUpQuery->where('billing_address->country_code', 'MD');
            } elseif ($market === 'international') {
                $topUpQuery->where('billing_address->country_code', '!=', 'MD');
            }
        });
    }

    /** @param  array<string, mixed>  $filters */
    protected function applyChannelFilter(Builder $query, array $filters): void
    {
        $channel = trim((string) Arr::get($filters, 'channel', ''));
        if ($channel === '') {
            return;
        }

        // Rows saved before the channel column existed are recognised by their provider.
        $query->where(function (Builder $nested) use ($channel): void {
            $nested->where('channel', $channel);

            $legacyProvider = match ($channel) {
                PaymentTopUp::CHANNEL_CARD_LEGACY => PaymentTopUp::PROVIDER_PAY_FILMOTECA,
                PaymentTopUp::CHANNEL_MIA => PaymentTopUp::PROVIDER_MIA,
                PaymentTopUp::CHANNEL_CARD => PaymentTopUp::PROVIDER_CYBERSOURCE,
                default => null,
            };

            if ($legacyProvider !== null) {
                $nested->orWhere(fn (Builder $old) => $old->whereNull('channel')->where('provider', $legacyProvider));
            }
        });
    }

    /**
     * App Store packs have no billing address; they are left out when the ledger is filtered by
     * country / region / market, and when a bank-only status is asked for.
     *
     * @param  array<string, mixed>  $filters
     */
    protected function appStoreApplies(array $filters, string $status): bool
    {
        if (trim((string) Arr::get($filters, 'country_code', '')) !== ''
            || trim((string) Arr::get($filters, 'administrative_area', '')) !== ''
            || ! in_array((string) Arr::get($filters, 'market', 'all'), ['all', ''], true)) {
            return false;
        }

        return in_array($status, ['accounted', 'all', PaymentTopUp::STATUS_PAID, PaymentTopUp::STATUS_REFUNDED, PaymentRefund::STATUS_SUCCEEDED], true);
    }

    /**
     * App Store credit packs: an inflow when credited, an outflow when Apple refunded it.
     * Amounts are the credits (1 credit = 1 MDL); what the customer paid Apple is in paid_amount.
     * Only Production purchases are real money.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    protected function appStoreRows(array $filters, string $direction): Collection
    {
        $search = trim((string) Arr::get($filters, 'search', ''));
        $from = $this->dateFilter($filters, 'from', true);
        $to = $this->dateFilter($filters, 'to', false);

        $transactions = AppleIapTransaction::query()
            ->with('user')
            ->whereIn('status', [AppleIapTransaction::STATUS_CREDITED, AppleIapTransaction::STATUS_REFUNDED])
            ->whereNotNull('credited_at')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $nested) use ($search): void {
                    $nested->where('transaction_id', 'like', "%{$search}%")
                        ->orWhereHas('user', fn (Builder $user) => $user->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
                });
            })
            ->get();

        $inRange = fn ($at): bool => $at !== null && ($from === null || $at->gte($from)) && ($to === null || $at->lte($to));
        $rows = collect();

        foreach ($transactions as $transaction) {
            $isReal = strcasecmp((string) $transaction->environment, 'Production') === 0;
            $base = [
                'source_type' => 'app_store',
                'currency' => 'MDL',
                'amount' => round((float) $transaction->credits_granted, 2),
                'paid_amount' => $transaction->apple_price !== null ? round($transaction->apple_price / 1000, 2) : null,
                'paid_currency' => $transaction->apple_currency,
                'environment' => $transaction->environment,
                'provider' => 'app_store',
                'channel' => PaymentChannel::APP_STORE,
                'channel_label' => PaymentChannel::label(PaymentChannel::APP_STORE),
                'card_brand' => null,
                'card_last4' => null,
                'provider_order_id' => $transaction->transaction_id,
                'provider_checkout_id' => $transaction->original_transaction_id,
                'provider_rrn' => null,
                'user' => ['id' => $transaction->user?->id, 'name' => $transaction->user?->name, 'email' => $transaction->user?->email],
                'billing' => $this->emptyBilling(),
            ];

            if ($direction !== 'outflow' && $inRange($transaction->credited_at)) {
                $rows->push([
                    ...$base,
                    'id' => 'appstore-'.$transaction->transaction_id,
                    'source_id' => $transaction->transaction_id,
                    'direction' => 'inflow',
                    'direction_label' => 'Intrare',
                    'status' => 'paid',
                    'is_accounted' => $isReal,
                    'signed_amount' => $isReal ? $base['amount'] : 0.0,
                    'processed_at' => $transaction->credited_at?->toIso8601String(),
                    'description' => 'Pachet credite App Store ('.$transaction->product_id.')',
                ]);
            }

            if ($direction !== 'inflow' && $transaction->refunded_at !== null && $inRange($transaction->refunded_at)) {
                $rows->push([
                    ...$base,
                    'id' => 'appstore-refund-'.$transaction->transaction_id,
                    'source_id' => $transaction->transaction_id,
                    'direction' => 'outflow',
                    'direction_label' => 'Ieșire',
                    'status' => PaymentRefund::STATUS_SUCCEEDED,
                    'kind' => 'app_store_refund',
                    'kind_label' => 'Rambursare Apple',
                    'is_accounted' => $isReal,
                    'signed_amount' => $isReal ? -$base['amount'] : 0.0,
                    'processed_at' => $transaction->refunded_at?->toIso8601String(),
                    'description' => $transaction->refund_reason ?: 'Rambursat de Apple',
                ]);
            }
        }

        return $rows;
    }

    protected function applyTopUpStatusFilter(Builder $query, string $status): void
    {
        if ($status === 'all') {
            return;
        }

        if ($status === 'accounted') {
            $query
                ->whereNotNull('credited_at')
                ->whereIn('status', [PaymentTopUp::STATUS_PAID, PaymentTopUp::STATUS_REFUNDED]);

            return;
        }

        $query->where('status', $status);
    }

    protected function applyRefundStatusFilter(Builder $query, string $status): void
    {
        if ($status === 'all') {
            return;
        }

        if ($status === 'accounted') {
            $query->where('status', PaymentRefund::STATUS_SUCCEEDED);

            return;
        }

        $query->where('status', $status);
    }

    protected function applyTopUpSearch(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $query->where(function (Builder $nested) use ($search): void {
            $nested
                ->where('uuid', 'like', "%{$search}%")
                ->orWhere('provider_order_id', 'like', "%{$search}%")
                ->orWhere('provider_checkout_id', 'like', "%{$search}%")
                ->orWhere('provider_rrn', 'like', "%{$search}%")
                ->orWhereHas('user', function (Builder $userQuery) use ($search): void {
                    $userQuery
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
        });
    }

    protected function applyRefundSearch(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $query->where(function (Builder $nested) use ($search): void {
            $nested
                ->where('uuid', 'like', "%{$search}%")
                ->orWhere('provider_order_id', 'like', "%{$search}%")
                ->orWhere('provider_checkout_id', 'like', "%{$search}%")
                ->orWhere('provider_rrn', 'like', "%{$search}%")
                ->orWhere('reason', 'like', "%{$search}%")
                ->orWhereHas('user', function (Builder $userQuery) use ($search): void {
                    $userQuery
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function topUpRow(PaymentTopUp $topUp): array
    {
        $billing = $this->billingSnapshot($topUp);
        $isAccounted = $topUp->credited_at !== null
            && in_array($topUp->status, [PaymentTopUp::STATUS_PAID, PaymentTopUp::STATUS_REFUNDED], true);

        return [
            'id' => 'topup-'.$topUp->uuid,
            'source_id' => $topUp->uuid,
            'source_type' => 'top_up',
            'direction' => 'inflow',
            'direction_label' => 'Intrare',
            'status' => $topUp->status,
            'is_accounted' => $isAccounted,
            'amount' => round((float) $topUp->amount, 2),
            'signed_amount' => $isAccounted ? round((float) $topUp->amount, 2) : 0.0,
            'currency' => $topUp->currency,
            'processed_at' => ($topUp->credited_at ?? $topUp->created_at)?->toIso8601String(),
            'description' => $topUp->description ?: 'Suplinire cont Filmoteca.md',
            'provider' => $topUp->provider,
            'channel' => PaymentChannel::ofTopUp($topUp),
            'channel_label' => PaymentChannel::label(PaymentChannel::ofTopUp($topUp), $topUp->card_brand, $topUp->card_last4),
            'card_brand' => $topUp->card_brand,
            'card_last4' => $topUp->card_last4,
            'provider_order_id' => $topUp->provider_order_id,
            'provider_checkout_id' => $topUp->provider_checkout_id,
            'provider_rrn' => $topUp->provider_rrn,
            'user' => [
                'id' => $topUp->user?->id,
                'name' => $topUp->user?->name,
                'email' => $topUp->user?->email,
            ],
            'billing' => $billing,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function refundRow(PaymentRefund $refund): array
    {
        $billing = $refund->topUp ? $this->billingSnapshot($refund->topUp) : $this->emptyBilling();
        $isAccounted = $refund->status === PaymentRefund::STATUS_SUCCEEDED;

        return [
            'id' => 'refund-'.$refund->uuid,
            'source_id' => $refund->uuid,
            'source_type' => 'refund',
            'direction' => 'outflow',
            'direction_label' => 'Ieșire',
            'status' => $refund->status,
            'is_accounted' => $isAccounted,
            'amount' => round((float) $refund->amount, 2),
            'signed_amount' => $isAccounted ? -round((float) $refund->amount, 2) : 0.0,
            'currency' => $refund->currency,
            'processed_at' => ($refund->processed_at ?? $refund->created_at)?->toIso8601String(),
            'description' => $refund->reason,
            'kind' => $refund->kind ?? PaymentRefund::KIND_REFUND,
            'kind_label' => match ($refund->kind) {
                PaymentRefund::KIND_MANUAL => 'Rambursare manuală',
                PaymentRefund::KIND_CHARGEBACK => 'Chargeback',
                default => 'Rambursare',
            },
            'external_reference' => $refund->external_reference,
            'provider' => $refund->provider,
            'channel' => $refund->topUp ? PaymentChannel::ofTopUp($refund->topUp) : null,
            'channel_label' => $refund->topUp ? PaymentChannel::label(PaymentChannel::ofTopUp($refund->topUp), $refund->topUp->card_brand, $refund->topUp->card_last4) : null,
            'card_brand' => $refund->topUp?->card_brand,
            'card_last4' => $refund->topUp?->card_last4,
            'provider_order_id' => $refund->provider_order_id,
            'provider_checkout_id' => $refund->provider_checkout_id,
            'provider_rrn' => $refund->provider_rrn,
            'user' => [
                'id' => $refund->user?->id,
                'name' => $refund->user?->name,
                'email' => $refund->user?->email,
            ],
            'billing' => $billing,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function billingSnapshot(PaymentTopUp $topUp): array
    {
        $snapshot = is_array($topUp->billing_address) ? $topUp->billing_address : [];
        $address = $topUp->billingAddress;
        $countryCode = strtoupper((string) (Arr::get($snapshot, 'country_code') ?? $address?->country_code ?? ''));

        return [
            'full_name' => Arr::get($snapshot, 'full_name') ?? $address?->full_name,
            'country_code' => $countryCode !== '' ? $countryCode : null,
            'administrative_area' => Arr::get($snapshot, 'administrative_area') ?? $address?->administrative_area,
            'city' => Arr::get($snapshot, 'city') ?? $address?->city,
            'postal_code' => Arr::get($snapshot, 'postal_code') ?? $address?->postal_code,
            'address_line1' => Arr::get($snapshot, 'address_line1') ?? $address?->address_line1,
            'address_line2' => Arr::get($snapshot, 'address_line2') ?? $address?->address_line2,
            'market' => $countryCode === 'MD' ? 'domestic' : ($countryCode !== '' ? 'international' : 'unknown'),
            'market_label' => $countryCode === 'MD' ? 'Moldova' : ($countryCode !== '' ? 'Extern' : 'Necunoscut'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function emptyBilling(): array
    {
        return [
            'full_name' => null,
            'country_code' => null,
            'administrative_area' => null,
            'city' => null,
            'postal_code' => null,
            'address_line1' => null,
            'address_line2' => null,
            'market' => 'unknown',
            'market_label' => 'Necunoscut',
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    protected function summary(Collection $items): array
    {
        $accounted = $items->where('is_accounted', true);
        $grossInflow = (float) $accounted->where('direction', 'inflow')->sum('amount');
        $refunds = (float) $accounted->where('direction', 'outflow')->sum('amount');

        $byChannel = $accounted
            ->groupBy(fn (array $row): string => (string) ($row['channel'] ?? 'unknown'))
            ->map(function (Collection $rows, string $channel): array {
                $in = (float) $rows->where('direction', 'inflow')->sum('amount');
                $out = (float) $rows->where('direction', 'outflow')->sum('amount');

                return [
                    'channel' => $channel,
                    'label' => PaymentChannel::label($channel),
                    'inflow' => round($in, 2),
                    'outflow' => round($out, 2),
                    'net' => round($in - $out, 2),
                    'transactions' => $rows->count(),
                ];
            })
            ->sortByDesc('inflow')
            ->values()
            ->all();

        return [
            'by_channel' => $byChannel,
            'gross_inflow' => round($grossInflow, 2),
            'refunds' => round($refunds, 2),
            'net_inflow' => round($grossInflow - $refunds, 2),
            'accounted_transactions' => $accounted->count(),
            'domestic_transactions' => $accounted->where('billing.market', 'domestic')->count(),
            'international_transactions' => $accounted->where('billing.market', 'international')->count(),
            'currency' => (string) ($accounted->first()['currency'] ?? 'MDL'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function options(): array
    {
        $billingSnapshots = PaymentTopUp::query()
            ->whereNotNull('billing_address')
            ->get(['billing_address'])
            ->pluck('billing_address')
            ->filter(fn (mixed $snapshot): bool => is_array($snapshot));

        $countries = $billingSnapshots
            ->map(fn (array $snapshot): string => strtoupper((string) Arr::get($snapshot, 'country_code', '')))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->map(fn (string $code): array => ['value' => $code, 'label' => $code])
            ->all();

        $regions = $billingSnapshots
            ->map(fn (array $snapshot): string => trim((string) Arr::get($snapshot, 'administrative_area', '')))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->map(fn (string $region): array => ['value' => $region, 'label' => $region])
            ->all();

        return [
            'channels' => collect([
                PaymentTopUp::CHANNEL_CARD, PaymentTopUp::CHANNEL_APPLE_PAY, PaymentTopUp::CHANNEL_GOOGLE_PAY,
                PaymentTopUp::CHANNEL_MIA, PaymentTopUp::CHANNEL_CARD_LEGACY, PaymentChannel::APP_STORE,
            ])->map(fn (string $channel): array => ['value' => $channel, 'label' => PaymentChannel::label($channel)])->all(),
            'countries' => $countries,
            'regions' => $regions,
            'statuses' => [
                ['value' => 'accounted', 'label' => 'Doar contabilizate'],
                ['value' => 'all', 'label' => 'Toate statusurile'],
                ['value' => PaymentTopUp::STATUS_PAID, 'label' => 'Plătite'],
                ['value' => PaymentTopUp::STATUS_REFUNDED, 'label' => 'Top-up refundat'],
                ['value' => PaymentRefund::STATUS_SUCCEEDED, 'label' => 'Refund reușit'],
                ['value' => PaymentTopUp::STATUS_PENDING, 'label' => 'În așteptare'],
                ['value' => PaymentTopUp::STATUS_PROCESSING, 'label' => 'În procesare'],
                ['value' => PaymentTopUp::STATUS_FAILED, 'label' => 'Eșuate'],
            ],
        ];
    }
}
