<?php

namespace App\Support;

use App\Models\Taxonomy;
use Illuminate\Validation\Rule;

/**
 * Languages an editor can add to one element (a genre, a menu, a page, a home section, the SEO
 * texts) on top of the site languages ro/ru/en, as titles already can. The element keeps its list
 * in `extra_locales`; the texts live next to ro/ru/en in the same translatable fields.
 * The allowed codes are those of config/content_locales.php.
 */
final class ExtraLocales
{
    /** @return array<string, string> ISO code => native name, without ro/ru/en */
    public static function options(): array
    {
        return collect(config('content_locales.extra', []))->except(Taxonomy::supportedLocales())->all();
    }

    public static function max(): int
    {
        return (int) config('content_locales.max_extra_locales', 10);
    }

    /**
     * Allowed codes from a submitted list, lower-case, deduplicated, in order.
     *
     * @return list<string>
     */
    public static function normalize(mixed $locales): array
    {
        $options = self::options();

        return collect(is_array($locales) ? $locales : [])
            ->map(fn (mixed $locale): string => strtolower(trim((string) $locale)))
            ->filter(fn (string $locale): bool => array_key_exists($locale, $options))
            ->unique()
            ->take(self::max())
            ->values()
            ->all();
    }

    /**
     * ro/ru/en (always present, possibly empty) plus the given extra languages that have text.
     *
     * @param  list<string>  $extra
     * @return array<string, string>
     */
    public static function localized(mixed $values, array $extra = []): array
    {
        $values = is_array($values) ? $values : [];
        $base = collect(Taxonomy::supportedLocales())
            ->mapWithKeys(fn (string $locale): array => [$locale => trim((string) ($values[$locale] ?? ''))]);
        $more = collect($extra)
            ->mapWithKeys(fn (string $locale): array => [$locale => trim((string) ($values[$locale] ?? ''))])
            ->filter(fn (string $value): bool => $value !== '');

        return $base->merge($more)->all();
    }

    /**
     * Validation for the list itself: allowed codes, no duplicates, at most max().
     *
     * @return array<string, array<int, mixed>>
     */
    public static function listRules(string $key = 'extra_locales'): array
    {
        return [
            $key => ['nullable', 'array', 'max:'.self::max()],
            "{$key}.*" => ['required', 'string', 'distinct', Rule::in(array_keys(self::options()))],
        ];
    }

    /**
     * Optional text rules of each extra language for the given fields (max length per field).
     *
     * @param  list<string>  $extra
     * @param  array<string, int>  $fields  field path => max length
     * @return array<string, array<int, string>>
     */
    public static function textRules(array $extra, array $fields): array
    {
        $rules = [];
        foreach ($extra as $locale) {
            foreach ($fields as $field => $max) {
                $rules["{$field}.{$locale}"] = ['nullable', 'string', "max:{$max}"];
            }
        }

        return $rules;
    }

    /** @return array<string, string> */
    public static function messages(string $key = 'extra_locales'): array
    {
        return [
            "{$key}.max" => 'Se pot adăuga cel mult :max limbi suplimentare.',
            "{$key}.*.in" => 'Limba „:input” nu poate fi adăugată: alege un cod din listă (RO, RU și EN sunt deja limbile site-ului).',
            "{$key}.*.distinct" => 'Limba „:input” este adăugată de două ori.',
        ];
    }

    /** @return list<array{value: string, label: string}> */
    public static function optionList(): array
    {
        return collect(self::options())->map(fn (string $label, string $code) => ['value' => $code, 'label' => $label])->values()->all();
    }
}
