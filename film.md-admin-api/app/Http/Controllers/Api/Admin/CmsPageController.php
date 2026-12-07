<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\CmsPage;
use App\Models\PlatformSetting;
use App\Models\Taxonomy;
use App\Services\AuditLogService;
use App\Services\RichTextSanitizer;
use App\Services\StorefrontCacheService;
use App\Support\ExtraLocales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class CmsPageController extends ApiController
{
    public function __construct(
        protected StorefrontCacheService $storefrontCache,
    ) {}

    public function index(): JsonResponse
    {
        $locale = $this->adminLocale();
        $pages = CmsPage::query()
            ->orderByDesc('updated_at')
            ->get();

        return response()->json([
            'items' => $pages->map(fn (CmsPage $page) => $this->pageData($page, $locale))->values(),
            'options' => $this->optionsData(),
        ]);
    }

    public function options(): JsonResponse
    {
        return response()->json(['options' => $this->optionsData()]);
    }

    public function show(CmsPage $cmsPage): JsonResponse
    {
        return response()->json([
            'page' => $this->pageData($cmsPage, $this->adminLocale(), true),
            'options' => $this->optionsData(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $payload = $this->validatedPayload($request);
        $page = CmsPage::query()->create($payload);
        $this->storefrontCache->clear();

        return response()->json([
            'page' => $this->pageData($page->fresh(), $this->adminLocale(), true),
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, CmsPage $cmsPage): JsonResponse
    {
        $payload = $this->validatedPayload($request);
        $cmsPage->fill($payload);
        $cmsPage->replaceTranslatableFields($payload);
        $cmsPage->save();
        $this->storefrontCache->clear();

        return response()->json([
            'page' => $this->pageData($cmsPage->fresh(), $this->adminLocale(), true),
        ]);
    }

    public function destroy(Request $request, CmsPage $cmsPage): JsonResponse
    {
        if ((string) PlatformSetting::getValue('terms_page_id') === (string) $cmsPage->getKey()) {
            return response()->json([
                'message' => 'Pagina este setată ca „Termeni și condiții”. Alege altă pagină în Setări înainte de a o șterge.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        app(AuditLogService::class)->record('cms_page.deleted', 'cms_page', $cmsPage->getKey(), [
            'slug' => $cmsPage->getTranslations('slug'),
            'title' => $cmsPage->getTranslations('title'),
        ], $request->user(), $request);

        $cmsPage->delete();
        $this->storefrontCache->clear();

        return response()->json([], Response::HTTP_NO_CONTENT);
    }

    private function validatedPayload(Request $request): array
    {
        $request->validate([
            'title' => ['required', 'array'],
            'title.ro' => ['nullable', 'string', 'max:255'],
            'title.ru' => ['nullable', 'string', 'max:255'],
            'title.en' => ['nullable', 'string', 'max:255'],
            'slug' => ['nullable', 'array'],
            'slug.ro' => ['nullable', 'string', 'max:255'],
            'slug.ru' => ['nullable', 'string', 'max:255'],
            'slug.en' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(CmsPage::availableStatuses())],
            'excerpt' => ['nullable', 'array'],
            'content' => ['nullable', 'array'],
            'meta_title' => ['nullable', 'array'],
            'meta_description' => ['nullable', 'array'],
            'meta_keywords' => ['nullable', 'array'],
            'canonical_url' => ['nullable', 'url', 'max:2048'],
            ...ExtraLocales::listRules(),
            ...ExtraLocales::textRules(ExtraLocales::normalize($request->input('extra_locales')), [
                'title' => 255, 'excerpt' => 2000, 'content' => 200000, 'meta_title' => 255, 'meta_description' => 500, 'meta_keywords' => 500,
            ]),
        ], ExtraLocales::messages());
        // The page's extra languages: every text except the URL slug (the site routes ro/ru/en).
        $extra = ExtraLocales::normalize($request->input('extra_locales'));
        foreach ($extra as $locale) {
            if (trim((string) data_get($request->input('title', []), $locale)) === '') {
                abort(response()->json([
                    'message' => 'Completează titlul în '.strtoupper($locale).' sau șterge limba.',
                    'errors' => ["title.{$locale}" => ['Completează titlul în '.strtoupper($locale).' sau șterge limba.']],
                ], Response::HTTP_UNPROCESSABLE_ENTITY));
            }
        }
        $localized = fn (string $field): array => ExtraLocales::localized($request->input($field, []), $extra);

        $title = $localized('title');
        if (collect($title)->filter()->isEmpty()) {
            abort(response()->json([
                'message' => 'Titlul este obligatoriu în cel puțin o limbă.',
                'errors' => ['title' => ['Titlul este obligatoriu.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        return [
            'title' => $title,
            'slug' => $this->localized($request->input('slug', [])),
            'status' => $request->input('status', CmsPage::STATUS_UNPUBLISHED),
            'excerpt' => $localized('excerpt'),
            'content' => app(RichTextSanitizer::class)->sanitizeTranslations($localized('content')),
            'meta_title' => $localized('meta_title'),
            'meta_description' => $localized('meta_description'),
            'meta_keywords' => $localized('meta_keywords'),
            'canonical_url' => $request->input('canonical_url'),
            'extra_locales' => $extra,
        ];
    }

    private function optionsData(): array
    {
        return [
            'locales' => collect(Taxonomy::supportedLocales())
                ->map(fn (string $locale) => ['value' => $locale, 'label' => strtoupper($locale)])
                ->values(),
            'extra_locale_options' => ExtraLocales::optionList(),
            'max_extra_locales' => ExtraLocales::max(),
            'statuses' => [
                ['value' => CmsPage::STATUS_PUBLISHED, 'label' => 'Published'],
                ['value' => CmsPage::STATUS_UNPUBLISHED, 'label' => 'Unpublished'],
            ],
        ];
    }

    private function pageData(CmsPage $page, string $locale, bool $full = false): array
    {
        $fallback = Taxonomy::LOCALE_RO;
        $data = [
            'id' => $page->id,
            'title' => $this->translated($page, 'title', $locale, $fallback),
            'slug' => $this->translated($page, 'slug', $locale, $fallback),
            'status' => $page->status,
            'status_label' => $page->status === CmsPage::STATUS_PUBLISHED ? 'Published' : 'Unpublished',
            'published_at' => $page->published_at?->toIso8601String(),
            'updated_at' => $page->updated_at?->toIso8601String(),
        ];

        if ($full) {
            $data += [
                'title_translations' => $page->getTranslations('title'),
                'slug_translations' => $page->getTranslations('slug'),
                'excerpt_translations' => $page->getTranslations('excerpt'),
                'content_translations' => $page->getTranslations('content'),
                'meta_title_translations' => $page->getTranslations('meta_title'),
                'meta_description_translations' => $page->getTranslations('meta_description'),
                'meta_keywords_translations' => $page->getTranslations('meta_keywords'),
                'canonical_url' => $page->canonical_url,
                'extra_locales' => $page->extraLocales(),
            ];
        }

        return $data;
    }

    private function localized(array $values): array
    {
        return collect(Taxonomy::supportedLocales())
            ->mapWithKeys(fn (string $locale) => [$locale => trim((string) ($values[$locale] ?? ''))])
            ->all();
    }

    private function translated(CmsPage $page, string $field, string $locale, string $fallback): string
    {
        return $page->getTranslation($field, $locale, false)
            ?: $page->getTranslation($field, $fallback, false)
            ?: collect($page->getTranslations($field))->filter()->first()
            ?: '';
    }

    private function adminLocale(): string
    {
        return request()->user()?->preferred_locale ?? Taxonomy::LOCALE_RO;
    }
}
