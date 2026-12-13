<?php

namespace App\Services;

use App\Models\PricePlan;

class CmsPricePlans
{
    // Replace a complete paragraph only: never interpolate HTML in attributes,
    // links or arbitrary text. CKEditor keeps this marker through editing.
    private const MARKER = '~<p(?:\s[^>]*)?>\s*\[\[price-plans\]\]\s*</p>~i';

    public function contains(string $html): bool
    {
        return (bool) preg_match(self::MARKER, $html);
    }

    public function render(string $html, string $locale): string
    {
        if (! $this->contains($html)) {
            return $html;
        }

        $labels = match ($locale) {
            'en' => ['title' => 'Indicative prices', 'plan' => 'Plan', 'quality' => 'Quality', 'access' => 'Access', 'duration' => 'Viewing period', 'price' => 'Price', 'rental' => 'Rental', 'lifetime' => 'Permanent access', 'hours' => 'h', 'days' => 'days', 'empty' => 'Prices will be available soon.', 'note' => 'Available options may vary by title. The price shown before purchase applies.'],
            'ru' => ['title' => 'Ориентировочные цены', 'plan' => 'План', 'quality' => 'Качество', 'access' => 'Доступ', 'duration' => 'Период просмотра', 'price' => 'Цена', 'rental' => 'Аренда', 'lifetime' => 'Постоянный доступ', 'hours' => 'ч', 'days' => 'дн.', 'empty' => 'Цены скоро появятся.', 'note' => 'Доступные варианты зависят от фильма. Действует цена, указанная перед покупкой.'],
            default => ['title' => 'Prețuri orientative', 'plan' => 'Plan', 'quality' => 'Calitate', 'access' => 'Acces', 'duration' => 'Perioada de vizionare', 'price' => 'Preț', 'rental' => 'Închiriere', 'lifetime' => 'Acces permanent', 'hours' => 'ore', 'days' => 'zile', 'empty' => 'Tarifele vor fi disponibile în curând.', 'note' => 'Opțiunile disponibile pot varia în funcție de titlu. Se aplică prețul afișat înainte de cumpărare.'],
        };
        $block = view('cms.price-plans', [
            'plans' => PricePlan::query()->orderBy('sort_order')->orderBy('id')->get(),
            'labels' => $labels,
        ])->render();

        return preg_replace_callback(self::MARKER, fn (): string => $block, $html);
    }
}
