<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\CmsPage;
use App\Models\Content;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Taxonomy;
use App\Services\StorefrontCacheService;
use App\Support\ExtraLocales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class MenuController extends ApiController
{
    private const TAXONOMY_TYPE_LABELS = [
        Taxonomy::TYPE_GENRE => 'Gen',
        Taxonomy::TYPE_COLLECTION => 'Colecție',
        Taxonomy::TYPE_TAG => 'Tag',
        Taxonomy::TYPE_BADGE => 'Badge',
    ];

    public function __construct(
        protected StorefrontCacheService $storefrontCache,
    ) {}

    public function index(): JsonResponse
    {
        $locale = $this->adminLocale();
        $menus = Menu::query()
            ->withCount('items')
            ->orderBy('location')
            ->orderBy('slug')
            ->get();

        return response()->json([
            'items' => $menus->map(fn (Menu $menu) => $this->menuData($menu, $locale))->values(),
            'options' => $this->optionsData(),
        ]);
    }

    public function options(): JsonResponse
    {
        return response()->json(['options' => $this->optionsData()]);
    }

    public function show(Menu $menu): JsonResponse
    {
        $locale = $this->adminLocale();
        $menu->load(['items.page', 'items.content', 'items.taxonomy']);

        return response()->json([
            'menu' => $this->menuData($menu, $locale, true),
            'items' => $menu->items->map(fn ($item) => MenuItemController::itemData($item, $locale))->values(),
            'options' => $this->optionsData(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $menu = Menu::query()->create($this->validatedPayload($request));
        $this->ensureSingleActiveMenu($menu);
        $this->storefrontCache->clear();

        return response()->json([
            'menu' => $this->menuData($menu->fresh(), $this->adminLocale(), true),
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, Menu $menu): JsonResponse
    {
        $payload = $this->validatedPayload($request, $menu);
        $menu->fill($payload);
        $menu->replaceTranslatableFields($payload);
        $menu->save();
        $this->ensureSingleActiveMenu($menu);
        $this->storefrontCache->clear();

        return response()->json([
            'menu' => $this->menuData($menu->fresh(), $this->adminLocale(), true),
        ]);
    }

    public function destroy(Menu $menu): JsonResponse
    {
        $menu->delete();
        $this->storefrontCache->clear();

        return response()->json([], Response::HTTP_NO_CONTENT);
    }

    private function validatedPayload(Request $request, ?Menu $menu = null): array
    {
        $request->validate([
            'name' => ['required', 'array'],
            'name.ro' => ['nullable', 'string', 'max:255'],
            'name.ru' => ['nullable', 'string', 'max:255'],
            'name.en' => ['nullable', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', Rule::unique('menus', 'slug')->ignore($menu?->id)],
            'location' => ['required', Rule::in(array_keys(Menu::locations()))],
            'description' => ['nullable', 'array'],
            'active' => ['boolean'],
            ...ExtraLocales::listRules(),
            ...ExtraLocales::textRules(ExtraLocales::normalize($request->input('extra_locales')), ['name' => 255, 'description' => 1000]),
        ], ExtraLocales::messages());
        $extra = ExtraLocales::normalize($request->input('extra_locales'));

        $name = ExtraLocales::localized($request->input('name', []), $extra);
        if (collect($name)->filter()->isEmpty()) {
            abort(response()->json([
                'message' => 'Numele meniului este obligatoriu.',
                'errors' => ['name' => ['Numele meniului este obligatoriu.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        $slug = trim((string) $request->input('slug'));
        if ($slug === '') {
            $slug = Str::slug($name[Taxonomy::LOCALE_RO] ?: $name[Taxonomy::LOCALE_EN] ?: collect($name)->filter()->first() ?: 'menu');
        }

        return [
            'name' => $name,
            'slug' => $slug,
            'location' => $request->input('location'),
            'description' => ExtraLocales::localized($request->input('description', []), $extra),
            'active' => (bool) $request->boolean('active', true),
            'extra_locales' => $extra,
        ];
    }

    private function menuData(Menu $menu, string $locale, bool $full = false): array
    {
        $data = [
            'id' => $menu->id,
            'name' => $this->translated($menu, 'name', $locale),
            'slug' => $menu->slug,
            'location' => $menu->location,
            'location_label' => Menu::locations()[$menu->location] ?? ucfirst($menu->location),
            'description' => $this->translated($menu, 'description', $locale),
            'active' => $menu->active,
            'items_count' => $menu->items_count ?? $menu->items()->count(),
            'updated_at' => $menu->updated_at?->toIso8601String(),
        ];

        if ($full) {
            $data += [
                'name_translations' => $menu->getTranslations('name'),
                'description_translations' => $menu->getTranslations('description'),
                'extra_locales' => $menu->extraLocales(),
            ];
        }

        return $data;
    }

    private function ensureSingleActiveMenu(Menu $menu): void
    {
        if (! $menu->active || $menu->location !== Menu::LOCATION_HEADER) {
            return;
        }

        Menu::query()
            ->whereKeyNot($menu->id)
            ->where('location', $menu->location)
            ->where('active', true)
            ->update(['active' => false]);
    }

    private function optionsData(): array
    {
        return [
            'locales' => collect(Taxonomy::supportedLocales())
                ->map(fn (string $locale) => ['value' => $locale, 'label' => strtoupper($locale)])
                ->values(),
            'extra_locale_options' => ExtraLocales::optionList(),
            'max_extra_locales' => ExtraLocales::max(),
            'locations' => collect(Menu::locations())
                ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
                ->values(),
            'pages' => CmsPage::query()
                ->orderBy('id')
                ->get()
                ->map(fn (CmsPage $page) => [
                    'id' => $page->id,
                    'title' => $page->getTranslation('title', $this->adminLocale(), false)
                        ?: $page->getTranslation('title', Taxonomy::LOCALE_RO, false)
                        ?: collect($page->getTranslations('title'))->filter()->first(),
                    'slug' => $page->getTranslation('slug', $this->adminLocale(), false)
                        ?: $page->getTranslation('slug', Taxonomy::LOCALE_RO, false),
                    'status' => $page->status,
                ])
                ->values(),
            'item_types' => collect(MenuItem::types())
                ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
                ->values(),
            'content_types' => collect(MenuItem::contentTypeLabels())
                ->map(fn (array $labels, string $value) => [
                    'value' => $value,
                    'label' => $labels[$this->adminLocale()] ?? $labels[Taxonomy::LOCALE_RO],
                ])
                ->values(),
            'taxonomies' => Taxonomy::query()
                ->whereIn('type', MenuItem::linkableTaxonomyTypes())
                ->orderBy('type')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn (Taxonomy $taxonomy) => [
                    'id' => $taxonomy->id,
                    'type' => $taxonomy->type,
                    'type_label' => self::TAXONOMY_TYPE_LABELS[$taxonomy->type] ?? ucfirst($taxonomy->type),
                    'name' => $taxonomy->getTranslation('name', $this->adminLocale(), false)
                        ?: $taxonomy->getTranslation('name', Taxonomy::LOCALE_RO, false)
                        ?: collect($taxonomy->getTranslations('name'))->filter()->first()
                        ?: $taxonomy->slug,
                    'slug' => $taxonomy->slug,
                    'active' => $taxonomy->active,
                ])
                ->values(),
            'contents' => Content::query()
                ->orderBy('original_title')
                ->get(['id', 'slug', 'title', 'original_title', 'status'])
                ->map(fn (Content $content) => [
                    'id' => $content->id,
                    'title' => $content->getTranslation('title', $this->adminLocale(), false)
                        ?: $content->getTranslation('title', Taxonomy::LOCALE_RO, false)
                        ?: $content->original_title,
                    'slug' => $content->slug,
                    'status' => $content->status,
                ])
                ->values(),
        ];
    }

    private function translated(Menu $menu, string $field, string $locale): string
    {
        return $menu->getTranslation($field, $locale, false)
            ?: $menu->getTranslation($field, Taxonomy::LOCALE_RO, false)
            ?: collect($menu->getTranslations($field))->filter()->first()
            ?: '';
    }

    private function adminLocale(): string
    {
        return request()->user()?->preferred_locale ?? Taxonomy::LOCALE_RO;
    }
}
