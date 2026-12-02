<?php

namespace App\Http\Requests\Admin;

use App\Models\Taxonomy;
use App\Support\ExtraLocales;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTaxonomyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(Taxonomy::availableTypes())],
            'slug' => [
                'required',
                'string',
                'max:255',
                Rule::unique('taxonomies', 'slug')->where(
                    fn ($query) => $query->where('type', (string) $this->input('type')),
                ),
            ],
            'active' => ['sometimes', 'boolean'],
            'color' => ['nullable', 'string', 'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{8})$/'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'content_count' => ['nullable', 'integer', 'min:0'],
            'name' => ['required', 'array'],
            'name.ro' => ['required', 'string', 'max:255'],
            'name.ru' => ['required', 'string', 'max:255'],
            'name.en' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'array'],
            'description.ro' => ['nullable', 'string', 'max:1000'],
            'description.ru' => ['nullable', 'string', 'max:1000'],
            'description.en' => ['nullable', 'string', 'max:1000'],
            ...$this->extraLocaleRules(),
        ];
    }

    /** The element's own extra languages (beyond ro/ru/en) and their optional texts. */
    protected function extraLocaleRules(): array
    {
        return [
            ...ExtraLocales::listRules(),
            ...ExtraLocales::textRules($this->requestedExtraLocales(), ['name' => 255, 'description' => 1000]),
        ];
    }

    public function messages(): array
    {
        return ExtraLocales::messages();
    }

    /** @return list<string> */
    public function requestedExtraLocales(): array
    {
        return ExtraLocales::normalize($this->input('extra_locales', []));
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($this->input('type') === Taxonomy::TYPE_BADGE && ! $this->filled('color')) {
                $validator->errors()->add('color', 'The color field is required for badges.');
            }
            // An added language needs at least its name; otherwise it should be removed.
            foreach ($this->requestedExtraLocales() as $locale) {
                if (trim((string) data_get($this->input('name', []), $locale)) === '') {
                    $validator->errors()->add("name.{$locale}", 'Completează numele în '.strtoupper($locale).' sau șterge limba.');
                }
            }
        });
    }

    public function normalizedPayload(): array
    {
        return [
            'type' => (string) $this->input('type'),
            'slug' => (string) $this->input('slug'),
            'active' => (bool) $this->boolean('active', true),
            'color' => $this->filled('color') ? (string) $this->input('color') : null,
            'sort_order' => (int) $this->integer('sort_order', 0),
            'content_count' => (int) $this->integer('content_count', 0),
            'name' => ExtraLocales::localized($this->input('name', []), $this->requestedExtraLocales()),
            'description' => ExtraLocales::localized($this->input('description', []), $this->requestedExtraLocales()),
            'extra_locales' => $this->requestedExtraLocales(),
        ];
    }
}
