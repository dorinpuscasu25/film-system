<?php

namespace App\Http\Requests\Admin;

use App\Models\Content;
use App\Models\Offer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOfferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'content_id' => ['required', 'integer', Rule::exists('contents', 'id')],
            'name' => ['nullable', 'string', 'max:255'],
            'offer_type' => ['required', Rule::in(Offer::availableTypes())],
            'quality' => ['required', Rule::in(Content::availableQualities())],
            'currency' => ['nullable', 'string', 'size:3'],
            'price_amount' => ['required', 'numeric', 'min:0', 'max:9999.99'],
            'playback_url' => ['nullable', 'url', 'max:2048'],
            'rental_days' => ['nullable', 'integer', 'min:1', 'max:'.Offer::MAX_RENTAL_DAYS],
            'rental_hours' => ['nullable', 'integer', 'min:1', 'max:'.Offer::MAX_RENTAL_HOURS],
            'is_active' => ['sometimes', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $offerType = (string) $this->input('offer_type');
            $content = Content::query()->find($this->integer('content_id'));

            /** @var Offer|null $currentOffer */
            $currentOffer = $this->route('offer');
            if ($currentOffer?->isPlanOffer()) {
                $validator->errors()->add(
                    'price_plan_id',
                    'Oferta vine dintr-un plan de preț. Schimbă prețul în plan sau scoate planul de la film.'
                );

                return;
            }

            if ($offerType === Offer::TYPE_RENTAL && ! $this->filled('rental_days') && ! $this->filled('rental_hours')) {
                $validator->errors()->add('rental_days', 'Închirierea are nevoie de o durată, în zile sau în ore.');
            }

            if ($offerType === Offer::TYPE_FREE && (float) $this->input('price_amount', 0) > 0) {
                $validator->errors()->add('price_amount', 'Free offers must have a 0 price.');
            }

            // A title with a price plan sells at the plan's prices; its manual offers are only kept for later,
            // so they don't need a video in their quality yet.
            $isSoldByPlan = $content !== null && $content->pricePlans()->exists();

            if ($content !== null && ! $isSoldByPlan) {
                $selectedQuality = (string) $this->input('quality');
                $hasMatchingFormat = $content->formats()
                    ->where('format_type', 'main')
                    ->where('quality', $selectedQuality)
                    ->where('is_active', true)
                    ->exists();
                $hasEnabledQuality = in_array($selectedQuality, $content->available_qualities ?? [], true);
                $hasPlaybackOverride = $this->filled('playback_url');
                $hasSeriesEpisodePlayback = $content->hasSeriesEpisodePlayback();

                if (! $hasEnabledQuality && ! $hasMatchingFormat && ! $hasPlaybackOverride && ! $hasSeriesEpisodePlayback) {
                    $validator->errors()->add('quality', 'The selected quality is not enabled for this title.');
                }

                if (! $hasMatchingFormat && ! $hasPlaybackOverride && ! $hasSeriesEpisodePlayback) {
                    $validator->errors()->add(
                        'playback_url',
                        'This offer needs either an active Bunny main format with the same quality or a playback URL override.'
                    );
                }
            }

            $duplicateQuery = Offer::query()
                ->where('content_id', $this->integer('content_id'))
                ->where('offer_type', $offerType)
                ->where('quality', (string) $this->input('quality'))
                ->where('currency', strtoupper((string) ($this->input('currency') ?: Content::DEFAULT_CURRENCY)))
                ->where('rental_days', $this->rentalDuration()['rental_days'])
                ->where('rental_hours', $this->rentalDuration()['rental_hours'])
                // Plan offers live beside manual ones (the plan hides them); only manual ones can clash.
                ->whereNull('price_plan_id');

            if ($currentOffer !== null) {
                $duplicateQuery->where('id', '!=', $currentOffer->id);
            }

            if ($duplicateQuery->exists()) {
                $validator->errors()->add('quality', 'This film already has an offer with the same duration and quality.');
            }
        });
    }

    public function normalizedPayload(): array
    {
        $offerType = (string) $this->input('offer_type');
        $quality = (string) $this->input('quality');
        ['rental_days' => $rentalDays, 'rental_hours' => $rentalHours] = $this->rentalDuration();

        return [
            'content_id' => $this->integer('content_id'),
            'price_plan_id' => null,
            'name' => $this->filled('name')
                ? trim((string) $this->input('name'))
                : Offer::defaultName($offerType, $quality, $rentalDays, $rentalHours),
            'offer_type' => $offerType,
            'quality' => $quality,
            'currency' => strtoupper((string) ($this->input('currency') ?: Content::DEFAULT_CURRENCY)),
            'price_amount' => $offerType === Offer::TYPE_FREE ? 0 : (float) $this->input('price_amount'),
            'playback_url' => $this->filled('playback_url') ? trim((string) $this->input('playback_url')) : null,
            'rental_days' => $rentalDays,
            'rental_hours' => $rentalHours,
            'is_active' => $this->boolean('is_active', true),
            'starts_at' => $this->filled('starts_at') ? (string) $this->input('starts_at') : null,
            'ends_at' => $this->filled('ends_at') ? (string) $this->input('ends_at') : null,
            'sort_order' => (int) $this->input('sort_order', 0),
        ];
    }

    /**
     * A rental lasts either some hours or some days: hours win when both are sent.
     *
     * @return array{rental_days: ?int, rental_hours: ?int}
     */
    protected function rentalDuration(): array
    {
        if ((string) $this->input('offer_type') !== Offer::TYPE_RENTAL) {
            return ['rental_days' => null, 'rental_hours' => null];
        }

        return $this->filled('rental_hours')
            ? ['rental_days' => null, 'rental_hours' => (int) $this->input('rental_hours')]
            : ['rental_days' => (int) $this->input('rental_days'), 'rental_hours' => null];
    }
}
