<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

#[Fillable([
    'type',
    'slug',
    'movie_id',
    'default_locale',
    'extra_locales',
    'status',
    'original_title',
    'title',
    'tagline',
    'short_description',
    'description',
    'editor_notes',
    'meta_title',
    'meta_description',
    'release_year',
    'country_code',
    'country_codes',
    'imdb_rating',
    'imdb_id',
    'imdb_rating_synced_at',
    'platform_rating',
    'runtime_minutes',
    'age_rating',
    'poster_url',
    'backdrop_url',
    'hero_desktop_url',
    'hero_mobile_url',
    'trailer_url',
    'preview_images',
    'cast_members',
    'crew_members',
    'videos',
    'seasons',
    'subtitle_locales',
    'available_qualities',
    'is_free',
    'price_amount',
    'currency',
    'rental_days',
    'sort_order',
    'canonical_url',
    'published_at',
    'meta',
])]
class Content extends Model
{
    use HasTranslations;

    public const TYPE_MOVIE = 'movie';

    public const TYPE_DOCUMENTARY = 'documentary';

    public const TYPE_SHORT = 'short';

    public const TYPE_ANIMATION = 'animation';

    public const TYPE_SERIES = 'series';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_READY = 'ready';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    public const DEFAULT_CURRENCY = 'MDL';

    public array $translatable = [
        'title',
        'tagline',
        'short_description',
        'description',
        'editor_notes',
        'meta_title',
        'meta_description',
    ];

