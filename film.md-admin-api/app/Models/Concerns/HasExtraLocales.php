<?php

namespace App\Models\Concerns;

use App\Support\ExtraLocales;

/**
 * An element with its own extra languages (beyond ro/ru/en): `extra_locales` lists them and the
 * texts live in the translatable fields under those codes. Requires a JSON `extra_locales` column
 * cast to array.
 */
trait HasExtraLocales
{
    /** @return list<string> */
    public function extraLocales(): array
    {
        return ExtraLocales::normalize($this->extra_locales ?? []);
    }

    /**
     * Writes the translatable fields as given, dropping languages the payload no longer has (a
     * plain fill() merges keys, so a removed extra language would stay behind).
     */
    public function replaceTranslatableFields(array $payload): void
    {
        foreach ($this->translatable as $field) {
            if (array_key_exists($field, $payload) && is_array($payload[$field])) {
                $this->replaceTranslations($field, $payload[$field]);
            }
        }
    }
}
