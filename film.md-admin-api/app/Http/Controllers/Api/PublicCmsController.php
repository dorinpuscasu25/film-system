<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Admin\MenuItemController;
use App\Models\CmsPage;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Taxonomy;
use App\Services\CmsPricePlans;
use App\Services\RichTextSanitizer;
use App\Services\StorefrontCacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PublicCmsController extends ApiController
{
    public function __construct(
        protected StorefrontCacheService $storefrontCache,
    ) {}

    public function page(Request $request, string $slug): JsonResponse
    {
        $locale = $this->resolveLocale($request);
        $page = CmsPage::query()
            ->published()
            ->get()
            ->first(fn (CmsPage $page) => in_array($slug, $page->getTranslations('slug'), true));

        if (! $page) {
            return response()->json(['message' => 'Pagina nu a fost găsită.'], Response::HTTP_NOT_FOUND);
        }

        $payload = $this->storefrontCache->remember('cms-page', [
            'locale' => $locale,
            'slug' => $slug,
            'page_id' => $page->getKey(),
            'updated_at' => $page->updated_at?->timestamp,
        ], fn (): array => [
            'id' => $page->id,
            'title' => $this->translated($page, 'title', $locale),
            'slug' => $this->translated($page, 'slug', $locale),
            'excerpt' => $this->translated($page, 'excerpt', $locale),
            // Sanitized on output too, so pages saved before sanitization existed are safe.
            'content' => app(RichTextSanitizer::class)->sanitize($this->translated($page, 'content', $locale)),
            'meta_title' => $this->translated($page, 'meta_title', $locale),
            'meta_description' => $this->translated($page, 'meta_description', $locale),
            'meta_keywords' => $this->translated($page, 'meta_keywords', $locale),
            'canonical_url' => $page->canonical_url,
            'updated_at' => $page->updated_at?->toIso8601String(),
        ]);

        // Resolve after the page cache so plan creation, edits and deletion are
        // reflected without resaving the CMS page or waiting for its cache TTL.
        $pricing = app(CmsPricePlans::class);
        if ($pricing->contains($payload['content'])) {
            $payload['content'] = $pricing->render($payload['content'], $locale);

            return $this->storefrontJson($payload)->header('Cache-Control', 'private, no-store');
        }

        return $this->storefrontJson($payload);
    }

    public function menu(Request $request, string $location): JsonResponse
    {
        $locale = $this->resolveLocale($request);
        $payload = $this->storefrontCache->remember('cms-menu', [
            'locale' => $locale,
            'location' => $location,
        ], function () use ($locale, $location): array {
            $menus = Menu::query()
                ->with(['items.page', 'items.content', 'items.taxonomy'])
                ->where('location', $location)
                ->where('active', true)
                ->orderBy('id')
                ->get();
            if ($location !== Menu::LOCATION_FOOTER) {
                $menus = $menus->take(1);
            }

            if ($menus->isEmpty()) {
                return ['menu' => null, 'menus' => [], 'items' => []];
            }

            $items = $menus
                ->flatMap(fn (Menu $menu) => $this->publicItems($menu, $locale))
                ->values();
            $menuData = $menus
                ->map(fn (Menu $menu) => $this->menuData($menu, $locale))
                ->values();

            $menu = $menus->first();

            return [
                'menu' => $menu ? $this->menuData($menu, $locale) : null,
                'menus' => $menuData->all(),
                'items' => $items->all(),
            ];
        });

        return $this->storefrontJson($payload);
    }

    private function publicItems(Menu $menu, string $locale)
    {
        return $menu->items
            ->filter(fn (MenuItem $item) => MenuItemController::isPubliclyVisible($item))
            ->filter(function (MenuItem $item) use ($menu): bool {
                $parentId = $item->parent_id;

                while ($parentId !== null) {
                    $parent = $menu->items->firstWhere('id', $parentId);
                    if (! $parent || ! MenuItemController::isPubliclyVisible($parent)) {
                        return false;
                    }
                    $parentId = $parent->parent_id;
                }

                return true;
            })
            ->map(fn (MenuItem $item) => MenuItemController::itemData($item, $locale));
    }

    private function menuData(Menu $menu, string $locale): array
    {
        return [
            'id' => $menu->id,
            'name' => $menu->getTranslation('name', $locale, false)
                ?: $menu->getTranslation('name', Taxonomy::LOCALE_RO, false),
            'slug' => $menu->slug,
            'location' => $menu->location,
        ];
    }

    private function translated(CmsPage $page, string $field, string $locale): string
    {
        return $page->getTranslation($field, $locale, false)
            ?: $page->getTranslation($field, Taxonomy::LOCALE_RO, false)
            ?: collect($page->getTranslations($field))->filter()->first()
            ?: '';
    }

    private function resolveLocale(Request $request): string
    {
        $locale = (string) $request->query('locale', Taxonomy::LOCALE_RO);

        return in_array($locale, Taxonomy::supportedLocales(), true) ? $locale : Taxonomy::LOCALE_RO;
    }

    private function storefrontJson(array $payload): JsonResponse
    {
        return response()->json($payload)
            ->header('Cache-Control', 'private, max-age=60, stale-while-revalidate=300')
            ->header('X-Storefront-Cache-Version', (string) $this->storefrontCache->version());
    }
}
