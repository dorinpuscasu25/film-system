<?php

namespace App\Http\Controllers\Api;

use App\Models\Content;
use App\Models\HomePageSection;
use App\Models\Offer;
use App\Models\Taxonomy;
use App\Services\ContentSearchService;
use App\Services\HomePageService;
use App\Services\IpGeoLocationService;
use App\Services\PlaybackAccessService;
use App\Services\StorefrontCacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PublicCatalogController extends ApiController
{
    /** @var array<string, array> */
    private array $contentCardCache = [];

    public function __construct(
        protected ContentSearchService $contentSearch,
        protected HomePageService $homePageService,
        protected PlaybackAccessService $playbackAccess,
        protected IpGeoLocationService $geoLocation,
        protected StorefrontCacheService $storefrontCache,
    ) {}

    public function homeVersion(): JsonResponse
    {
        return response()->json([
            'version' => $this->storefrontCache->version(),
        ])->header('Cache-Control', 'private, no-cache, must-revalidate');
    }

    public function home(Request $request): JsonResponse
    {
        $locale = $this->resolveLocale($request);
        $countryCode = $this->geoLocation->resolveCountryCode($request);
        $payload = $this->storefrontCache->remember('home', [
            'locale' => $locale,
            'country' => $countryCode ?: 'global',
        ], function () use ($locale, $countryCode): array {
            $legacyData = $this->legacyHomeData($locale, $countryCode);
            $resolvedSections = $this->homePageService->activeSections();
            $heroSection = $resolvedSections->firstWhere('section_type', HomePageSection::TYPE_HERO_SLIDER);
            $heroSlides = $heroSection
                ? $this->homePageService->resolveHeroSlides($heroSection)
                    ->filter(
                        fn (array $slide): bool => data_get($slide, 'content') instanceof Content
                            && $this->isCatalogVisible(data_get($slide, 'content'), $countryCode),
                    )
                    ->map(fn (array $slide) => $this->publicHeroSlideData($slide, $locale))
                    ->values()
                : collect();
            $carouselSections = $resolvedSections
                ->where('section_type', HomePageSection::TYPE_CONTENT_CAROUSEL)
                ->map(function (HomePageSection $section) use ($locale, $countryCode): array {
                    return [
                        'id' => (string) $section->id,
                        'name' => $section->name,
                        'section_type' => $section->section_type,
                        'source_mode' => $section->source_mode,
                        'sort_order' => (int) $section->sort_order,
                        'title' => $section->getTranslation('title', $locale, false)
                            ?? $section->getTranslation('title', 'ro', false)
                            ?? $section->name,
                        'subtitle' => $section->getTranslation('subtitle', $locale, false)
                            ?? $section->getTranslation('subtitle', 'ro', false),
                        'items' => $this->homePageService->resolveCarouselItems($section)
                            ->filter(fn (Content $content) => $this->isCatalogVisible($content, $countryCode))
                            ->map(fn (Content $content) => $this->publicContentCardData($content, $locale))
                            ->values()
                            ->all(),
                    ];
                })
                ->filter(fn (array $section): bool => count($section['items']) > 0)
                ->values();
            $hero = $heroSlides->first()['content'] ?? $legacyData['hero'];

            return [
                'locale' => $locale,
                'hero_slides' => $heroSlides->values()->all(),
                'sections' => $carouselSections->all(),
                ...$legacyData,
                'hero' => $hero,
            ];
        });

        return $this->storefrontJson($payload);
    }

    public function catalog(Request $request): JsonResponse
    {
        $locale = $this->resolveLocale($request);
        $countryCode = $this->geoLocation->resolveCountryCode($request);
        $page = max((int) $request->integer('page', 1), 1);
        $pageSize = min(max((int) $request->integer('page_size', 24), 1), 100);
        $filters = [
            'query' => $request->query('query'),
            'type' => $request->query('type'),
            'genre' => $request->query('genre'),
            // Menu items link to a collection, tag or badge as a catalog filter too.
            'collection' => $request->query('collection'),
            'tag' => $request->query('tag'),
            'badge' => $request->query('badge'),
            'access' => $request->query('access'),
            'year' => $request->query('year'),
            'country' => $request->query('country'),
            'min_rating' => $request->query('min_rating'),
            'sort' => $request->query('sort'),
            'page' => $page,
            'page_size' => $pageSize,
        ];
        $payload = $this->storefrontCache->remember('catalog', [
            'locale' => $locale,
            'country' => $countryCode ?: 'global',
            ...$filters,
        ], function () use ($locale, $countryCode, $filters, $page, $pageSize): array {
            $result = $this->contentSearch->searchCatalog($locale, $filters);

            return [
                'items' => collect($result['items'] ?? [])
                    ->filter(fn (Content $content) => $this->isCatalogVisible($content, $countryCode))
                    ->map(fn (Content $content) => $this->publicContentCardData($content, $locale))
                    ->values()
                    ->all(),
                'page' => $result['page'] ?? $page,
                'page_size' => $result['page_size'] ?? $pageSize,
                'total' => $result['total'] ?? 0,
                'filters' => $result['filters'] ?? [],
                // The collection / tag / badge filtered by, with its name for the filter chip.
                'taxonomy' => $this->activeTaxonomyFilter($filters, $locale),
                'search_engine' => $result['engine'] ?? 'database',
            ];
        });

        return $this->storefrontJson($payload);
    }

    private function activeTaxonomyFilter(array $filters, string $locale): ?array
    {
        foreach ([Taxonomy::TYPE_COLLECTION, Taxonomy::TYPE_TAG, Taxonomy::TYPE_BADGE] as $type) {
            $slug = trim((string) ($filters[$type] ?? ''));
            if ($slug === '') {
                continue;
            }

            $taxonomy = Taxonomy::query()->where('type', $type)->where('slug', $slug)->where('active', true)->first();
            $names = $taxonomy?->getTranslations('name') ?? [];

            return [
                'type' => $type,
                'slug' => $slug,
                'label' => ($names[$locale] ?? null) ?: ($names[Taxonomy::LOCALE_RO] ?? null) ?: collect($names)->filter()->first() ?: $slug,
            ];
        }

        return null;
    }

    public function show(Request $request, string $identifier): JsonResponse
    {
        $locale = $this->resolveLocale($request);
        $countryCode = $this->geoLocation->resolveCountryCode($request);
        $content = Content::query()
            ->published()
            ->with('taxonomies', 'offers', 'formats', 'rightsWindows', 'premiereEvents')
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

        if (! $this->playbackAccess->isContentCurrentlyAvailable($content)) {
            return response()->json([
                'code' => 'content_not_currently_available',
                'message' => 'This title is not currently available.',
            ], Response::HTTP_FORBIDDEN);
        }

        if (! $this->playbackAccess->hasConfiguredPlaybackSource($content)) {
            return response()->json([
                'code' => 'playback_source_missing',
                'message' => 'This title does not have an active playback source.',
            ], Response::HTTP_CONFLICT);
        }

        if (! $this->playbackAccess->hasAvailablePlaybackSource($content, $countryCode)) {
            return response()->json([
                'code' => 'territory_restricted',
                'message' => 'This title is not available in your territory.',
            ], Response::HTTP_FORBIDDEN);
        }

        $payload = $this->storefrontCache->remember('content-detail', [
            'locale' => $locale,
            'country' => $countryCode ?: 'global',
            'identifier' => $identifier,
            'content_id' => $content->getKey(),
            'updated_at' => $content->updated_at?->timestamp,
        ], fn (): array => $this->publicContentDetailData($content, $locale));

        return $this->storefrontJson($payload);
    }

    public function sharePreview(Request $request, string $identifier): \Illuminate\Http\Response
    {
        $locale = $this->resolveLocale($request);
        $countryCode = $this->geoLocation->resolveCountryCode($request);
        $content = Content::query()
            ->published()
            ->with('taxonomies', 'offers', 'formats', 'rightsWindows', 'premiereEvents')
            ->where(function ($builder) use ($identifier): void {
                $builder->where('slug', $identifier);

                if (ctype_digit($identifier)) {
                    $builder->orWhere('id', (int) $identifier);
                }
            })
            ->first();

        if ($content === null || ! $this->isCatalogVisible($content, $countryCode)) {
            return response('<!doctype html><html><head><title>filmoteca.md</title></head><body>Not found</body></html>', Response::HTTP_NOT_FOUND)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        }

        $frontendBaseUrl = rtrim((string) config('services.frontend.client_url', 'https://filmoteca.md'), '/');
        $data = $this->publicContentDetailData($content, $locale);
        $title = (string) (data_get($data, 'meta_title') ?: data_get($data, 'title') ?: $content->original_title);
        $shareTitle = Str::contains($title, 'filmoteca.md') ? $title : "{$title} | filmoteca.md";
        $shareUrl = $this->absolutePublicUrl((string) (data_get($data, 'canonical_url') ?: "/movie/{$content->slug}"), $frontendBaseUrl);
        $imageUrl = $this->absolutePublicUrl(
            (string) (data_get($data, 'hero_desktop_url') ?: data_get($data, 'backdrop_url') ?: data_get($data, 'poster_url') ?: ''),
            $frontendBaseUrl,
        );
        $description = $this->shareDescription($content, $data, $locale);

        $html = '<!doctype html><html lang="'.e($locale).'"><head>'
            .'<meta charset="UTF-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            .'<title>'.e($shareTitle).'</title>'
            .'<meta name="description" content="'.e($description).'">'
            .'<meta property="og:site_name" content="filmoteca.md">'
            .'<meta property="og:title" content="'.e($shareTitle).'">'
            .'<meta property="og:description" content="'.e($description).'">'
            .'<meta property="og:image" content="'.e($imageUrl).'">'
            .'<meta property="og:url" content="'.e($shareUrl).'">'
            .'<meta property="og:type" content="video.movie">'
            .'<meta name="twitter:card" content="summary_large_image">'
            .'<meta name="twitter:title" content="'.e($shareTitle).'">'
            .'<meta name="twitter:description" content="'.e($description).'">'
            .'<meta name="twitter:image" content="'.e($imageUrl).'">'
            .'<link rel="canonical" href="'.e($shareUrl).'">'
            .'<meta http-equiv="refresh" content="0;url='.e($shareUrl).'">'
            .'</head><body><a href="'.e($shareUrl).'">'.e($shareTitle).'</a></body></html>';

        return response($html)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'public, max-age=600');
    }

    public function premiere(Request $request, string $identifier): JsonResponse
    {
        $locale = $this->resolveLocale($request);
        $countryCode = $this->geoLocation->resolveCountryCode($request);
        $content = Content::query()
            ->published()
            ->with('taxonomies', 'offers', 'formats', 'rightsWindows', 'premiereEvents')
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

        if (! $this->isCatalogVisible($content, $countryCode)) {
            return response()->json([
                'message' => 'This title is not available in your territory.',
            ], Response::HTTP_FORBIDDEN);
        }

        $nextPremiere = $this->playbackAccess->nextPublicPremiere($content);

        $payload = $this->storefrontCache->remember('premiere', [
            'locale' => $locale,
            'country' => $countryCode ?: 'global',
            'identifier' => $identifier,
            'content_id' => $content->getKey(),
            'updated_at' => $content->updated_at?->timestamp,
        ], function () use ($content, $locale, $nextPremiere): array {
            return [
                'content' => $this->publicContentCardData($content, $locale),
                'premiere_event' => $nextPremiere ? [
                    'id' => $nextPremiere->id,
                    'title' => $nextPremiere->title,
                    'starts_at' => $nextPremiere->starts_at?->toIso8601String(),
                    'ends_at' => $nextPremiere->ends_at?->toIso8601String(),
                    'is_live' => $nextPremiere->starts_at !== null && $nextPremiere->starts_at->isPast(),
                ] : null,
                'watch_party' => [
                    'is_locked' => $nextPremiere !== null,
                    'entry_path' => '/watch/'.$content->slug,
                ],
            ];
        });

        return $this->storefrontJson($payload);
    }

    protected function resolveLocale(Request $request): string
    {
        $locale = (string) $request->query('locale', Content::supportedLocales()[0]);

        return in_array($locale, Content::supportedLocales(), true)
            ? $locale
            : Content::supportedLocales()[0];
    }

    protected function publicContentCardData(Content $content, string $locale = 'ro'): array
    {
        $key = $content->getKey().':'.$locale;

        return $this->contentCardCache[$key]
            ??= parent::publicContentCardData($content, $locale);
    }

    protected function legacyHomeData(string $locale, ?string $countryCode = null): array
    {
        $allContent = $this->homePageService->publishedContentForHome();
        $hero = $allContent->take(24)->first(fn (Content $content) => $this->isCatalogVisible($content, $countryCode));
        $allPublished = $allContent
            ->take(40)
            ->filter(fn (Content $content) => $this->isCatalogVisible($content, $countryCode))
            ->take(24)
            ->values();

        return [
            'hero' => $hero ? $this->publicContentCardData($hero, $locale) : null,
            // Kept empty for app versions that still read it; there is no "promoted" flag any more.
            'featured' => [],
            'free_to_watch' => $allContent
                ->filter(
                    fn (Content $content): bool => (bool) $content->is_free
                        || $content->offers->contains(fn (Offer $offer): bool => $offer->offer_type === Offer::TYPE_FREE && ! $offer->is_hidden_by_plan),
                )
                ->take(16)
                ->filter(fn (Content $content) => $this->isCatalogVisible($content, $countryCode))
                ->take(8)
                ->map(fn (Content $content) => $this->publicContentCardData($content, $locale))
                ->values(),
            'latest' => $allContent
                ->take(16)
                ->filter(fn (Content $content) => $this->isCatalogVisible($content, $countryCode))
                ->take(8)
                ->map(fn (Content $content) => $this->publicContentCardData($content, $locale))
                ->values(),
            'movies' => $allPublished
                ->where('type', '!=', Content::TYPE_SERIES)
                ->map(fn (Content $content) => $this->publicContentCardData($content, $locale))
                ->values(),
            'series' => $allPublished
                ->where('type', Content::TYPE_SERIES)
                ->map(fn (Content $content) => $this->publicContentCardData($content, $locale))
                ->values(),
        ];
    }

    protected function isCatalogVisible(Content $content, ?string $countryCode): bool
    {
        if (! $this->playbackAccess->isContentCurrentlyAvailable($content)) {
            return false;
        }

        return $this->playbackAccess->hasAvailablePlaybackSource($content, $countryCode);
    }

    protected function absolutePublicUrl(string $url, string $frontendBaseUrl): string
    {
        if ($url === '') {
            return '';
        }

        if (preg_match('/^https?:\/\//i', $url) === 1) {
            return $url;
        }

        return rtrim($frontendBaseUrl, '/').'/'.ltrim($url, '/');
    }

    protected function shareDescription(Content $content, array $data, string $locale): string
    {
        $description = (string) (data_get($data, 'meta_description')
            ?: data_get($data, 'short_description')
            ?: data_get($data, 'description')
            ?: '');
        $description = trim(preg_replace('/\s+/', ' ', strip_tags($description)) ?: '');
        $details = collect([
            data_get($data, 'release_year'),
            Content::typeLabel($content->type, $locale),
            collect(data_get($data, 'genres', []))->take(2)->implode(', '),
        ])->filter()->implode(' · ');
        $suffix = $details !== '' ? " {$details}." : '';
        $text = "{$description}{$suffix} Vezi {$content->original_title} online pe filmoteca.md.";

        return Str::limit(trim($text), 220);
    }

    protected function publicHeroSlideData(array $slide, string $locale): array
    {
        /** @var Content $content */
        $content = $slide['content'];

        return [
            'id' => (string) data_get($slide, 'id'),
            'content_id' => (string) $content->id,
            'desktop_image_url' => data_get($slide, 'desktop_image_url') ?: ($content->hero_desktop_url ?: $content->backdrop_url),
            'mobile_image_url' => data_get($slide, 'mobile_image_url') ?: ($content->hero_mobile_url ?: $content->poster_url),
            'eyebrow' => data_get($slide, "eyebrow.{$locale}")
                ?: data_get($slide, 'eyebrow.ro'),
            'title' => data_get($slide, "title.{$locale}")
                ?: data_get($slide, 'title.ro')
                ?: ($content->getTranslation('title', $locale, false)
                    ?? $content->getTranslation('title', $content->default_locale ?: 'ro', false)
                    ?? $content->original_title),
            'description' => data_get($slide, "description.{$locale}")
                ?: data_get($slide, 'description.ro')
                ?: ($content->getTranslation('short_description', $locale, false)
                    ?? $content->getTranslation('short_description', $content->default_locale ?: 'ro', false)),
            'primary_cta_label' => data_get($slide, "primary_cta_label.{$locale}")
                ?: data_get($slide, 'primary_cta_label.ro')
                ?: 'More info',
            'secondary_cta_label' => data_get($slide, "secondary_cta_label.{$locale}")
                ?: data_get($slide, 'secondary_cta_label.ro'),
            'content' => $this->publicContentCardData($content, $locale),
        ];
    }

    protected function storefrontJson(array $payload): JsonResponse
    {
        return response()->json($payload)
            ->header('Cache-Control', 'public, s-maxage=60, stale-while-revalidate=300')
            ->header('Vary', 'CF-IPCountry, X-Country-Code')
            ->header('X-Storefront-Cache-Version', (string) $this->storefrontCache->version());
    }
}
