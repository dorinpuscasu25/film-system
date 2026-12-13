<?php

namespace App\Http\Controllers\Api;

use App\Models\Content;
use App\Models\ContentEntitlement;
use App\Models\ContentFormat;
use App\Models\Offer;
use App\Models\PaymentTopUp;
use App\Models\PlaybackSession;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WatchProgress;
use App\Services\AccountProfileService;
use App\Services\BillingAddressService;
use App\Services\BunnyPlaylistResolver;
use App\Services\BunnyTokenService;
use App\Services\IpGeoLocationService;
use App\Services\ParentalControlService;
use App\Services\Payments\TopUpPaymentGateway;
use App\Services\Payments\TopUpSettlementService;
use App\Services\PlaybackAccessService;
use App\Services\StorefrontPurchaseService;
use App\Services\WalletService;
use App\Support\PaymentChannel;
use App\Support\SalesChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class StorefrontController extends ApiController
{
    public function __construct(
        protected AccountProfileService $profiles,
        protected WalletService $wallets,
        protected StorefrontPurchaseService $purchases,
        protected PlaybackAccessService $playbackAccess,
        protected BunnyTokenService $bunnyToken,
        protected BunnyPlaylistResolver $playlistResolver,
        protected IpGeoLocationService $geoLocation,
        protected TopUpPaymentGateway $payments,
        protected ParentalControlService $parentalControls,
    ) {}

    public function account(Request $request): JsonResponse
    {
        $user = $request->user();
        $locale = $this->resolveRequestedLocale($request, $user);
        $wallet = $this->wallets->ensureWallet($user);
        $this->profiles->ensureDefaultProfile($user);
        $transactions = $wallet->transactions()->latest('id')->limit(100)->get();
        $topUps = PaymentTopUp::query()
            ->where('user_id', $user->id)
            ->where('status', '!=', PaymentTopUp::STATUS_PAID)
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(function (PaymentTopUp $topUp): PaymentTopUp {
                return $topUp->isTerminal() ? $topUp : $this->payments->refreshStatus($topUp);
            });
        $library = $this->resolveLibraryItems($user, $locale);
        $user->loadMissing('roles.permissions', 'wallet', 'profiles.favorites', 'defaultBillingAddress');
        $transactionHistory = $transactions
            ->map(fn (WalletTransaction $transaction): array => $this->walletTransactionData($transaction))
            ->merge($topUps->map(fn (PaymentTopUp $topUp): array => $this->walletTopUpHistoryData($topUp)))
            ->sortByDesc(fn (array $item): string => (string) ($item['processed_at'] ?? $item['created_at'] ?? ''))
            ->take(100)
            ->values();

        return response()->json([
            'user' => $this->userData($user),
            'wallet' => $this->walletSummaryData($wallet->fresh()),
            'payment_phone' => $user->payment_phone,
            'billing_address' => $this->billingAddressData($user->defaultBillingAddress),
            'transactions' => $transactionHistory,
            'library' => $library,
            'favorites_by_profile' => $this->favoriteMapData($user->profiles),
        ]);
    }

    /** The account's billing address, edited from the profile (web and app). */
    public function updateBillingAddress(Request $request, BillingAddressService $billingAddresses): JsonResponse
    {
        $validated = $request->validate(BillingAddressService::rules());
        $address = $billingAddresses->upsertDefault($request->user(), $validated);

        return response()->json([
            'billing_address' => $this->billingAddressData($address),
        ]);
    }

    public function purchase(Request $request, Offer $offer): JsonResponse
    {
        $user = $request->user();
        $locale = $this->resolveRequestedLocale($request, $user);
        $validated = $request->validate([
            'account_profile_id' => ['nullable', 'integer'],
            'access_location' => ['nullable', 'string', Rule::in(ContentEntitlement::ACCESS_LOCATIONS)],
        ]);
        $offer->loadMissing('content');

        $profileId = (int) ($validated['account_profile_id'] ?? 0);
        if ($profileId > 0) {
            $profile = $user->profiles()->whereKey($profileId)->first();

            if ($profile === null) {
                return response()->json([
                    'message' => 'The requested profile was not found.',
                ], Response::HTTP_NOT_FOUND);
            }

            if ($profile->is_kids) {
                return response()->json([
                    'message' => 'Plățile sunt disponibile numai dintr-un profil pentru adulți.',
                ], Response::HTTP_FORBIDDEN);
            }

            if ($offer->content !== null && ! $this->parentalControls->canAccessContent($profile, $offer->content)) {
                return $this->parentalRefusal($profile, $offer->content);
            }
        }

        $purchase = $this->purchases->purchase($user, $offer, $validated['access_location'] ?? null, SalesChannel::fromRequest($request), $this->geoLocation->resolveCountryCode($request));
        $libraryItem = $this->libraryItemData($purchase['entitlement'], $locale);

        return response()->json([
            'message' => $purchase['already_owned']
                ? 'You already have active access for this offer.'
                : 'Purchase completed successfully.',
            'already_owned' => $purchase['already_owned'],
            'wallet' => $this->walletSummaryData($purchase['wallet']),
            'transaction' => $purchase['transaction']
                ? $this->walletTransactionData($purchase['transaction'])
                : null,
            'library_item' => $libraryItem,
        ]);
    }

    protected function walletTopUpHistoryData(PaymentTopUp $topUp): array
    {
        return [
            'id' => 'topup-'.$topUp->uuid,
            'type' => WalletTransaction::TYPE_TOP_UP,
            'amount' => round((float) $topUp->amount, 2),
            'balance_after' => null,
            'currency' => $topUp->currency,
            'description' => $topUp->description ?: 'Suplinire cont Filmoteca.md',
            'status' => $topUp->status,
            'meta' => [
                'payment_top_up_id' => $topUp->uuid,
                'provider' => TopUpSettlementService::providerLabel($topUp->provider),
                'payment_method' => $topUp->payment_method,
                'channel' => PaymentChannel::ofTopUp($topUp),
                'card_brand' => $topUp->card_brand,
                'card_last4' => $topUp->card_last4,
                'provider_order_id' => $topUp->provider_order_id,
                'provider_status' => $topUp->provider_status,
                'payment_url' => $topUp->provider_payment_url,
            ],
            'processed_at' => $topUp->credited_at?->toIso8601String(),
            'created_at' => $topUp->created_at?->toIso8601String(),
        ];
    }

    public function playback(Request $request, string $identifier): JsonResponse
    {
        $user = $request->user();
        $locale = $this->resolveRequestedLocale($request, $user);
        $content = Content::query()
            ->published()
            ->with('offers', 'taxonomies', 'formats', 'rightsWindows', 'subtitleTracks', 'premiereEvents')
            ->where(function ($builder) use ($identifier): void {
                $builder->where('slug', $identifier);

                if (ctype_digit($identifier)) {
                    $builder->orWhere('id', (int) $identifier);
                }
            })
            ->first();

        if ($content === null) {
            return response()->json([
                'message' => 'The requested content was not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        $profile = null;
        $profileId = $request->integer('account_profile_id') ?: null;
        if ($user !== null && $profileId !== null) {
            $profile = $user->profiles()->whereKey($profileId)->first();
            if ($profile === null) {
                return response()->json([
                    'message' => 'The requested profile was not found.',
                ], Response::HTTP_NOT_FOUND);
            }

            if (! $this->parentalControls->canAccessContent($profile, $content)) {
                return $this->parentalRefusal($profile, $content);
            }
        }

        $requestedQuality = $request->validate(['quality' => ['nullable', Rule::in(Content::availableQualities())]])['quality'] ?? null;
        $entitlement = $this->purchases->resolveActiveEntitlement($user, $content, $requestedQuality);
        $hasFreeAccess = (bool) $content->is_free
            || $content->offers->contains(fn (Offer $offer): bool => $offer->offer_type === Offer::TYPE_FREE && $offer->isCurrentlyAvailable() && ($requestedQuality === null || $offer->quality === $requestedQuality));

        if ($entitlement === null && ! $hasFreeAccess) {
            return response()->json([
                'message' => 'You do not have active access to watch this title.',
            ], Response::HTTP_FORBIDDEN);
        }

        $playbackEntitlement = $entitlement;
        if ($playbackEntitlement === null && ! $content->is_free) {
            $freeOffer = $content->offers->first(fn (Offer $offer): bool => $offer->offer_type === Offer::TYPE_FREE && $offer->isCurrentlyAvailable() && ($requestedQuality === null || $offer->quality === $requestedQuality));
            $playbackEntitlement = new ContentEntitlement(['quality' => $freeOffer->quality, 'offer_id' => $freeOffer->id, 'access_type' => Offer::TYPE_FREE]);
            $playbackEntitlement->setRelation('offer', $freeOffer);
        }
        $episodeId = $request->query('episode_id');
        $resolvedEpisodeId = is_string($episodeId) ? $episodeId : null;

        if ($resolvedEpisodeId === null && $content->type === Content::TYPE_SERIES && $user !== null) {
            $resolvedEpisodeId = WatchProgress::query()
                ->where('user_id', $user->id)
                ->where('account_profile_id', $profile?->id)
                ->where('content_id', $content->id)
                ->whereNotNull('episode_id')
                ->latest('last_watched_at')
                ->value('episode_id');
        }

        $countryCode = $this->geoLocation->resolveCountryCode($request);
        $playback = $this->resolvePlaybackPayload(
            $content,
            $playbackEntitlement,
            $resolvedEpisodeId,
            $locale,
            $countryCode,
        );

        if ($playback['url'] === null) {
            return response()->json([
                'message' => $playback['message'] ?? 'Playback is not configured for this title yet.',
                'premiere_event' => $playback['premiere_event'] ?? null,
            ], $playback['status'] ?? Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $playbackSession = PlaybackSession::query()->create([
            'user_id' => $user?->id,
            'content_id' => $content->id,
            'content_format_id' => $playback['content_format_id'],
            'offer_id' => $playbackEntitlement?->offer_id,
            'content_entitlement_id' => $entitlement?->id,
            'account_profile_id' => $profile?->id,
            'country_code' => $countryCode,
            'status' => 'prepared',
            'started_at' => now(),
            'session_token' => Str::random(40),
            'meta' => [
                'locale' => $locale,
                'episode_id' => $resolvedEpisodeId,
            ],
        ]);

        return response()->json([
            'content' => [
                'id' => $content->id,
                'slug' => $content->slug,
                'title' => $content->getTranslation('title', $locale, false)
                    ?? $content->getTranslation('title', $content->default_locale, false)
                    ?? $content->original_title,
                'type' => $content->type,
                'type_label' => Content::typeLabel($content->type, $locale),
                'poster_url' => $content->poster_url,
                'backdrop_url' => $content->backdrop_url,
            ],
            'episode' => $playback['episode'],
            'playback' => [
                'url' => $playback['url'],
                'embed_url' => $this->appendBunnyAuthentication(
                    $playback['embed_url'],
                    $playback['embed_auth'] ?? null,
                ),
                'hls_url' => $playback['hls_url'] ?? null,
                'bunny_token' => data_get($playback, 'bunny_auth.token'),
                'bunny_expires' => data_get($playback, 'bunny_auth.expires'),
                'quality' => $playback['quality'],
                'content_format_id' => $playback['content_format_id'],
                'drm' => $playback['drm'],
                'offer_type' => $entitlement?->access_type ?? ($hasFreeAccess ? Offer::TYPE_FREE : null),
                'expires_at' => $entitlement?->expires_at?->toIso8601String(),
                'is_lifetime' => $entitlement?->access_type === Offer::TYPE_LIFETIME,
                'activation_deadline_at' => $entitlement?->activation_deadline_at?->toIso8601String(),
                'activated_at' => $entitlement?->activated_at?->toIso8601String(),
                'rental_duration_seconds' => $entitlement?->rental_duration_seconds,
                'country_code' => $countryCode,
                'session_token' => $playbackSession->session_token,
            ],
            'subtitles' => $playback['subtitles'],
            'continue_watching' => $this->continueWatchingData($user?->id, $profile?->id, $content->id, $resolvedEpisodeId),
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function resolveLibraryItems(User $user, string $locale): array
    {
        $entitlements = ContentEntitlement::query()
            ->where('user_id', $user->id)
            ->with('content.taxonomies', 'offer')
            ->orderByDesc('granted_at')
            ->orderByDesc('id')
            ->get();

        return $entitlements
            ->groupBy('content_id')
            ->map(function (Collection $group) use ($locale): array {
                /** @var ContentEntitlement $entitlement */
                $entitlement = $group
                    ->sort(function (ContentEntitlement $left, ContentEntitlement $right): int {
                        $leftActiveScore = $left->isActive() ? 0 : 1;
                        $rightActiveScore = $right->isActive() ? 0 : 1;

                        if ($leftActiveScore !== $rightActiveScore) {
                            return $leftActiveScore <=> $rightActiveScore;
                        }

                        $qualityRank = ['SD' => 0, 'HD' => 1, 'Full HD' => 2, '4K' => 3];
                        $qualityComparison = ($qualityRank[$right->quality] ?? -1) <=> ($qualityRank[$left->quality] ?? -1);
                        if ($qualityComparison !== 0) {
                            return $qualityComparison;
                        }

                        $leftLifetimeScore = $left->access_type === Offer::TYPE_LIFETIME ? 0 : 1;
                        $rightLifetimeScore = $right->access_type === Offer::TYPE_LIFETIME ? 0 : 1;

                        if ($leftLifetimeScore !== $rightLifetimeScore) {
                            return $leftLifetimeScore <=> $rightLifetimeScore;
                        }

                        return ($right->granted_at?->getTimestamp() ?? 0) <=> ($left->granted_at?->getTimestamp() ?? 0);
                    })
                    ->first();

                return $this->libraryItemData($entitlement, $locale);
            })
            ->sortByDesc(fn (array $item): string => (string) ($item['granted_at'] ?? ''))
            ->values()
            ->all();
    }

    /**
     * @return array{url: ?string, embed_url: ?string, hls_url?: ?string, bunny_auth?: array{token: string, expires: int}|null, quality: ?string, content_format_id: ?int, drm: array<string, mixed>, subtitles: array<int, array<string, mixed>>, episode: ?array<string, mixed>, message?: string, status?: int}
     */
    protected function resolvePlaybackPayload(
        Content $content,
        ?ContentEntitlement $entitlement,
        ?string $episodeId,
        string $locale,
        ?string $countryCode,
    ): array {
        $defaultLocale = in_array($content->default_locale, Content::supportedLocales(), true)
            ? $content->default_locale
            : Content::supportedLocales()[0];
        $resolvedLocale = in_array($locale, Content::supportedLocales(), true)
            ? $locale
            : $defaultLocale;
        $sortedVideos = collect($content->videos ?? [])->sortBy('sort_order')->values();
        $primaryVideo = $sortedVideos->firstWhere('is_primary', true) ?? $sortedVideos->first();
        $primaryVideoUrl = data_get($primaryVideo, 'video_url') ?: $content->trailer_url;
        $ttlSeconds = $entitlement?->expires_at ? max(1, min(300, $entitlement->expires_at->timestamp - now()->timestamp)) : 300;
        $resolvedFormat = $this->playbackAccess->resolveAvailableFormat($content, $countryCode, $entitlement?->quality);

        if (! $this->playbackAccess->isContentCurrentlyAvailable($content)) {
            return [
                'url' => null,
                'quality' => null,
                'embed_url' => null,
                'content_format_id' => null,
                'drm' => [],
                'subtitles' => [],
                'episode' => null,
                'message' => 'This title is not available yet.',
                'status' => Response::HTTP_FORBIDDEN,
            ];
        }

        $nextPremiere = $this->playbackAccess->nextPublicPremiere($content);
        if ($nextPremiere !== null) {
            return [
                'url' => null,
                'quality' => null,
                'embed_url' => null,
                'content_format_id' => null,
                'drm' => [],
                'subtitles' => [],
                'episode' => null,
                'message' => 'This title is locked until its scheduled premiere starts.',
                'status' => Response::HTTP_LOCKED,
                'premiere_event' => [
                    'id' => $nextPremiere->id,
                    'title' => $nextPremiere->title,
                    'starts_at' => $nextPremiere->starts_at?->toIso8601String(),
                    'ends_at' => $nextPremiere->ends_at?->toIso8601String(),
                ],
            ];
        }

        $seriesEpisode = null;
        if ($content->type === Content::TYPE_SERIES) {
            $seasonRecords = collect($content->seasons ?? [])
                ->sortBy(fn (array $season): int => (int) data_get($season, 'season_number', data_get($season, 'sort_order', 0)))
                ->values();
            $seriesEpisode = $seasonRecords
                ->flatMap(function (array $season): array {
                    $seasonNumber = (int) data_get($season, 'season_number', 1);

                    return collect(data_get($season, 'episodes', []))
                        ->sortBy(fn (array $episode): int => (int) data_get($episode, 'episode_number', data_get($episode, 'sort_order', 0)))
                        ->map(fn (array $episode): array => [
                            ...$episode,
                            'id' => (string) (data_get($episode, 'id') ?: "season-{$seasonNumber}-episode-".((int) data_get($episode, 'episode_number', 1))),
                            '_season_number' => $seasonNumber,
                        ])
                        ->values()
                        ->all();
                })
                ->first(function (array $episode) use ($episodeId): bool {
                    if ($episodeId === null) {
                        return true;
                    }

                    return (string) data_get($episode, 'id') === $episodeId;
                });
        }

        if ($resolvedFormat === null) {
            if (! $this->playbackAccess->isContentAllowedForCountry($content, $countryCode)) {
                return [
                    'url' => null,
                    'quality' => null,
                    'embed_url' => null,
                    'content_format_id' => null,
                    'drm' => [],
                    'subtitles' => [],
                    'episode' => null,
                    'message' => 'This title is not available in your territory.',
                    'status' => Response::HTTP_FORBIDDEN,
                ];
            }

            if ($seriesEpisode !== null) {
                $episodeTitle = data_get($seriesEpisode, 'title');
                $episodeDescription = data_get($seriesEpisode, 'description');
                $episodeEmbedUrl = $this->bunnyEmbedUrlFromIds(
                    data_get($seriesEpisode, 'bunny_library_id'),
                    data_get($seriesEpisode, 'bunny_video_id'),
                );
                $episodeUrl = $episodeEmbedUrl
                    ?: data_get($seriesEpisode, 'video_url')
                    ?: data_get($seriesEpisode, 'trailer_url');

                if ($episodeUrl !== null) {
                    return [
                        'url' => $episodeUrl,
                        'embed_url' => $episodeEmbedUrl,
                        'quality' => $entitlement?->quality,
                        'content_format_id' => null,
                        'drm' => [],
                        'subtitles' => [],
                        'episode' => [
                            'id' => (string) data_get($seriesEpisode, 'id'),
                            'season_number' => (int) data_get($seriesEpisode, '_season_number', 1),
                            'episode_number' => (int) data_get($seriesEpisode, 'episode_number', 1),
                            'title' => $this->localizedValue($episodeTitle, $resolvedLocale, $defaultLocale),
                            'description' => $this->localizedValue($episodeDescription, $resolvedLocale, $defaultLocale),
                            'runtime_minutes' => data_get($seriesEpisode, 'runtime_minutes'),
                            'thumbnail_url' => data_get($seriesEpisode, 'thumbnail_url'),
                            'backdrop_url' => data_get($seriesEpisode, 'backdrop_url'),
                            'bunny_library_id' => data_get($seriesEpisode, 'bunny_library_id'),
                            'bunny_video_id' => data_get($seriesEpisode, 'bunny_video_id'),
                        ],
                    ];
                }
            }

            $manualOffer = $entitlement?->offer;
            if ($manualOffer === null) {
                $manualOffer = $content->offers
                    ->first(
                        fn (Offer $offer): bool => $offer->isCurrentlyAvailable()
                            && trim((string) $offer->playback_url) !== ''
                            && ((bool) $content->is_free || $offer->offer_type === Offer::TYPE_FREE),
                    );
            }

            $manualPlaybackUrl = trim((string) $manualOffer?->playback_url);
            if ($manualPlaybackUrl !== '') {
                return [
                    'url' => $manualPlaybackUrl,
                    'quality' => $entitlement?->quality ?? $manualOffer?->quality,
                    'embed_url' => null,
                    'content_format_id' => null,
                    'drm' => [],
                    'subtitles' => [],
                    'episode' => null,
                ];
            }

            return [
                'url' => null,
                'quality' => null,
                'embed_url' => null,
                'content_format_id' => null,
                'drm' => [],
                'subtitles' => [],
                'episode' => null,
                'message' => 'This title is not available in your territory or format.',
                'status' => Response::HTTP_FORBIDDEN,
            ];
        }

        $subtitles = $content->subtitleTracks
            ->filter(fn ($track) => $track->content_format_id === null || $track->content_format_id === $resolvedFormat->id)
            ->map(fn ($track) => [
                'id' => $track->id,
                'locale' => $track->locale,
                'label' => $track->label,
                'url' => $track->file_url,
                'is_default' => $track->is_default,
            ])
            ->values()
            ->all();

        if ($seriesEpisode !== null) {
            $episodeTitle = data_get($seriesEpisode, 'title');
            $episodeDescription = data_get($seriesEpisode, 'description');
            $episodeEmbedUrl = $this->bunnyEmbedUrlFromIds(
                data_get($seriesEpisode, 'bunny_library_id'),
                data_get($seriesEpisode, 'bunny_video_id'),
            );
            $episodeUrl = $episodeEmbedUrl
                ?: data_get($seriesEpisode, 'video_url')
                ?: data_get($seriesEpisode, 'trailer_url')
                ?: $this->bunnyToken->signedStreamUrl($resolvedFormat, expiresAt: $entitlement?->expires_at?->timestamp)
                ?: $primaryVideoUrl;
            $episodeVideoId = (string) (data_get($seriesEpisode, 'bunny_video_id') ?: $resolvedFormat->bunny_video_id);

            return [
                'url' => $episodeUrl,
                'embed_url' => $episodeEmbedUrl ?: $this->bunnyEmbedUrl($resolvedFormat),
                'hls_url' => $this->resolveWebHlsUrl($resolvedFormat),
                'bunny_auth' => $this->bunnyToken->embedViewToken($resolvedFormat, $episodeVideoId, $ttlSeconds),
                'embed_auth' => $this->bunnyToken->iframeViewToken($resolvedFormat, $episodeVideoId, $ttlSeconds),
                'quality' => $resolvedFormat->quality,
                'content_format_id' => $resolvedFormat->id,
                'drm' => $this->formatDrmData($resolvedFormat),
                'subtitles' => $subtitles,
                'episode' => [
                    'id' => (string) data_get($seriesEpisode, 'id'),
                    'season_number' => (int) data_get($seriesEpisode, '_season_number', 1),
                    'episode_number' => (int) data_get($seriesEpisode, 'episode_number', 1),
                    'title' => $this->localizedValue($episodeTitle, $resolvedLocale, $defaultLocale),
                    'description' => $this->localizedValue($episodeDescription, $resolvedLocale, $defaultLocale),
                    'runtime_minutes' => data_get($seriesEpisode, 'runtime_minutes'),
                    'thumbnail_url' => data_get($seriesEpisode, 'thumbnail_url'),
                    'backdrop_url' => data_get($seriesEpisode, 'backdrop_url'),
                    'bunny_library_id' => data_get($seriesEpisode, 'bunny_library_id'),
                    'bunny_video_id' => data_get($seriesEpisode, 'bunny_video_id'),
                ],
            ];
        }

        return [
            'url' => $this->bunnyToken->signedStreamUrl($resolvedFormat, expiresAt: $entitlement?->expires_at?->timestamp) ?: $primaryVideoUrl,
            'embed_url' => $this->bunnyEmbedUrl($resolvedFormat),
            // Lets the web client own the player instead of falling back to
            // Bunny's iframe, which cannot host our ad breaks or controls.
            // Gated: see services.bunny.web_native_playback.
            'hls_url' => $this->resolveWebHlsUrl($resolvedFormat),
            'bunny_auth' => $this->bunnyToken->embedViewToken($resolvedFormat, ttlSeconds: $ttlSeconds),
            'embed_auth' => $this->bunnyToken->iframeViewToken($resolvedFormat, ttlSeconds: $ttlSeconds),
            'quality' => $resolvedFormat->quality,
            'content_format_id' => $resolvedFormat->id,
            'drm' => $this->formatDrmData($resolvedFormat),
            'subtitles' => $subtitles,
            'episode' => null,
        ];
    }

    protected function bunnyEmbedUrl(ContentFormat $format): ?string
    {
        if ($format->stream_url && str_contains($format->stream_url, 'iframe.mediadelivery.net/embed/')) {
            return $format->stream_url;
        }

        return $this->bunnyEmbedUrlFromIds($format->bunny_library_id, $format->bunny_video_id);
    }

    protected function bunnyEmbedUrlFromIds(mixed $libraryId, mixed $videoId): ?string
    {
        if ($libraryId === null || $videoId === null) {
            return null;
        }

        if (! ctype_digit((string) $libraryId)) {
            return null;
        }

        return sprintf(
            'https://iframe.mediadelivery.net/embed/%s/%s?autoplay=true&responsive=true',
            rawurlencode((string) $libraryId),
            rawurlencode((string) $videoId),
        );
    }

    /**
     * @param  array{token: string, expires: int}|null  $authentication
     */
    protected function appendBunnyAuthentication(?string $url, ?array $authentication): ?string
    {
        if ($url === null || $authentication === null) {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.http_build_query([
            'token' => $authentication['token'],
            'expires' => $authentication['expires'],
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Resolved HLS playlist for the web player, or null to keep the iframe.
     *
     * Disabled by default because Bunny's iframe player is what decrypts
     * MediaCage DRM today; handing the browser a raw playlist without license
     * servers configured would stop protected titles from playing.
     */
    protected function resolveWebHlsUrl(ContentFormat $format): ?string
    {
        if (! (bool) config('services.bunny.web_native_playback', false)) {
            return null;
        }

        return $this->playlistResolver->resolve($format);
    }

    protected function formatDrmData(ContentFormat $format): array
    {
        $meta = is_array($format->meta) ? $format->meta : [];

        return [
            'policy' => $format->drm_policy,
            'servers' => $this->jsonObjectMap(data_get($meta, 'drm.servers', data_get($meta, 'license_servers', []))),
            'headers' => $this->jsonObjectMap(data_get($meta, 'drm.headers', [])),
            'clear_keys' => $this->jsonObjectMap(data_get($meta, 'drm.clear_keys', [])),
        ];
    }

    protected function jsonObjectMap(mixed $value): object|array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            return (object) [];
        }

        return $value;
    }

    protected function continueWatchingData(?int $userId, ?int $profileId, int $contentId, ?string $episodeId): ?array
    {
        if ($userId === null) {
            return null;
        }

        $progress = WatchProgress::query()
            ->where('user_id', $userId)
            ->where('account_profile_id', $profileId)
            ->where('content_id', $contentId)
            ->where('episode_id', $episodeId)
            ->latest('last_watched_at')
            ->first();

        if ($progress === null) {
            return null;
        }

        return [
            'position_seconds' => $progress->is_completed ? 0 : $progress->position_seconds,
            'duration_seconds' => $progress->duration_seconds,
            'watch_time_seconds' => $progress->watch_time_seconds,
            'last_watched_at' => $progress->last_watched_at?->toIso8601String(),
        ];
    }

    protected function resolveRequestedLocale(Request $request, User $user): string
    {
        $locale = (string) $request->query('locale', $user->preferred_locale ?: Content::supportedLocales()[0]);

        return in_array($locale, Content::supportedLocales(), true)
            ? $locale
            : Content::supportedLocales()[0];
    }
}
