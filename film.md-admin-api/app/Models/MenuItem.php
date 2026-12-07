<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

#[Fillable([
    'menu_id',
    'parent_id',
    'title',
    'type',
    'cms_page_id',
    'content_id',
    'taxonomy_id',
    'content_type',
    'url',
    'target',
    'active',
    'nestable',
    'sort_order',
    'depth',
])]
class MenuItem extends Model
{
    use HasTranslations;

    public const MAX_DEPTH = 3;

    public const TYPE_PAGE = 'page';

    public const TYPE_CONTENT = 'content';

    public const TYPE_CONTENT_TYPE = 'content_type';

    public const TYPE_TAXONOMY = 'taxonomy';

    /** Legacy: older rows only. The admin can no longer create or save custom-URL items. */
    public const TYPE_CUSTOM = 'custom';

    /** Legacy own titles (older rows); new items take their label from what they link to. */
    public array $translatable = ['title'];

    /** The kinds of targets an item can be saved with. */
    public static function types(): array
    {
        return [
            self::TYPE_PAGE => 'Pagină',
            self::TYPE_CONTENT => 'Film / serial',
            self::TYPE_CONTENT_TYPE => 'Tip de conținut',
            self::TYPE_TAXONOMY => 'Taxonomie (gen, colecție, tag, badge)',
        ];
    }

    /** Taxonomy types a menu item can link to; each is a catalog filter on the storefront. */
    public static function linkableTaxonomyTypes(): array
    {
        return [
            Taxonomy::TYPE_GENRE,
            Taxonomy::TYPE_COLLECTION,
            Taxonomy::TYPE_TAG,
            Taxonomy::TYPE_BADGE,
        ];
    }

    /** Plural catalog labels for a content-type item ("Filme", "Seriale"), per locale. */
    public static function contentTypeLabels(): array
    {
        return [
            Content::TYPE_MOVIE => ['ro' => 'Filme', 'ru' => 'Фильмы', 'en' => 'Movies'],
            Content::TYPE_DOCUMENTARY => ['ro' => 'Documentare', 'ru' => 'Документальные', 'en' => 'Documentaries'],
            Content::TYPE_SHORT => ['ro' => 'Scurtmetraje', 'ru' => 'Короткометражные', 'en' => 'Shorts'],
            Content::TYPE_ANIMATION => ['ro' => 'Animații', 'ru' => 'Анимация', 'en' => 'Animation'],
            Content::TYPE_SERIES => ['ro' => 'Seriale', 'ru' => 'Сериалы', 'en' => 'Series'],
        ];
    }

    public function menu(): BelongsTo
    {
        return $this->belongsTo(Menu::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(MenuItem::class, 'parent_id')->orderBy('sort_order')->orderBy('id');
    }

    public function page(): BelongsTo
    {
        return $this->belongsTo(CmsPage::class, 'cms_page_id');
    }

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class);
    }

    public function taxonomy(): BelongsTo
    {
        return $this->belongsTo(Taxonomy::class);
    }

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'nestable' => 'boolean',
            'sort_order' => 'integer',
            'depth' => 'integer',
        ];
    }
}