    public function taxonomies(): BelongsToMany
    {
        return $this->belongsToMany(Taxonomy::class, 'content_taxonomy')->withTimestamps();
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class)->orderBy('sort_order')->orderBy('price_amount');
    }

    /** Plans whose prices this title sells at. While any of them has a live offer, manual offers are hidden. */
    public function pricePlans(): BelongsToMany
    {
        return $this->belongsToMany(PricePlan::class, 'content_price_plan')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderByPivot('sort_order')
            ->orderBy('price_plans.sort_order')
            ->orderBy('price_plans.id');
    }

    public function formats(): HasMany
    {
        return $this->hasMany(ContentFormat::class)->orderBy('sort_order')->orderByDesc('is_default');
    }

    public function rightsWindows(): HasMany
    {
        return $this->hasMany(ContentRightsWindow::class)->orderBy('country_code')->orderBy('starts_at');
    }

    public function subtitleTracks(): HasMany
    {
        return $this->hasMany(SubtitleTrack::class)->orderBy('sort_order');
    }

    public function creators(): BelongsToMany
    {
        return $this->belongsToMany(ContentCreator::class, 'content_creator_assignments')
            ->withPivot(['role', 'is_primary'])
            ->withTimestamps();
    }

    public function premiereEvents(): HasMany
    {
        return $this->hasMany(PremiereEvent::class)->orderBy('starts_at');
    }

    public function playbackSessions(): HasMany
    {
        return $this->hasMany(PlaybackSession::class);
    }

    public function monthlyCosts(): HasMany
    {
        return $this->hasMany(VideoMonthlyCost::class);
    }

    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_content_accesses')
            ->withPivot(['can_view', 'can_view_stats', 'meta'])
            ->withTimestamps();
    }

    public function entitlements(): HasMany
    {
        return $this->hasMany(ContentEntitlement::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ContentReview::class)->latest();
    }

    public function syncTaxonomyIds(array $taxonomyIds): void
    {
        $this->taxonomies()->sync(array_values(array_unique(array_map('intval', $taxonomyIds))));
        $this->unsetRelation('taxonomies');
    }

    public static function supportedLocales(): array
    {
        return Taxonomy::supportedLocales();
    }

    /**
     * Texts a title can have in an extra language (beyond ro/ru/en).
     */
    public const EXTRA_LOCALE_FIELDS = ['title', 'tagline', 'short_description', 'description'];

    /**
     * Extra languages an editor can add to a title: ISO code => native name.
     *
     * @return array<string, string>
     */
    public static function extraLocaleOptions(): array
    {
        return collect(config('content_locales.extra', []))
            ->except(self::supportedLocales())
            ->all();
    }

    public static function maxExtraLocales(): int
    {
        return (int) config('content_locales.max_extra_locales', 10);
    }

    /**
     * The extra languages this title has, in the order the editor added them.
     *
     * @return list<string>
     */
    public function extraLocales(): array
    {
        $options = self::extraLocaleOptions();

        return collect($this->extra_locales ?? [])
            ->map(fn (mixed $locale): string => strtolower(trim((string) $locale)))
            ->filter(fn (string $locale): bool => array_key_exists($locale, $options))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Writes the translatable fields as given, dropping languages the payload no longer has
     * (a plain fill() only merges keys, so a removed extra language would stay behind).
     */
    public function replaceTranslatableFields(array $payload): void
    {
        foreach ($this->translatable as $field) {
            if (array_key_exists($field, $payload) && is_array($payload[$field])) {
                $this->replaceTranslations($field, $payload[$field]);
            }
        }
    }

    public static function availableTypes(): array
    {
        return [
            self::TYPE_MOVIE,
            self::TYPE_DOCUMENTARY,
            self::TYPE_SHORT,
            self::TYPE_ANIMATION,
            self::TYPE_SERIES,
        ];
    }

    public static function typeLabels(string $locale = 'en'): array
    {
        return collect(self::typeTranslations())
            ->map(fn (array $labels): string => $labels[$locale] ?? $labels['en'] ?? array_values($labels)[0] ?? '')
            ->all();
    }

    public static function typeTranslations(): array
    {
        return [
            self::TYPE_MOVIE => ['ro' => 'Film', 'ru' => 'Фильм', 'en' => 'Movie'],
            self::TYPE_DOCUMENTARY => ['ro' => 'Documentar', 'ru' => 'Документальный', 'en' => 'Documentary'],
            self::TYPE_SHORT => ['ro' => 'Scurtmetraj', 'ru' => 'Короткометражный', 'en' => 'Short'],
            self::TYPE_ANIMATION => ['ro' => 'Animație', 'ru' => 'Анимация', 'en' => 'Animation'],
            self::TYPE_SERIES => ['ro' => 'Serial', 'ru' => 'Сериал', 'en' => 'Series'],
        ];
    }

    public static function typeLabel(?string $type, string $locale = 'ro'): string
    {
        if ($type === null || $type === '') {
            return '';
        }

        $translations = self::typeTranslations()[$type] ?? null;

        return $translations[$locale] ?? $translations['ro'] ?? $translations['en'] ?? ucfirst($type);
    }

    public static function availableStatuses(): array
    {
        return [
            self::STATUS_DRAFT,
            self::STATUS_READY,
            self::STATUS_PUBLISHED,
            self::STATUS_ARCHIVED,
        ];
    }

    public static function statusLabels(): array
    {
        return [
            self::STATUS_DRAFT => 'Draft',
            self::STATUS_READY => 'Ready',
            self::STATUS_PUBLISHED => 'Published',
            self::STATUS_ARCHIVED => 'Archived',
        ];
    }

    public static function availableAgeRatings(): array
    {
        return ['AG', 'A.P.-12', 'N-15', 'I.M.-18', 'I.M.-18-XXX', 'I.C.'];
    }

    public static function ageRatingLabels(): array
    {
        return [
            'AG' => 'Audiență Generală - AG',
            'A.P.-12' => 'A.P. - 12',
            'N-15' => 'N - 15',
            'I.M.-18' => 'I.M. - 18',
            'I.M.-18-XXX' => 'I.M. - 18-XXX',
            'I.C.' => 'I.C. - Interdicție de comunicare',
        ];
    }

    public static function availableQualities(): array
    {
        return ['SD', 'HD', 'Full HD', '4K'];
    }

    public static function videoTypeLabels(): array
    {
        return [
            'trailer' => 'Trailer',
            'teaser' => 'Teaser',
            'clip' => 'Clip',
            'extra' => 'Extra',
            'behind_scenes' => 'Behind the Scenes',
            'interview' => 'Interview',
        ];
    }

    public static function castCreditTypeTranslations(): array
    {
        return [
            'lead_actor' => ['ro' => 'Actor principal', 'ru' => 'Главная роль', 'en' => 'Lead actor'],
            'supporting_actor' => ['ro' => 'Actor secundar', 'ru' => 'Второстепенная роль', 'en' => 'Supporting actor'],
            'voice_actor' => ['ro' => 'Voce', 'ru' => 'Озвучка', 'en' => 'Voice actor'],
            'guest_star' => ['ro' => 'Invitat special', 'ru' => 'Специальное участие', 'en' => 'Guest star'],
            'cameo' => ['ro' => 'Cameo', 'ru' => 'Камео', 'en' => 'Cameo'],
        ];
    }

    public static function crewCreditTypeTranslations(): array
    {
        return [
            'director' => ['ro' => 'Regizor', 'ru' => 'Режиссёр', 'en' => 'Director'],
            'screenwriter' => ['ro' => 'Scenarist', 'ru' => 'Сценарист', 'en' => 'Screenwriter'],
            'producer' => ['ro' => 'Producător', 'ru' => 'Продюсер', 'en' => 'Producer'],
            'creator' => ['ro' => 'Creator', 'ru' => 'Создатель', 'en' => 'Creator'],
            'showrunner' => ['ro' => 'Showrunner', 'ru' => 'Шоураннер', 'en' => 'Showrunner'],
            'cinematographer' => ['ro' => 'Imagine', 'ru' => 'Оператор', 'en' => 'Cinematographer'],
            'composer' => ['ro' => 'Compozitor', 'ru' => 'Композитор', 'en' => 'Composer'],
            'editor' => ['ro' => 'Montaj', 'ru' => 'Монтаж', 'en' => 'Editor'],
        ];
    }

    public static function localizedOptionLabel(array $translations, ?string $value, string $locale, string $fallbackLocale = 'ro'): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $localizedOptions = $translations[$value] ?? null;
        if (! is_array($localizedOptions)) {
            return $value;
        }

        return $localizedOptions[$locale]
            ?? $localizedOptions[$fallbackLocale]
            ?? reset($localizedOptions)
            ?: $value;
    }

    public static function countryOptions(string $locale = 'en'): array
    {
        $codes = preg_split('/\s+/', trim('
            AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ
            CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR
            GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO
            JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR
            MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO
            RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV
            TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW
        '));

        return collect($codes)
            ->filter()
            ->mapWithKeys(function (string $code) use ($locale): array {
                $label = class_exists(\Locale::class) ? \Locale::getDisplayRegion('und_'.$code, $locale) : null;

                return [$code => $label !== null && $label !== '' ? $label : self::countryFallbackLabel($code, $locale)];
            })
            ->sort()
            ->all();
    }

    protected static function countryFallbackLabel(string $code, string $locale): string
    {
        $labels = [
            'MD' => ['ro' => 'Moldova', 'ru' => 'Молдова', 'en' => 'Moldova'],
            'RO' => ['ro' => 'România', 'ru' => 'Румыния', 'en' => 'Romania'],
            'ES' => ['ro' => 'Spania', 'ru' => 'Испания', 'en' => 'Spain'],
        ];

        return $labels[$code][$locale]
            ?? $labels[$code]['en']
            ?? $code;
    }

    public static function recalculateTaxonomyCounts(): void
    {
        Taxonomy::query()
            ->withCount('contents')
            ->get()
            ->each(function (Taxonomy $taxonomy): void {
                $taxonomy->forceFill([
                    'content_count' => (int) ($taxonomy->contents_count ?? 0),
                ])->save();
            });
    }

    /** True when at least one episode of a series has playable video attached. */
    public function hasSeriesEpisodePlayback(): bool
    {
        if ($this->type !== self::TYPE_SERIES) {
            return false;
        }

        foreach ($this->seasons ?? [] as $season) {
            foreach ((array) data_get($season, 'episodes', []) as $episode) {
                $libraryId = trim((string) data_get($episode, 'bunny_library_id', ''));
                $videoId = trim((string) data_get($episode, 'bunny_video_id', ''));
                $videoUrl = trim((string) data_get($episode, 'video_url', ''));

                if (($libraryId !== '' && $videoId !== '') || $videoUrl !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    public function scopePublished($query)
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    protected function casts(): array
    {
        return [
            'release_year' => 'integer',
            'country_codes' => 'array',
            'imdb_rating' => 'float',
            'imdb_rating_synced_at' => 'datetime',
            'platform_rating' => 'float',
            'runtime_minutes' => 'integer',
            'preview_images' => 'array',
            'cast_members' => 'array',
            'crew_members' => 'array',
            'videos' => 'array',
            'seasons' => 'array',
            'subtitle_locales' => 'array',
            'extra_locales' => 'array',
            'available_qualities' => 'array',
            'is_free' => 'boolean',
            'price_amount' => 'float',
            'rental_days' => 'integer',
            'sort_order' => 'integer',
            'published_at' => 'datetime',
            'meta' => 'array',
        ];
    }
}
