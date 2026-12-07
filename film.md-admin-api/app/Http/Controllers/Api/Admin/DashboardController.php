<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\Content;
use App\Models\ContentEntitlement;
use App\Models\Invitation;
use App\Models\Offer;
use App\Models\Role;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\ContentScopeService;
use App\Services\PurchaseReturnService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DashboardController extends ApiController
{
    public function __construct(
        protected ContentScopeService $contentScope,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $range = $this->resolveRange((string) $request->query('range', '30days'));
        $rangeStart = now()->startOfDay()->subDays($range['days'] - 1);
        $rangeEnd = now()->endOfDay();
        $isScoped = $this->contentScope->isScoped($user);
        $assignedContentIds = $this->contentScope->assignedContentIds($user);
        $assignedContentSlugs = $assignedContentIds === []
            ? []
            : Content::query()->whereIn('id', $assignedContentIds)->pluck('slug')->filter()->values()->all();

        $periodPurchaseTransactions = $this->scopeTransactionsByContent(WalletTransaction::query(), $assignedContentIds, $assignedContentSlugs, $isScoped)
            ->where('type', WalletTransaction::TYPE_PURCHASE)
            ->whereBetween('processed_at', [$rangeStart, $rangeEnd])
            ->orderBy('processed_at')
            ->get();

        $allTimePaidRevenue = abs((float) $this->scopeTransactionsByContent(WalletTransaction::query(), $assignedContentIds, $assignedContentSlugs, $isScoped)
            ->where('type', WalletTransaction::TYPE_PURCHASE)
            ->where('amount', '<', 0)
            ->sum('amount'));

        $allTimeOrders = $this->scopeTransactionsByContent(WalletTransaction::query(), $assignedContentIds, $assignedContentSlugs, $isScoped)
            ->where('type', WalletTransaction::TYPE_PURCHASE)
            ->count();

        $paidPeriodTransactions = $periodPurchaseTransactions
            ->filter(fn (WalletTransaction $transaction): bool => (float) $transaction->amount < 0)
            ->values();

        $freeClaimTransactions = $periodPurchaseTransactions
            ->filter(function (WalletTransaction $transaction): bool {
                return (float) $transaction->amount === 0.0
                    || (bool) data_get($transaction->meta ?? [], 'is_free_claim', false);
            })
            ->values();

        $periodEntitlements = $this->contentScope->scopeContentQuery($user, ContentEntitlement::query(), 'content_entitlements.content_id')
            ->with('content')
            ->whereBetween('granted_at', [$rangeStart, $rangeEnd])
            ->orderByDesc('granted_at')
            ->get();

        $recentTransactions = $this->scopeTransactionsByContent(WalletTransaction::query(), $assignedContentIds, $assignedContentSlugs, $isScoped)
            ->with('user')
            ->latest('processed_at')
            ->latest('id')
            ->limit(50)
            ->get();

        $analyticsDailyQuery = DB::connection('analytics')
            ->table('video_daily_aggregates')
            ->whereBetween('date', [$rangeStart->toDateString(), $rangeEnd->toDateString()])
            ->orderBy('date');

        if ($isScoped) {
            $analyticsDailyQuery->whereIn('content_id', $assignedContentIds);
        }

        $analyticsDaily = collect($analyticsDailyQuery->get());

        $countryBreakdownQuery = DB::connection('analytics')
            ->table('video_daily_aggregates')
            ->selectRaw('COALESCE(country_code, ?) as country_code, SUM(views) as views, SUM(watch_time_seconds) as watch_time_seconds, SUM(bandwidth_gb) as bandwidth_gb', ['GLOBAL'])
            ->whereBetween('date', [$rangeStart->toDateString(), $rangeEnd->toDateString()])
            ->groupBy('country_code')
            ->orderByDesc('views')
            ->limit(8);

        if ($isScoped) {
            $countryBreakdownQuery->whereIn('content_id', $assignedContentIds);
        }

        $countryBreakdown = collect($countryBreakdownQuery->get());

        $currentMonth = now()->format('Y-m');
        $costRowsQuery = DB::table('video_monthly_costs')
            ->where('month', $currentMonth);
        if ($isScoped) {
            $costRowsQuery->whereIn('content_id', $assignedContentIds);
        }
        $costRows = collect($costRowsQuery->get());
        $activeEntitlementsCount = $this->contentScope
            ->scopeContentQuery($user, ContentEntitlement::query(), 'content_entitlements.content_id')
            ->active()
            ->count();
        $costOverview = [
            'storage_cost_usd' => round((float) $costRows->sum('storage_cost_usd'), 2),
            'delivery_cost_usd' => round((float) $costRows->sum('delivery_cost_usd'), 2),
            'drm_cost_usd' => round((float) $costRows->sum('drm_cost_usd'), 2),
            'revenue_usd' => round((float) $costRows->sum('revenue_usd'), 2),
            'profit_usd' => round((float) $costRows->sum('profit_usd'), 2),
        ];

        [$contentsBySlug, $offersById] = $this->resolveTransactionContext($recentTransactions);

        return response()->json([
            'range' => [
                'value' => $range['value'],
                'label' => $range['label'],
                'days' => $range['days'],
                'from' => $rangeStart->toDateString(),
                'to' => $rangeEnd->toDateString(),
            ],
            'stats' => [
                'users_total' => $isScoped ? 0 : User::query()->count(),
                'admins_total' => $isScoped
                    ? 0
                    : User::query()
                        ->whereHas('roles', fn ($query) => $query->where('admin_panel_access', true))
                        ->count(),
                'roles_total' => $isScoped ? 0 : Role::query()->count(),
                'pending_invitations' => $isScoped
                    ? 0
                    : Invitation::query()
                        ->where('status', 'pending')
                        ->where(function ($query): void {
                            $query->whereNull('expires_at')
                                ->orWhere('expires_at', '>', now());
                        })
                        ->count(),
                'total_revenue_amount' => round($allTimePaidRevenue, 2),
                'period_revenue_amount' => round(abs((float) $paidPeriodTransactions->sum('amount')), 2),
                'orders_total' => $allTimeOrders,
                'period_orders_count' => $periodPurchaseTransactions->count(),
                'paid_orders_count' => $paidPeriodTransactions->count(),
                'free_claims_count' => $freeClaimTransactions->count(),
                'unique_buyers_count' => $paidPeriodTransactions->pluck('user_id')->unique()->count(),
                'average_order_value' => $paidPeriodTransactions->count() > 0
                    ? round(abs((float) $paidPeriodTransactions->sum('amount')) / $paidPeriodTransactions->count(), 2)
                    : 0,
                'active_entitlements_count' => $activeEntitlementsCount,
                'wallet_balance_total' => $isScoped ? 0 : round((float) Wallet::query()->sum('balance_amount'), 2),
                'total_views' => (int) $analyticsDaily->sum('views'),
                'total_watch_time_seconds' => (int) $analyticsDaily->sum('watch_time_seconds'),
                'total_bandwidth_gb' => round((float) $analyticsDaily->sum('bandwidth_gb'), 2),
                'current_month_costs_usd' => round($costOverview['storage_cost_usd'] + $costOverview['delivery_cost_usd'] + $costOverview['drm_cost_usd'], 2),
                'current_month_profit_usd' => $costOverview['profit_usd'],
            ],
            'breakdown' => [
                'rental_orders_count' => $periodPurchaseTransactions
                    ->filter(fn (WalletTransaction $transaction): bool => data_get($transaction->meta ?? [], 'offer_type') === Offer::TYPE_RENTAL)
                    ->count(),
                'lifetime_orders_count' => $periodPurchaseTransactions
                    ->filter(fn (WalletTransaction $transaction): bool => data_get($transaction->meta ?? [], 'offer_type') === Offer::TYPE_LIFETIME)
                    ->count(),
                'free_orders_count' => $periodPurchaseTransactions
                    ->filter(fn (WalletTransaction $transaction): bool => data_get($transaction->meta ?? [], 'offer_type') === Offer::TYPE_FREE || (float) $transaction->amount === 0.0)
                    ->count(),
                'rental_revenue_amount' => round(abs((float) $periodPurchaseTransactions
                    ->filter(fn (WalletTransaction $transaction): bool => data_get($transaction->meta ?? [], 'offer_type') === Offer::TYPE_RENTAL)
                    ->sum('amount')), 2),
                'lifetime_revenue_amount' => round(abs((float) $periodPurchaseTransactions
                    ->filter(fn (WalletTransaction $transaction): bool => data_get($transaction->meta ?? [], 'offer_type') === Offer::TYPE_LIFETIME)
                    ->sum('amount')), 2),
            ],
            'sales_timeline' => $this->buildSalesTimeline($periodPurchaseTransactions, $range['days']),
            'recent_transactions' => $recentTransactions
                ->map(fn (WalletTransaction $transaction): array => $this->transactionData($transaction, $contentsBySlug, $offersById, $isScoped))
                ->values(),
            'top_titles' => $this->topTitlesData($periodEntitlements),
            'recent_sales' => $recentTransactions
                ->filter(fn (WalletTransaction $transaction): bool => $transaction->type === WalletTransaction::TYPE_PURCHASE)
                ->take(10)
                ->map(fn (WalletTransaction $transaction): array => $this->transactionData($transaction, $contentsBySlug, $offersById, $isScoped))
                ->values(),
            'summary' => [
                'catalog_titles_total' => $this->contentScope->scopeContentQuery($user, Content::query())->count(),
                'published_titles_total' => $this->contentScope->scopeContentQuery($user, Content::query())->where('status', Content::STATUS_PUBLISHED)->count(),
                'buyers_total' => $this->scopeTransactionsByContent(WalletTransaction::query(), $assignedContentIds, $assignedContentSlugs, $isScoped)
                    ->where('type', WalletTransaction::TYPE_PURCHASE)
                    ->where('amount', '<', 0)
                    ->distinct('user_id')
                    ->count('user_id'),
            ],
            'analytics_timeline' => $this->buildAnalyticsTimeline($analyticsDaily, $range['days']),
            'country_breakdown' => $countryBreakdown
                ->map(fn ($row) => [
                    'country_code' => (string) $row->country_code,
                    'views' => (int) $row->views,
                    'watch_time_seconds' => (int) $row->watch_time_seconds,
                    'bandwidth_gb' => round((float) $row->bandwidth_gb, 2),
                ])
                ->values(),
            'cost_overview' => $costOverview,
        ]);
    }

    protected function scopeTransactionsByContent($query, array $assignedContentIds, array $assignedContentSlugs, bool $isScoped)
    {
        if (! $isScoped) {
            return $query;
        }

        if ($assignedContentIds === [] && $assignedContentSlugs === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($builder) use ($assignedContentIds, $assignedContentSlugs): void {
            if ($assignedContentIds !== []) {
                foreach ($assignedContentIds as $contentId) {
                    $builder->orWhere('meta->content_id', $contentId);
                }
            }

            foreach ($assignedContentSlugs as $slug) {
                $builder->orWhere('meta->content_slug', $slug);
            }
        });
    }

    /**
     * @return array{value: string, label: string, days: int}
     */
    protected function resolveRange(string $value): array
    {
        return match ($value) {
            '7days' => ['value' => '7days', 'label' => 'Last 7 days', 'days' => 7],
            '3months' => ['value' => '3months', 'label' => 'Last 90 days', 'days' => 90],
            default => ['value' => '30days', 'label' => 'Last 30 days', 'days' => 30],
        };
    }

    /**
     * @return array{0: Collection<string, Content>, 1: Collection<int, Offer>}
     */
    protected function resolveTransactionContext(Collection $transactions): array
    {
        $contentSlugs = $transactions
            ->map(fn (WalletTransaction $transaction): ?string => data_get($transaction->meta ?? [], 'content_slug'))
            ->filter()
            ->unique()
            ->values();

        $offerIds = $transactions
            ->map(fn (WalletTransaction $transaction): ?int => data_get($transaction->meta ?? [], 'offer_id'))
            ->filter(fn (?int $offerId): bool => $offerId !== null)
            ->unique()
            ->values();

        $contentsBySlug = Content::query()
            ->whereIn('slug', $contentSlugs)
            ->get()
            ->keyBy('slug');

        $offersById = Offer::query()
            ->whereIn('id', $offerIds)
            ->get()
            ->keyBy('id');

        return [$contentsBySlug, $offersById];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildSalesTimeline(Collection $transactions, int $days): array
    {
        $grouped = $transactions
            ->groupBy(fn (WalletTransaction $transaction): string => $transaction->processed_at?->toDateString() ?? now()->toDateString());

        return collect(range($days - 1, 0))
            ->map(function (int $offset) use ($grouped): array {
                $date = now()->startOfDay()->subDays($offset);
                $bucket = $grouped->get($date->toDateString(), collect());

                return [
                    'date' => $date->toDateString(),
                    'label' => $date->format('M j'),
                    'revenue_amount' => round(abs((float) $bucket
                        ->filter(fn (WalletTransaction $transaction): bool => (float) $transaction->amount < 0)
                        ->sum('amount')), 2),
                    'orders_count' => $bucket->count(),
                    'free_claims_count' => $bucket
                        ->filter(fn (WalletTransaction $transaction): bool => (float) $transaction->amount === 0.0 || (bool) data_get($transaction->meta ?? [], 'is_free_claim', false))
                        ->count(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function topTitlesData(Collection $entitlements): array
    {
        return $entitlements
            ->groupBy('content_id')
            ->map(function (Collection $group): array {
                /** @var ContentEntitlement $sample */
                $sample = $group->first();
                $content = $sample->content;

                return [
                    'content_id' => $content?->id,
                    'slug' => $content?->slug,
                    'title' => $content ? $this->resolveContentTitle($content) : 'Unknown title',
                    'type' => $content?->type,
                    'poster_url' => $content?->poster_url,
                    'orders_count' => $group->count(),
                    'paid_orders_count' => $group->filter(fn (ContentEntitlement $entitlement): bool => (float) $entitlement->price_amount > 0)->count(),
                    'free_claims_count' => $group->filter(fn (ContentEntitlement $entitlement): bool => (float) $entitlement->price_amount === 0.0)->count(),
                    'unique_buyers_count' => $group->pluck('user_id')->unique()->count(),
                    'revenue_amount' => round((float) $group->sum('price_amount'), 2),
                ];
            })
            ->sort(function (array $left, array $right): int {
                $revenueComparison = ($right['revenue_amount'] <=> $left['revenue_amount']);
                if ($revenueComparison !== 0) {
                    return $revenueComparison;
                }

                return $right['orders_count'] <=> $left['orders_count'];
            })
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * @param  Collection<string, Content>  $contentsBySlug
     * @param  Collection<int, Offer>  $offersById
     * @return array<string, mixed>
     */
    /**
     * A scoped account (a titular) sees its films' sales but never who bought them:
     * the buyer's id, name, email and wallet balance are left out.
     */
    protected function transactionData(WalletTransaction $transaction, Collection $contentsBySlug, Collection $offersById, bool $hideBuyer = false): array
    {
        $contentSlug = data_get($transaction->meta ?? [], 'content_slug');
        $offerId = data_get($transaction->meta ?? [], 'offer_id');
        $accessLocation = $transaction->access_location
            ?? data_get($transaction->meta ?? [], 'access_location');

        /** @var Content|null $content */
        $content = is_string($contentSlug) ? $contentsBySlug->get($contentSlug) : null;
        /** @var Offer|null $offer */
        $offer = is_numeric($offerId) ? $offersById->get((int) $offerId) : null;

        return [
            'id' => $transaction->id,
            'type' => $transaction->type,
            'type_label' => match ($transaction->type) {
                WalletTransaction::TYPE_PURCHASE => (float) $transaction->amount === 0.0 ? 'Free claim' : 'Purchase',
                WalletTransaction::TYPE_REFUND => 'Refund',
                WalletTransaction::TYPE_TOP_UP => 'Top up',
                WalletTransaction::TYPE_WELCOME_BONUS => 'Welcome credit',
                default => 'Adjustment',
            },
            'amount' => round((float) $transaction->amount, 2),
            'amount_absolute' => round(abs((float) $transaction->amount), 2),
            'balance_after' => $hideBuyer ? null : round((float) $transaction->balance_after, 2),
            'currency' => $transaction->currency,
            'description' => $transaction->description,
            'platform_amount' => round((float) data_get($transaction->meta ?? [], 'platform_amount', 0), 2),
            'own_amount' => round((float) data_get($transaction->meta ?? [], 'own_amount', 0), 2),
            'platform_percent' => round((float) data_get($transaction->meta ?? [], 'platform_percent', 0), 2),
            'funding_source' => data_get($transaction->meta ?? [], 'funding_source'),
            'channel_label' => data_get($transaction->meta ?? [], 'channel_label') ?? match (data_get($transaction->meta ?? [], 'funding_source')) {
                'apple' => 'App Store',
                'platform' => 'Bonus',
                default => null,
            },
            'returnable' => $transaction->type === WalletTransaction::TYPE_PURCHASE
                && (float) $transaction->amount < 0
                && ! app(PurchaseReturnService::class)->isReturned($transaction),
            'is_purchase_return' => $transaction->type === WalletTransaction::TYPE_REFUND
                && data_get($transaction->meta ?? [], 'purchase_transaction_id') !== null,
            'access_location' => $accessLocation,
            'access_location_label' => match ($accessLocation) {
                ContentEntitlement::ACCESS_LOCATION_MOLDOVA => 'Moldova',
                ContentEntitlement::ACCESS_LOCATION_OUTSIDE_MOLDOVA => 'Extern',
                default => 'Nedeclarat',
            },
            'processed_at' => $transaction->processed_at?->toIso8601String(),
            'user' => $hideBuyer
                ? ['id' => null, 'name' => null, 'email' => null]
                : [
                    'id' => $transaction->user?->id,
                    'name' => $transaction->user?->name,
                    'email' => $transaction->user?->email,
                ],
            'content' => $content ? [
                'id' => $content->id,
                'slug' => $content->slug,
                'title' => $this->resolveContentTitle($content),
                'type' => $content->type,
                'poster_url' => $content->poster_url,
            ] : null,
            'offer' => [
                'id' => $offer?->id ?? $offerId,
                'name' => $offer?->name ?? data_get($transaction->meta ?? [], 'offer_name'),
                'quality' => $offer?->quality ?? data_get($transaction->meta ?? [], 'quality'),
                'offer_type' => $offer?->offer_type ?? data_get($transaction->meta ?? [], 'offer_type'),
            ],
        ];
    }

    protected function resolveContentTitle(Content $content): string
    {
        return $content->getTranslation('title', $content->default_locale, false)
            ?? $content->getTranslation('title', 'ro', false)
            ?? $content->original_title;
    }

    protected function buildAnalyticsTimeline(Collection $rows, int $days): array
    {
        $grouped = $rows->groupBy('date');

        return collect(range($days - 1, 0))
            ->map(function (int $offset) use ($grouped): array {
                $date = now()->startOfDay()->subDays($offset)->toDateString();
                $bucket = collect($grouped->get($date, []));

                return [
                    'date' => $date,
                    'label' => Carbon::parse($date)->format('M j'),
                    'views' => (int) $bucket->sum('views'),
                    'watch_time_seconds' => (int) $bucket->sum('watch_time_seconds'),
                    'bandwidth_gb' => round((float) $bucket->sum('bandwidth_gb'), 2),
                ];
            })
            ->values()
            ->all();
    }
}
