<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountProfile;
use App\Models\BillingAddress;
use App\Models\Content;
use App\Models\ContentEntitlement;
use App\Models\Invitation;
use App\Models\Offer;
use App\Models\Permission;
use App\Models\PremiereEvent;
use App\Models\Role;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\AccountProfileService;
use App\Services\ParentalControlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class ApiController extends Controller
{
    protected function userData(User $user): array
    {
        $user->loadMissing('roles.permissions', 'contentAccesses.content', 'defaultBillingAddress');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'preferred_locale' => $user->preferred_locale,
            'status' => $user->status,
            'is_test_account' => $user->is_test_account,
            'phone' => $user->payment_phone,
            'avatar_url' => $user->avatar_url,
            'last_seen_at' => $user->last_seen_at?->toIso8601String(),
            'created_at' => $user->created_at?->toIso8601String(),
            'roles' => $user->roles->map(fn (Role $role) => $this->roleData($role))->values(),
            'permission_codes' => $user->permissionCodes(),
            'admin_panel_access' => $user->hasAdminPanelAccess(),
            'content_scope_assigned' => $user->hasScopedContentAccess(),
            'assigned_content_ids' => $user->assignedContentIds(),
            'assigned_contents' => $user->relationLoaded('contentAccesses')
                ? $user->contentAccesses
                    ->filter(fn ($assignment) => (bool) $assignment->can_view)
                    ->map(fn ($assignment) => [
                        'id' => $assignment->content_id,
                        'title' => $assignment->content?->original_title,
                        'slug' => $assignment->content?->slug,
                    ])
                    ->values()
                : [],
            'wallet' => $user->relationLoaded('wallet') && $user->wallet !== null
                ? $this->walletSummaryData($user->wallet)
                : null,
            'billing_address' => $user->relationLoaded('defaultBillingAddress')
                ? $this->billingAddressData($user->defaultBillingAddress)
                : null,
            'profiles' => $this->accountProfilesData($user),
        ];
    }

    protected function billingAddressData(?BillingAddress $address): ?array
    {
        if ($address === null) {
            return null;
        }

        return [
            'id' => $address->id,
            'full_name' => $address->full_name,
            'country_code' => $address->country_code,
            'administrative_area' => $address->administrative_area,
            'city' => $address->city,
            'postal_code' => $address->postal_code,
            'address_line1' => $address->address_line1,
            'address_line2' => $address->address_line2,
            'is_default' => (bool) $address->is_default,
            'created_at' => $address->created_at?->toIso8601String(),
            'updated_at' => $address->updated_at?->toIso8601String(),
        ];
    }

    protected function walletSummaryData(Wallet $wallet): array
    {
        $meta = $wallet->meta ?? [];

        return [
            'id' => $wallet->id,
            'currency' => $wallet->currency,
            'balance_amount' => round((float) $wallet->balance_amount, 2),
            'platform_credit_balance' => round((float) ($meta['platform_credit_balance'] ?? 0), 2),
            'own_credit_balance' => round((float) ($meta['own_credit_balance'] ?? 0), 2),
            'created_at' => $wallet->created_at?->toIso8601String(),
            'updated_at' => $wallet->updated_at?->toIso8601String(),
        ];
    }

    protected function walletTransactionData(WalletTransaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'type' => $transaction->type,
            'amount' => round((float) $transaction->amount, 2),
            'balance_after' => round((float) $transaction->balance_after, 2),
            'currency' => $transaction->currency,
            'description' => $transaction->description,
            'meta' => $transaction->meta ?? [],
            'processed_at' => $transaction->processed_at?->toIso8601String(),
            'created_at' => $transaction->created_at?->toIso8601String(),
        ];
    }

    protected function libraryItemData(ContentEntitlement $entitlement, string $locale = 'ro'): array
    {
        $entitlement->loadMissing('content.taxonomies', 'offer');
        $content = $entitlement->content;
        $defaultLocale = in_array($content->default_locale, Content::supportedLocales(), true)
            ? $content->default_locale
            : Content::supportedLocales()[0];
        $resolvedLocale = in_array($locale, Content::supportedLocales(), true)
            ? $locale
            : $defaultLocale;

        return [
            'id' => $entitlement->id,
            'content_id' => $content->id,
            'content_slug' => $content->slug,
            'content_type' => $content->type,
            'content_title' => $content->getTranslation('title', $resolvedLocale, false)
                ?? $content->getTranslation('title', $defaultLocale, false)
                ?? $content->original_title,
            'poster_url' => $content->poster_url,
            'backdrop_url' => $content->backdrop_url,
            'age_rating' => $content->age_rating,
            'offer_id' => $entitlement->offer_id,
            'offer_name' => $entitlement->offer?->name,
            'access_type' => $entitlement->access_type,
            'quality' => $entitlement->quality,
            'status' => $entitlement->isActive() ? ContentEntitlement::STATUS_ACTIVE : ContentEntitlement::STATUS_EXPIRED,
            'is_active' => $entitlement->isActive(),
            'currency' => $entitlement->currency,
            'price_amount' => round((float) $entitlement->price_amount, 2),
            'granted_at' => $entitlement->granted_at?->toIso8601String(),
            'activation_deadline_at' => $entitlement->activation_deadline_at?->toIso8601String(),
            'activated_at' => $entitlement->activated_at?->toIso8601String(),
            'rental_duration_seconds' => $entitlement->rental_duration_seconds,
            'awaiting_activation' => $entitlement->isActive() && $entitlement->activation_deadline_at !== null && $entitlement->activated_at === null,
            'expires_at' => $entitlement->expires_at?->toIso8601String(),
            'created_at' => $entitlement->created_at?->toIso8601String(),
            'updated_at' => $entitlement->updated_at?->toIso8601String(),
        ];
    }

    /**
     * 403 for a title above the profile's age limit. `requires_pin` tells the client the
     * profile's PIN unlocks it (POST profiles/{profile}/parental/unlock, then retry).
     */
    protected function parentalRefusal(AccountProfile $profile, Content $content): JsonResponse
    {
        $requiresPin = app(ParentalControlService::class)->requiresUnlock($profile, $content);

        return response()->json([
            'message' => $requiresPin
                ? 'Acest titlu depășește limita de vârstă a profilului. Introdu PIN-ul pentru a continua.'
                : 'Acest conținut depășește limita de vârstă permisă pentru profilul copil.',
            'requires_pin' => $requiresPin,
            'profile_id' => (string) $profile->id,
        ], 403);
    }

    protected function accountProfileData(AccountProfile $profile): array
    {
        return [
            'id' => (string) $profile->id,
            'name' => $profile->name,
            'avatar_label' => $profile->avatar_label,
            'avatar_color' => $profile->avatar_color,
            'is_kids' => $profile->is_kids,
            'is_default' => $profile->is_default,
            'has_pin' => $profile->hasPin(),
            'max_age_rating' => $profile->max_age_rating,
            'sort_order' => $profile->sort_order,
            'favorite_slugs' => $profile->relationLoaded('favorites')
                ? $profile->favorites->pluck('slug')->values()
                : [],
            'created_at' => $profile->created_at?->toIso8601String(),
            'updated_at' => $profile->updated_at?->toIso8601String(),
        ];
    }

    protected function accountProfilesData(User $user, bool $queryWhenMissing = false): Collection
    {
        if (! $user->relationLoaded('profiles') && ! $queryWhenMissing) {
            return collect();
        }

        $profiles = $user->relationLoaded('profiles')
            ? $user->profiles
            : $user->profiles()->with('favorites')->orderByDesc('is_default')->orderBy('sort_order')->get();

        return $profiles
            ->sortBy(fn (AccountProfile $profile): string => sprintf(
                '%d-%010d-%010d',
                $profile->is_default ? 0 : 1,
                (int) $profile->sort_order,
                (int) $profile->id,
            ))
            ->take(AccountProfileService::MAX_PROFILES_PER_ACCOUNT)
            ->map(fn (AccountProfile $profile) => $this->accountProfileData($profile))
            ->values();
    }

    protected function favoriteMapData(Collection $profiles): array
    {
        return $profiles
            ->sortBy(fn (AccountProfile $profile): string => sprintf(
                '%d-%010d-%010d',
                $profile->is_default ? 0 : 1,
                (int) $profile->sort_order,
                (int) $profile->id,
            ))
            ->take(AccountProfileService::MAX_PROFILES_PER_ACCOUNT)
            ->mapWithKeys(fn (AccountProfile $profile) => [
                (string) $profile->id => $profile->relationLoaded('favorites')
                    ? $profile->favorites->pluck('slug')->values()->all()
                    : [],
            ])
            ->all();
    }

    protected function roleData(Role $role): array
    {
        $role->loadMissing('permissions');

        return [
            'id' => $role->id,
            'name' => $role->name,
            'description' => $role->description,
            'is_system' => $role->is_system,
            'is_default' => $role->is_default,
            'admin_panel_access' => $role->admin_panel_access,
            'permission_codes' => $role->permissions->pluck('code')->values(),
            'permission_ids' => $role->permissions->pluck('id')->values(),
        ];
    }

    protected function permissionData(Permission $permission): array
    {
        return [
            'id' => $permission->id,
            'code' => $permission->code,
            'name' => $permission->name,
            'group' => $permission->group,
            'description' => $permission->description,
            'is_system' => $permission->is_system,
        ];
    }

    protected function invitationData(Invitation $invitation, ?Collection $roles = null): array
    {
        $roles ??= Role::query()
            ->whereIn('id', $invitation->role_ids ?? [])
            ->get();

        return [
            'id' => $invitation->id,
            'email' => $invitation->email,
            'name' => $invitation->name,
            'status' => $invitation->status,
            'role_ids' => $roles->pluck('id')->values(),
            'role_names' => $roles->pluck('name')->values(),
            'assigned_content_ids' => collect($invitation->assigned_content_ids ?? [])
                ->map(fn (mixed $contentId): int => (int) $contentId)
                ->values(),
            'expires_at' => $invitation->expires_at?->toIso8601String(),
            'accepted_at' => $invitation->accepted_at?->toIso8601String(),
            'created_at' => $invitation->created_at?->toIso8601String(),
        ];
    }

    protected function taxonomyData(Taxonomy $taxonomy, string $locale = 'ro'): array
    {
        // ro/ru/en always, then the taxonomy's own extra languages.
        $locales = [...Taxonomy::supportedLocales(), ...$taxonomy->extraLocales()];
        $name = collect($locales)
            ->mapWithKeys(fn (string $locale) => [$locale => $this->stringValue($taxonomy->getTranslation('name', $locale, false))])
            ->all();
        $description = collect($locales)
            ->mapWithKeys(fn (string $locale) => [$locale => $this->stringValue($taxonomy->getTranslation('description', $locale, false))])
            ->all();
        $localizedName = $this->validDisplayString($taxonomy->getTranslation('name', $locale, false))
            ?? $this->validDisplayString($taxonomy->getTranslation('name', 'ro', false))
            ?? $taxonomy->slug;
        $localizedDescription = $this->validDisplayString($taxonomy->getTranslation('description', $locale, false))
            ?? $this->validDisplayString($taxonomy->getTranslation('description', 'ro', false));

        return [
            'id' => $taxonomy->id,
            'type' => $taxonomy->type,
            'slug' => $taxonomy->slug,
            'active' => $taxonomy->active,
            'color' => $taxonomy->color,
            'content_count' => $taxonomy->content_count,
            'sort_order' => $taxonomy->sort_order,
            'name' => $name,
            'description' => $description,
            'extra_locales' => $taxonomy->extraLocales(),
            'localized_name' => $localizedName,
            'localized_description' => $localizedDescription,
            'created_at' => $taxonomy->created_at?->toIso8601String(),
            'updated_at' => $taxonomy->updated_at?->toIso8601String(),
        ];
    }

    protected function contentData(Content $content, string $locale = 'ro'): array
    {
        $content->loadMissing('taxonomies', 'offers.pricePlan', 'formats', 'rightsWindows', 'subtitleTracks', 'creators', 'premiereEvents', 'pricePlans');
        $taxonomies = $content->taxonomies;
        $offers = $content->offers;
        $offers->each(fn (Offer $offer) => $offer->setRelation('content', $content));
        $formats = $content->formats;
        $rightsWindows = $content->rightsWindows;
        $subtitleTracks = $content->subtitleTracks;
        $creators = $content->creators;
        $premiereEvents = $content->premiereEvents;
        $castMembers = collect($content->cast_members ?? [])->sortBy('sort_order')->values();
        $crewMembers = collect($content->crew_members ?? [])->sortBy('sort_order')->values();
        $crewRoleIds = $crewMembers
            ->flatMap(fn (array $member) => data_get($member, 'role_ids', []))
            ->map(fn (mixed $roleId): int => (int) $roleId)
            ->unique()
            ->values();
        $crewRoleTaxonomies = $crewRoleIds->isEmpty()
            ? collect()
            : Taxonomy::query()
                ->where('type', Taxonomy::TYPE_CREW_ROLE)
                ->whereIn('id', $crewRoleIds)
                ->get()
                ->keyBy('id');
        $videos = collect($content->videos ?? [])->sortBy('sort_order')->values();
        $primaryVideo = $videos->firstWhere('is_primary', true)
            ?? $videos->firstWhere('type', 'trailer')
            ?? $videos->first();
        $seasonRecords = collect($content->seasons ?? [])
            ->sortBy(fn (array $season): int => (int) data_get($season, 'season_number', data_get($season, 'sort_order', 0)))
            ->values();
        $activeOffers = $offers
            ->filter(fn (Offer $offer): bool => $offer->isCurrentlyAvailable())
            ->values();
        $hasFreeOffer = $offers->contains(fn (Offer $offer): bool => $offer->offer_type === Offer::TYPE_FREE);
        $availableQualities = $activeOffers->pluck('quality')->filter()->unique()->values();
        $fallbackQualities = collect($content->available_qualities ?? [])
            ->filter()
            ->unique()
            ->values();
        $resolvedQualities = $availableQualities->isNotEmpty() ? $availableQualities : $fallbackQualities;
        $resolvedIsFree = (bool) $content->is_free || $hasFreeOffer;
        $lowestOfferPrice = $resolvedIsFree
            ? 0
            : ($activeOffers->isNotEmpty()
            ? (float) $activeOffers->min('price_amount')
            : null);
        $countryOptions = Content::countryOptions($locale);
        $countryCodes = collect($content->country_codes ?? [])
            ->map(fn (mixed $countryCode): string => strtoupper(trim((string) $countryCode)))
            ->filter()
            ->unique()
            ->values();

        if ($countryCodes->isEmpty() && $content->country_code !== null) {
            $countryCodes = collect([$content->country_code]);
        }

        $countryCode = $countryCodes->first();
        $countryNames = $countryCodes
            ->map(fn (string $countryCode): string => $countryOptions[$countryCode] ?? $countryCode)
            ->values();
        $defaultLocale = in_array($content->default_locale, Content::supportedLocales(), true)
            ? $content->default_locale
            : Content::supportedLocales()[0];
        $resolvedLocale = in_array($locale, Content::supportedLocales(), true)
            ? $locale
            : $defaultLocale;
        $subtitleLocales = collect($content->subtitle_locales ?? [])
            ->map(fn (mixed $locale): string => strtolower(trim((string) $locale)))
            ->filter(fn (string $locale): bool => in_array($locale, Content::supportedLocales(), true))
            ->unique()
            ->values();
        $audioLocales = $this->audioLocales($formats, $defaultLocale);
        $seasons = $seasonRecords
            ->map(function (array $season) use ($defaultLocale, $resolvedLocale) {
                $title = data_get($season, 'title');
                $description = data_get($season, 'description');
                $seasonNumber = (int) data_get($season, 'season_number', 1);
                $seasonId = (string) (data_get($season, 'id') ?: "season-{$seasonNumber}");

                return [
                    'id' => $seasonId,
                    'season_number' => $seasonNumber,
                    'title' => $this->translatableValueOrNull($title),
                    'localized_title' => $this->localizedValue($title, $resolvedLocale, $defaultLocale),
                    'description' => $this->translatableValueOrNull($description),
                    'localized_description' => $this->localizedValue($description, $resolvedLocale, $defaultLocale),
                    'poster_url' => data_get($season, 'poster_url'),
                    'sort_order' => (int) data_get($season, 'sort_order', 0),
                    'episodes' => collect(data_get($season, 'episodes', []))
                        ->sortBy(fn (array $episode): int => (int) data_get($episode, 'episode_number', data_get($episode, 'sort_order', 0)))
                        ->values()
                        ->map(function (array $episode) use ($defaultLocale, $resolvedLocale, $seasonNumber) {
                            $title = data_get($episode, 'title');
                            $description = data_get($episode, 'description');
                            $episodeNumber = (int) data_get($episode, 'episode_number', 1);
                            $episodeId = (string) (data_get($episode, 'id') ?: "season-{$seasonNumber}-episode-{$episodeNumber}");

                            return [
                                'id' => $episodeId,
                                'episode_number' => $episodeNumber,
                                'title' => $this->translatableValue($title),
                                'localized_title' => $this->localizedValue($title, $resolvedLocale, $defaultLocale),
                                'description' => $this->translatableValueOrNull($description),
                                'localized_description' => $this->localizedValue($description, $resolvedLocale, $defaultLocale),
                                'runtime_minutes' => data_get($episode, 'runtime_minutes'),
                                'thumbnail_url' => data_get($episode, 'thumbnail_url'),
                                'backdrop_url' => data_get($episode, 'backdrop_url'),
                                'bunny_library_id' => data_get($episode, 'bunny_library_id'),
                                'bunny_video_id' => data_get($episode, 'bunny_video_id'),
                                'video_url' => data_get($episode, 'video_url'),
                                'trailer_url' => data_get($episode, 'trailer_url'),
                                'sort_order' => (int) data_get($episode, 'sort_order', 0),
                            ];
                        })
                        ->all(),
                ];
            })
            ->values();

        return [
            'id' => $content->id,
            'type' => $content->type,
            'type_label' => Content::typeLabel($content->type, $resolvedLocale),
            'slug' => $content->slug,
            'movie_id' => $content->movie_id,
            'default_locale' => $defaultLocale,
            'extra_locales' => $content->extraLocales(),
            'status' => $content->status,
            'original_title' => $content->original_title,
            'title' => $content->getTranslations('title'),
            'tagline' => $content->getTranslations('tagline'),
            'short_description' => $content->getTranslations('short_description'),
            'description' => $content->getTranslations('description'),
            'editor_notes' => $content->getTranslations('editor_notes'),
            'meta_title' => $content->getTranslations('meta_title'),
            'meta_description' => $content->getTranslations('meta_description'),
            'localized_title' => $this->localizedTitle($content, $resolvedLocale, $defaultLocale),
            'localized_short_description' => $content->getTranslation('short_description', $resolvedLocale, false)
                ?? $content->getTranslation('short_description', $defaultLocale, false),
            'release_year' => $content->release_year,
            'country_code' => $countryCode,
            'country_codes' => $countryCodes->all(),
            'country_name' => $countryNames->first(),
            'country_names' => $countryNames->all(),
            'imdb_rating' => $content->imdb_rating,
            'imdb_id' => $content->imdb_id,
            'imdb_rating_synced_at' => $content->imdb_rating_synced_at?->toIso8601String(),
            'platform_rating' => $content->platform_rating,
            'runtime_minutes' => $content->runtime_minutes,
            'age_rating' => $content->age_rating,
            'age_rating_label' => Content::ageRatingLabels()[$content->age_rating] ?? $content->age_rating,
            'poster_url' => $content->poster_url,
            'backdrop_url' => $content->backdrop_url,
            'hero_desktop_url' => $content->hero_desktop_url,
            'hero_mobile_url' => $content->hero_mobile_url,
            'trailer_url' => $content->trailer_url ?: data_get($primaryVideo, 'video_url'),
            'preview_images' => $content->preview_images ?? [],
            'cast' => $castMembers
                ->map(function (array $member) use ($defaultLocale, $resolvedLocale) {
                    $creditType = (string) (data_get($member, 'credit_type') ?: 'lead_actor');
                    $characterName = data_get($member, 'character_name', data_get($member, 'role'));

                    return [
                        'id' => (string) data_get($member, 'id'),
                        'name' => data_get($member, 'name'),
                        'credit_type' => $creditType,
                        'credit_type_label' => Content::localizedOptionLabel(
                            Content::castCreditTypeTranslations(),
                            $creditType,
                            $resolvedLocale,
                            $defaultLocale,
                        ),
                        'character_name' => $this->translatableValue($characterName),
                        'localized_character_name' => $this->localizedValue($characterName, $resolvedLocale, $defaultLocale),
                        'role' => $this->localizedValue($characterName, $resolvedLocale, $defaultLocale),
                        'avatar_url' => data_get($member, 'avatar_url'),
                        'sort_order' => (int) data_get($member, 'sort_order', 0),
                    ];
                })
                ->values(),
            'crew' => $crewMembers
                ->map(function (array $member) use ($defaultLocale, $resolvedLocale, $crewRoleTaxonomies) {
                    $creditType = (string) (data_get($member, 'credit_type') ?: 'director');
                    $roleIds = collect(data_get($member, 'role_ids', []))
                        ->map(fn (mixed $roleId): int => (int) $roleId)
                        ->filter(fn (int $roleId): bool => $crewRoleTaxonomies->has($roleId))
                        ->unique()
                        ->values();
                    $roleLabels = $roleIds
                        ->map(fn (int $roleId): string => $crewRoleTaxonomies->get($roleId)?->getTranslation('name', $resolvedLocale, false)
                            ?? $crewRoleTaxonomies->get($roleId)?->getTranslation('name', $defaultLocale, false)
                            ?? $crewRoleTaxonomies->get($roleId)?->getTranslation('name', 'ro', false)
                            ?? $crewRoleTaxonomies->get($roleId)?->slug
                            ?? '')
                        ->filter()
                        ->values();
                    $jobTitle = data_get($member, 'job_title', data_get($member, 'job'));
                    $localizedJobTitle = ($roleLabels->isNotEmpty() ? $roleLabels->implode(', ') : null)
                        ?: $this->localizedValue($jobTitle, $resolvedLocale, $defaultLocale)
                        ?: Content::localizedOptionLabel(
                            Content::crewCreditTypeTranslations(),
                            $creditType,
                            $resolvedLocale,
                            $defaultLocale,
                        );

                    return [
                        'id' => (string) data_get($member, 'id'),
                        'name' => data_get($member, 'name'),
                        'credit_type' => $creditType,
                        'credit_type_label' => Content::localizedOptionLabel(
                            Content::crewCreditTypeTranslations(),
                            $creditType,
                            $resolvedLocale,
                            $defaultLocale,
                        ),
                        'role_ids' => $roleIds->all(),
                        'roles' => $roleIds
                            ->map(fn (int $roleId): array => $this->taxonomyData($crewRoleTaxonomies->get($roleId), $resolvedLocale))
                            ->values(),
                        'job_title' => $this->translatableValue($jobTitle),
                        'localized_job_title' => $localizedJobTitle,
                        'job' => $localizedJobTitle,
                        'avatar_url' => data_get($member, 'avatar_url'),
                        'sort_order' => (int) data_get($member, 'sort_order', 0),
                    ];
                })
                ->values(),
            'videos' => $videos
                ->map(function (array $video) use ($defaultLocale, $resolvedLocale) {
                    $title = data_get($video, 'title');
                    $description = data_get($video, 'description');

                    return [
                        'id' => (string) data_get($video, 'id'),
                        'type' => data_get($video, 'type'),
                        'title' => $this->translatableValue($title),
                        'localized_title' => $this->localizedValue($title, $resolvedLocale, $defaultLocale),
                        'description' => $this->translatableValueOrNull($description),
                        'localized_description' => $this->localizedValue($description, $resolvedLocale, $defaultLocale),
                        'video_url' => data_get($video, 'video_url'),
                        'thumbnail_url' => data_get($video, 'thumbnail_url'),
                        'duration_seconds' => data_get($video, 'duration_seconds'),
                        'is_primary' => (bool) data_get($video, 'is_primary', false),
                        'sort_order' => (int) data_get($video, 'sort_order', 0),
                    ];
                })
                ->values(),
            'seasons' => $seasons->all(),
            'seasons_count' => $seasons->count(),
            'episodes_count' => $seasons->sum(fn (array $season): int => count($season['episodes'] ?? [])),
            'audio_locales' => $audioLocales->all(),
            'subtitle_locales' => $subtitleLocales->all(),
            'available_qualities' => $resolvedQualities->values(),
            'is_free' => $resolvedIsFree,
            'price_amount' => (float) ($content->price_amount ?? 0),
            'currency' => $content->currency ?: Content::DEFAULT_CURRENCY,
            'rental_days' => $content->rental_days,
            'lowest_price' => $resolvedIsFree
                ? 0
                : ($lowestOfferPrice ?? (float) ($content->price_amount ?? 0)),
            'offers_count' => $offers->count(),
            'active_offers_count' => $activeOffers->count(),
            'sort_order' => $content->sort_order,
            'canonical_url' => $content->canonical_url,
            'published_at' => $content->published_at?->toIso8601String(),
            'taxonomy_ids' => $taxonomies->pluck('id')->map(fn ($id) => (int) $id)->values(),
            'genres' => $taxonomies
                ->where('type', Taxonomy::TYPE_GENRE)
                ->map(fn (Taxonomy $taxonomy) => $this->taxonomyData($taxonomy, $resolvedLocale))
                ->values(),
            'collections' => $taxonomies
                ->where('type', Taxonomy::TYPE_COLLECTION)
                ->map(fn (Taxonomy $taxonomy) => $this->taxonomyData($taxonomy, $resolvedLocale))
                ->values(),
            'tags' => $taxonomies
                ->where('type', Taxonomy::TYPE_TAG)
                ->map(fn (Taxonomy $taxonomy) => $this->taxonomyData($taxonomy, $resolvedLocale))
                ->values(),
            'badges' => $taxonomies
                ->where('type', Taxonomy::TYPE_BADGE)
                ->map(fn (Taxonomy $taxonomy) => $this->taxonomyData($taxonomy, $resolvedLocale))
                ->values(),
            'offers' => $offers
                ->map(fn (Offer $offer) => $this->offerData($offer, $resolvedLocale))
                ->values(),
            'price_plan_ids' => $content->pricePlans->pluck('id')->values(),
            'content_formats' => $formats
                ->map(fn ($format) => [
                    'id' => $format->id,
                    'quality' => $format->quality,
                    'format_type' => $format->format_type,
                    'bunny_library_id' => $format->bunny_library_id,
                    'bunny_video_id' => $format->bunny_video_id,
                    'stream_url' => $format->stream_url,
                    'token_path' => $format->token_path,
                    'drm_policy' => $format->drm_policy,
                    'is_active' => $format->is_active,
                    'is_default' => $format->is_default,
                    'sort_order' => $format->sort_order,
                    'meta' => $format->meta ?? [],
                ])
                ->values(),
            'rights_windows' => $rightsWindows
                ->map(fn ($window) => [
                    'id' => $window->id,
                    'content_format_id' => $window->content_format_id,
                    'content_format_quality' => optional($formats->firstWhere('id', $window->content_format_id))->quality,
                    'country_code' => $window->country_code,
                    'is_allowed' => $window->is_allowed,
                    'starts_at' => $window->starts_at?->toIso8601String(),
                    'ends_at' => $window->ends_at?->toIso8601String(),
                    'meta' => $window->meta ?? [],
                ])
                ->values(),
            'subtitle_tracks' => $subtitleTracks
                ->map(fn ($track) => [
                    'id' => $track->id,
                    'content_format_id' => $track->content_format_id,
                    'content_format_quality' => optional($formats->firstWhere('id', $track->content_format_id))->quality,
                    'locale' => $track->locale,
                    'label' => $track->label,
                    'file_url' => $track->file_url,
                    'is_default' => $track->is_default,
                    'sort_order' => $track->sort_order,
                ])
                ->values(),
            'premiere_events' => $premiereEvents
                ->map(fn (PremiereEvent $event) => [
                    'id' => $event->id,
                    'title' => $event->title,
                    'starts_at' => $event->starts_at?->toIso8601String(),
                    'ends_at' => $event->ends_at?->toIso8601String(),
                    'is_active' => $event->is_active,
                    'is_public' => $event->is_public,
                    'meta' => $event->meta ?? [],
                ])
                ->values(),
            'creators' => $creators
                ->map(fn ($creator) => [
                    'id' => $creator->id,
                    'name' => $creator->name,
                    'email' => $creator->email,
                    'company_name' => $creator->company_name,
                    'platform_fee_percent' => $creator->platform_fee_percent,
                    'assignment_role' => data_get($creator->pivot, 'role', 'owner'),
                    'is_primary' => (bool) data_get($creator->pivot, 'is_primary', false),
                ])
                ->values(),
            'creator_ids' => $creators->pluck('id')->map(fn ($id) => (int) $id)->values(),
            // One titular per title (unique in content_creator_assignments).
            'rights_holder_id' => $creators->first()?->id,
            'rights_holder' => ($holder = $creators->first()) ? [
                'id' => $holder->id,
                'name' => $holder->name,
                'company_name' => $holder->company_name,
                'is_vat_payer' => (bool) $holder->is_vat_payer,
            ] : null,
            'created_at' => $content->created_at?->toIso8601String(),
            'updated_at' => $content->updated_at?->toIso8601String(),
        ];
    }

    protected function publicContentCardData(Content $content, string $locale = 'ro'): array
    {
        $content->loadMissing('premiereEvents');
        $adminData = $this->contentData($content, $locale);
        $nextPremiere = $content->premiereEvents
            ->where('is_active', true)
            ->where('is_public', true)
            ->filter(fn (PremiereEvent $event): bool => $event->starts_at !== null && $event->starts_at->isFuture())
            ->sortBy('starts_at')
            ->first();

        return [
            'id' => (string) $adminData['id'],
            'type' => $adminData['type'],
            'type_label' => $adminData['type_label'],
            'title' => $adminData['localized_title'],
            'original_title' => $adminData['original_title'],
            'slug' => $adminData['slug'],
            'movie_id' => $adminData['movie_id'],
            'short_description' => $adminData['localized_short_description'] ?? '',
            'tagline' => $this->localizedValue($adminData['tagline'] ?? null, $locale, $adminData['default_locale'] ?? 'ro') ?? '',
            'release_year' => $adminData['release_year'],
            'country_code' => $adminData['country_code'],
            'country_codes' => $adminData['country_codes'],
            'country_name' => $adminData['country_name'],
            'country_names' => $adminData['country_names'],
            'imdb_rating' => $adminData['imdb_rating'],
            'platform_rating' => $adminData['platform_rating'],
            'runtime_minutes' => $adminData['runtime_minutes'],
            'age_rating' => $adminData['age_rating'],
            'age_rating_label' => $adminData['age_rating_label'],
            'audio_locales' => $adminData['audio_locales'],
            'subtitle_locales' => $adminData['subtitle_locales'],
            'genres' => collect($adminData['genres'])->pluck('localized_name')->filter()->values(),
            // The same genres with their slugs, so the apps can open the catalog filtered on one.
            'genre_items' => collect($adminData['genres'])
                ->filter(fn (array $genre) => filled($genre['localized_name'] ?? null))
                ->map(fn (array $genre) => [
                    'slug' => $genre['slug'],
                    'label' => $genre['localized_name'],
                    'color' => $genre['color'] ?? null,
                ])
                ->values(),
            'collections' => collect($adminData['collections'])->pluck('localized_name')->filter()->values(),
            'tags' => collect($adminData['tags'])->pluck('localized_name')->filter()->values(),
            'badges' => collect($adminData['badges'])
                ->map(fn (array $badge) => [
                    'id' => (string) $badge['id'],
                    'slug' => $badge['slug'],
                    'label' => $badge['localized_name'],
                    'color' => $badge['color'],
                ])
                ->values(),
            'is_free' => $adminData['is_free'],
            'poster_url' => $adminData['poster_url'],
            'backdrop_url' => $adminData['backdrop_url'],
            'hero_desktop_url' => $adminData['hero_desktop_url'],
            'hero_mobile_url' => $adminData['hero_mobile_url'],
            'trailer_url' => $adminData['trailer_url'],
            'premiere_event' => $nextPremiere ? [
                'id' => $nextPremiere->id,
                'title' => $nextPremiere->title,
                'starts_at' => $nextPremiere->starts_at?->toIso8601String(),
                'ends_at' => $nextPremiere->ends_at?->toIso8601String(),
            ] : null,
            'lowest_price' => (float) ($adminData['lowest_price'] ?? 0),
            'currency' => $adminData['currency'],
            'available_qualities' => $adminData['available_qualities'],
        ];
    }

    protected function publicContentDetailData(Content $content, string $locale = 'ro'): array
    {
        $cardData = $this->publicContentCardData($content, $locale);
        $adminData = $this->contentData($content, $locale);
        $description = data_get($adminData, "description.$locale")
            ?? data_get($adminData, "description.{$adminData['default_locale']}")
            ?? '';
        $editorNotes = data_get($adminData, "editor_notes.$locale")
            ?? data_get($adminData, "editor_notes.{$adminData['default_locale']}");
        $metaTitle = data_get($adminData, "meta_title.$locale")
            ?? data_get($adminData, "meta_title.{$adminData['default_locale']}");
        $metaDescription = data_get($adminData, "meta_description.$locale")
            ?? data_get($adminData, "meta_description.{$adminData['default_locale']}");
        $offers = collect($adminData['offers'] ?? [])
            ->filter(fn (array $offer): bool => (bool) ($offer['is_currently_available'] ?? false))
            ->map(fn (array $offer): array => collect($offer)->except(['playback_url'])->all())
            ->values();
        $cast = collect($adminData['cast'] ?? [])
            ->map(fn (array $member): array => [
                'id' => (string) data_get($member, 'id'),
                'name' => data_get($member, 'name'),
                'credit_type' => data_get($member, 'credit_type'),
                'credit_type_label' => data_get($member, 'credit_type_label'),
                'role' => data_get($member, 'localized_character_name', data_get($member, 'role')),
                'avatar_url' => data_get($member, 'avatar_url'),
                'sort_order' => (int) data_get($member, 'sort_order', 0),
            ])
            ->values()
            ->all();
        $crew = collect($adminData['crew'] ?? [])
            ->map(fn (array $member): array => [
                'id' => (string) data_get($member, 'id'),
                'name' => data_get($member, 'name'),
                'credit_type' => data_get($member, 'credit_type'),
                'credit_type_label' => data_get($member, 'credit_type_label'),
                'job' => data_get($member, 'localized_job_title', data_get($member, 'job')),
                'avatar_url' => data_get($member, 'avatar_url'),
                'sort_order' => (int) data_get($member, 'sort_order', 0),
            ])
            ->values()
            ->all();
        $videos = collect($adminData['videos'] ?? [])
            ->map(fn (array $video): array => [
                'id' => (string) data_get($video, 'id'),
                'type' => data_get($video, 'type'),
                'title' => data_get($video, 'localized_title', data_get($video, 'title')),
                'description' => data_get($video, 'localized_description'),
                'video_url' => data_get($video, 'video_url'),
                'thumbnail_url' => data_get($video, 'thumbnail_url'),
                'duration_seconds' => data_get($video, 'duration_seconds'),
                'is_primary' => (bool) data_get($video, 'is_primary', false),
                'sort_order' => (int) data_get($video, 'sort_order', 0),
            ])
            ->values()
            ->all();
        $seasons = collect($adminData['seasons'] ?? [])
            ->map(fn (array $season): array => [
                'id' => (string) data_get($season, 'id'),
                'season_number' => (int) data_get($season, 'season_number', 1),
                'title' => data_get($season, 'localized_title'),
                'description' => data_get($season, 'localized_description'),
                'poster_url' => data_get($season, 'poster_url'),
                'sort_order' => (int) data_get($season, 'sort_order', 0),
                'episodes' => collect(data_get($season, 'episodes', []))
                    ->map(fn (array $episode): array => [
                        'id' => (string) data_get($episode, 'id'),
                        'episode_number' => (int) data_get($episode, 'episode_number', 1),
                        'title' => data_get($episode, 'localized_title', data_get($episode, 'title')),
                        'description' => data_get($episode, 'localized_description'),
                        'runtime_minutes' => data_get($episode, 'runtime_minutes'),
                        'thumbnail_url' => data_get($episode, 'thumbnail_url'),
                        'backdrop_url' => data_get($episode, 'backdrop_url'),
                        'trailer_url' => data_get($episode, 'trailer_url'),
                        'sort_order' => (int) data_get($episode, 'sort_order', 0),
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();

        return [
            ...$cardData,
            'description' => $description,
            'editor_notes' => $editorNotes,
            'runtime_minutes' => $adminData['runtime_minutes'],
            'age_rating' => $adminData['age_rating'],
            'age_rating_label' => $adminData['age_rating_label'],
            'default_locale' => $adminData['default_locale'],
            'extra_translations' => $this->extraTranslationsData($content),
            'meta_title' => $metaTitle,
            'meta_description' => $metaDescription,
            'canonical_url' => $adminData['canonical_url'],
            'preview_images' => $adminData['preview_images'],
            'cast' => $cast,
            'crew' => $crew,
            'videos' => $videos,
            'seasons' => $seasons,
            'seasons_count' => $adminData['seasons_count'],
            'episodes_count' => $adminData['episodes_count'],
            'audio_locales' => $adminData['audio_locales'],
            'subtitle_locales' => $adminData['subtitle_locales'],
            'offers' => ($adminData['is_free'] ?? false) && $offers->isEmpty()
                ? [[
                    'id' => "{$content->id}-free",
                    'name' => 'Free access',
                    'offer_type' => 'free',
                    'offer_type_label' => 'Free',
                    'quality' => data_get($adminData, 'available_qualities.0', 'HD'),
                    'currency' => $content->currency ?: Content::DEFAULT_CURRENCY,
                    'price_amount' => 0,
                    'rental_days' => null,
                    'access_label' => 'Free',
                    'starts_at' => null,
                    'ends_at' => null,
                    'is_active' => true,
                    'is_currently_available' => true,
                    'availability_status' => 'active',
                ]]
                : $offers->values()->all(),
            'has_active_access' => (bool) ($adminData['is_free'] ?? false),
            'access_expires_at' => null,
            'parent' => null,
            'children' => [],
        ];
    }

    /**
     * The title's texts in its extra languages (beyond ro/ru/en), for a "read in" switch on
     * the detail page. Languages with no text are left out; a missing field is null.
     */
    protected function extraTranslationsData(Content $content): array
    {
        $labels = Content::extraLocaleOptions();

        return collect($content->extraLocales())
            ->map(function (string $locale) use ($content, $labels): array {
                $texts = collect(Content::EXTRA_LOCALE_FIELDS)
                    ->mapWithKeys(function (string $field) use ($content, $locale): array {
                        $value = trim((string) $content->getTranslation($field, $locale, false));

                        return [$field => $value !== '' ? $value : null];
                    });

                return [
                    'locale' => $locale,
                    'label' => $labels[$locale] ?? strtoupper($locale),
                    ...$texts->all(),
                ];
            })
            ->filter(fn (array $translation): bool => collect(Content::EXTRA_LOCALE_FIELDS)
                ->contains(fn (string $field): bool => $translation[$field] !== null))
            ->values()
            ->all();
    }

    protected function translatableValue(mixed $value): array
    {
        if (is_array($value) && $this->hasLocalizedPayload($value)) {
            return collect(Content::supportedLocales())
                ->mapWithKeys(fn (string $locale) => [$locale => $this->stringValue($value[$locale] ?? '')])
                ->all();
        }

        $stringValue = $this->stringValue($value);

        return collect(Content::supportedLocales())
            ->mapWithKeys(fn (string $locale) => [$locale => $stringValue])
            ->all();
    }

    protected function audioLocales(Collection $formats, ?string $fallbackLocale): Collection
    {
        $locales = $formats
            ->flatMap(function ($format): array {
                $meta = is_array($format->meta ?? null) ? $format->meta : [];

                return [
                    ...$this->normalizeLocaleList(data_get($meta, 'audio_locales', [])),
                    ...$this->normalizeLocaleList(data_get($meta, 'audio_languages', [])),
                    ...$this->normalizeLocaleList(data_get($meta, 'audio', [])),
                    ...$this->normalizeLocaleList(data_get($meta, 'language')),
                    ...$this->normalizeLocaleList(data_get($meta, 'locale')),
                ];
            })
            ->filter(fn (string $locale): bool => in_array($locale, Content::supportedLocales(), true))
            ->unique()
            ->values();

        if ($locales->isNotEmpty()) {
            return $locales;
        }

        $fallback = strtolower(trim((string) $fallbackLocale));

        return in_array($fallback, Content::supportedLocales(), true)
            ? collect([$fallback])
            : collect();
    }

    protected function normalizeLocaleList(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_string($value)) {
            $value = preg_split('/[,\s|]+/', $value) ?: [];
        }

        if (! is_array($value)) {
            $value = [$value];
        }

        return collect($value)
            ->map(fn (mixed $locale): string => strtolower(trim((string) $locale)))
            ->filter()
            ->values()
            ->all();
    }

    protected function translatableValueOrNull(mixed $value): ?array
    {
        $translations = $this->translatableValue($value);

        return collect($translations)->filter(fn (?string $item): bool => filled($item))->isNotEmpty()
            ? $translations
            : null;
    }

    protected function localizedValue(mixed $value, string $locale, string $fallbackLocale): ?string
    {
        if (is_array($value) && $this->hasLocalizedPayload($value)) {
            $resolved = $this->stringValue($value[$locale] ?? '')
                ?: $this->stringValue($value[$fallbackLocale] ?? '');

            return $resolved !== '' ? $resolved : null;
        }

        $stringValue = $this->stringValue($value);

        return $stringValue !== '' ? $stringValue : null;
    }

    protected function stringValue(mixed $value): string
    {
        if (is_array($value)) {
            foreach ($value as $nestedValue) {
                $stringValue = $this->stringValue($nestedValue);

                if ($stringValue !== '') {
                    return $stringValue;
                }
            }

            return '';
        }

        if ($value === null) {
            return '';
        }

        if (is_object($value) && ! method_exists($value, '__toString')) {
            return '';
        }

        return trim((string) $value);
    }

    protected function validDisplayString(mixed $value): ?string
    {
        $stringValue = $this->stringValue($value);

        if ($stringValue === ''
            || str_contains($stringValue, 'Illuminate\\Support\\Collection')
            || strcasecmp($stringValue, '[object Object]') === 0
            || strcasecmp($stringValue, 'collection') === 0
        ) {
            return null;
        }

        return $stringValue;
    }

    protected function localizedTitle(Content $content, string $locale, string $fallbackLocale): string
    {
        foreach (array_unique([$locale, 'ro', 'en', 'ru', $fallbackLocale]) as $candidateLocale) {
            $title = trim((string) $content->getTranslation('title', $candidateLocale, false));

            if ($title !== '') {
                return $title;
            }
        }

        return $content->original_title;
    }

    protected function hasLocalizedPayload(array $value): bool
    {
        return collect(Content::supportedLocales())
            ->contains(fn (string $locale): bool => array_key_exists($locale, $value));
    }

    protected function offerData(Offer $offer, string $locale = 'ro'): array
    {
        $offer->loadMissing('content');
        $content = $offer->content;
        $contentTitle = $content?->getTranslation('title', $locale, false)
            ?? $content?->getTranslation('title', $content?->default_locale ?: 'ro', false)
            ?? $content?->original_title;
        $availabilityStatus = $offer->is_active ? 'active' : 'inactive';

        if ($offer->is_active && $offer->starts_at !== null && $offer->starts_at->isFuture()) {
            $availabilityStatus = 'scheduled';
        }

        if ($offer->is_active && $offer->ends_at !== null && $offer->ends_at->isPast()) {
            $availabilityStatus = 'expired';
        }

        if ($offer->is_active && $offer->is_hidden_by_plan) {
            $availabilityStatus = 'hidden_by_plan';
        }

        return [
            'id' => $offer->id,
            'content_id' => $offer->content_id,
            'price_plan_id' => $offer->price_plan_id,
            // Shown on the website and apps: the plan's public name and colour, never the internal name.
            'plan' => $offer->price_plan_id !== null && $offer->pricePlan !== null
                ? ['name' => $offer->pricePlan->publicName(), 'color' => $offer->pricePlan->color]
                : null,
            'content_slug' => $content?->slug,
            'content_title' => $contentTitle,
            'content_type' => $content?->type,
            'poster_url' => $content?->poster_url,
            'name' => $offer->name,
            'offer_type' => $offer->offer_type,
            'offer_type_label' => Offer::typeLabels()[$offer->offer_type] ?? ucfirst($offer->offer_type),
            'quality' => $offer->quality,
            'currency' => $offer->currency,
            'price_amount' => (float) $offer->price_amount,
            'playback_url' => $offer->playback_url,
            'rental_days' => $offer->rental_days,
            'rental_hours' => $offer->rental_hours,
            'access_label' => $offer->offer_type === Offer::TYPE_FREE
                ? 'Free'
                : ($offer->offer_type === Offer::TYPE_LIFETIME
                    ? 'Forever'
                    : $offer->rentalDurationLabel()),
            'is_active' => $offer->is_active,
            'is_hidden_by_plan' => (bool) $offer->is_hidden_by_plan,
            'is_currently_available' => $offer->isCurrentlyAvailable(),
            'availability_status' => $availabilityStatus,
            'starts_at' => $offer->starts_at?->toIso8601String(),
            'ends_at' => $offer->ends_at?->toIso8601String(),
            'sort_order' => $offer->sort_order,
            'created_at' => $offer->created_at?->toIso8601String(),
            'updated_at' => $offer->updated_at?->toIso8601String(),
        ];
    }
}
