<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\PlatformSetting;
use App\Services\AuditLogService;
use App\Services\IapCreditPackService;
use App\Services\RegistrationCreditService;
use App\Services\StorefrontCacheService;
use App\Support\ExtraLocales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Generic key/value settings store. Used for GA4 Measurement ID, default
 * locale, marketing toggles, etc.
 */
class PlatformSettingsController extends ApiController
{
    public const KNOWN_KEYS = [
        'ga4_measurement_id',
        'ga4_api_secret',
        'default_locale',
        'available_locales',
        'newsletter_provider',
        'mpay_merchant_id',
        'social_links',
        'seo',
        'terms_page_id',
        'contact',
        RegistrationCreditService::SETTINGS_KEY,
        IapCreditPackService::SETTINGS_KEY,
    ];

    public function __construct(
        protected AuditLogService $auditLog,
        protected RegistrationCreditService $registrationCredit,
        protected IapCreditPackService $iapCreditPacks,
        protected StorefrontCacheService $storefrontCache,
    ) {}

    public function index(): JsonResponse
    {
        $settings = PlatformSetting::query()->whereIn('key', self::KNOWN_KEYS)->get()->keyBy('key');
        $out = [];
        foreach (self::KNOWN_KEYS as $key) {
            $out[$key] = match ($key) {
                RegistrationCreditService::SETTINGS_KEY => $this->registrationCredit->normalizeSettings($settings->get($key)?->value ?? []),
                IapCreditPackService::SETTINGS_KEY => $this->iapCreditPacks->normalizeSettings($settings->get($key)?->value ?? []),
                default => $settings->get($key)?->value,
            };
        }

        return response()->json([
            'settings' => $out,
            // Languages the SEO and contact texts can get beyond ro/ru/en.
            'extra_locale_options' => ExtraLocales::optionList(),
            'max_extra_locales' => ExtraLocales::max(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $request->validate([
            'settings' => ['required', 'array'],
            'settings.contact' => ['sometimes', 'array'],
            'settings.contact.operator_name' => ['nullable', 'string', 'max:255'],
            'settings.contact.email' => ['nullable', 'email', 'max:255'],
            'settings.contact.phone' => ['nullable', 'string', 'max:100'],
            'settings.contact.address' => ['nullable', 'array'],
            'settings.contact.address.*' => ['nullable', 'string', 'max:1000'],
            'settings.contact.working_hours' => ['nullable', 'array'],
            'settings.contact.working_hours.*' => ['nullable', 'string', 'max:500'],
            'settings.contact.description' => ['nullable', 'array'],
            'settings.contact.description.*' => ['nullable', 'string', 'max:2000'],
            ...ExtraLocales::listRules('settings.contact.extra_locales'),
            ...ExtraLocales::listRules('settings.seo.extra_locales'),
            'settings.seo.default_title.*' => ['nullable', 'string', 'max:255'],
            'settings.seo.default_description.*' => ['nullable', 'string', 'max:1000'],
        ], [...ExtraLocales::messages('settings.contact.extra_locales'), ...ExtraLocales::messages('settings.seo.extra_locales')]);

        // Not $request->validated(): with nested `settings.contact.*` rules present, Laravel drops
        // the whole `settings` array from validated data whenever `contact` isn't in the payload,
        // so saving any other key (IAP packs, registration credit) crashed. Every known key is
        // normalized below and unknown keys are skipped, so reading the raw input is safe.
        $settings = (array) $request->input('settings', []);

        foreach ($settings as $key => $value) {
            if (! in_array($key, self::KNOWN_KEYS, true)) {
                continue;
            }
            if ($key === RegistrationCreditService::SETTINGS_KEY) {
                $value = $this->registrationCredit->normalizeSettings(is_array($value) ? $value : []);
            }
            if ($key === IapCreditPackService::SETTINGS_KEY) {
                $value = $this->iapCreditPacks->normalizeSettings(is_array($value) ? $value : []);
            }
            if ($key === 'terms_page_id') {
                $value = filled($value) ? (int) $value : null;
            }
            if ($key === 'contact') {
                $value = $this->normalizeContactSettings(is_array($value) ? $value : []);
            }
            if ($key === 'seo') {
                $value = $this->normalizeSeoSettings(is_array($value) ? $value : []);
            }
            PlatformSetting::setValue($key, $value);
        }

        $this->auditLog->record('platform_settings.updated', 'platform_settings', null, array_keys($settings), $request->user(), $request);
        $this->storefrontCache->clear();

        return $this->index();
    }

    /** The default SEO texts: ro/ru/en plus the extra languages chosen for them. */
    private function normalizeSeoSettings(array $value): array
    {
        $extra = ExtraLocales::normalize($value['extra_locales'] ?? []);

        return [
            ...$value,
            'site_name' => trim((string) ($value['site_name'] ?? '')),
            'default_title' => ExtraLocales::localized($value['default_title'] ?? [], $extra),
            'default_description' => ExtraLocales::localized($value['default_description'] ?? [], $extra),
            'default_image_url' => trim((string) ($value['default_image_url'] ?? '')),
            'extra_locales' => $extra,
        ];
    }

    private function normalizeContactSettings(array $value): array
    {
        $extra = ExtraLocales::normalize($value['extra_locales'] ?? []);
        $localized = static fn (mixed $field): array => ExtraLocales::localized($field, $extra);

        return [
            'extra_locales' => $extra,
            'operator_name' => trim((string) ($value['operator_name'] ?? '')),
            'email' => trim((string) ($value['email'] ?? '')),
            'phone' => trim((string) ($value['phone'] ?? '')),
            'address' => $localized($value['address'] ?? []),
            'working_hours' => $localized($value['working_hours'] ?? []),
            'description' => $localized($value['description'] ?? []),
        ];
    }
}
