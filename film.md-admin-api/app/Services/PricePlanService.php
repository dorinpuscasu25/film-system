<?php

namespace App\Services;

use App\Models\Content;
use App\Models\Offer;
use App\Models\PricePlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Price plans are linked to titles (content_price_plan). For every linked title a plan owns one
 * offer per row (offer type + quality) — offers.price_plan_id marks them — and this service is the
 * only place that creates, re-prices or switches those offers off. Everything that sells or plays
 * keeps reading offers, so purchases, entitlements, coupons, reports and Bunny playback (which goes
 * by the offer's quality) work the same for plan and manual offers.
 *
 * Rules, applied by syncContent():
 *  - a plan row becomes a live offer only when the title can play that quality (an active Bunny
 *    main format, or episodes for a series); when a 4K format is added later, the 4K offer appears;
 *  - two linked plans pricing the same type, quality and duration: the first plan wins;
 *  - while a title has a linked plan, its manual offers are hidden (offers.is_hidden_by_plan) —
 *    kept untouched, and shown again once the last plan is unlinked;
 *  - plan offers are never deleted (purchases point at them): unlinking a plan switches them off,
 *    linking it again switches the same rows back on.
 */
class PricePlanService
{
    public function __construct(
        protected ContentSearchService $contentSearch,
        protected StorefrontCacheService $storefrontCache,
        protected OfferContentSyncService $offerContentSync,
    ) {}

    /**
     * What saving the plan with these items would do to the titles linked to it.
     *
     * @param  array<int, array{offer_type: string, quality: string, price_amount: float, rental_days: ?int, rental_hours?: ?int}>  $items
     * @return array{updated: array<int, array<string, mixed>>, detached: array<int, array<string, mixed>>, unchanged_count: int, contents_count: int}
     */
    public function previewChanges(PricePlan $plan, array $items, string $currency): array
    {
        $draft = (new PricePlan)->forceFill(['items' => $items, 'currency' => $currency]);
        $linkedContentIds = $plan->contents()->pluck('contents.id')->all();
        $updated = [];
        $detached = [];
        $unchanged = 0;

        $offers = $plan->offers()
            ->with('content')
            ->where('is_active', true)
            ->whereIn('content_id', $linkedContentIds)
            ->get();

        foreach ($offers as $offer) {
            $item = $draft->itemFor($offer->offer_type, $offer->quality);

            if ($item === null) {
                $detached[] = $this->offerSummary($offer);

                continue;
            }

            $next = $this->valuesFromItem($item, $currency);
            if ($this->differs($offer, $next)) {
                $updated[] = $this->offerSummary($offer) + [
                    'new_price_amount' => $next['price_amount'],
                    'new_rental_days' => $next['rental_days'],
                    'new_rental_hours' => $next['rental_hours'],
                    'new_currency' => $next['currency'],
                ];
            } else {
                $unchanged++;
            }
        }

        return [
            'updated' => $updated,
            'detached' => $detached,
            'unchanged_count' => $unchanged,
            'contents_count' => count($linkedContentIds),
        ];
    }

    /**
     * Saves the plan and brings every linked title's offers in line with it.
     *
     * @return array{updated_offers: int, detached_offers: int, created_offers: int, affected_contents: int}
     */
    public function save(PricePlan $plan, array $attributes): array
    {
        $totals = DB::transaction(function () use ($plan, $attributes): array {
            $plan->fill($attributes)->save();
            $plan->refresh();

            $totals = ['updated' => 0, 'deactivated' => 0, 'created' => 0, 'content_ids' => []];
            foreach ($plan->contents()->get() as $content) {
                $report = $this->syncContentOffers($content);
                $totals['updated'] += $report['updated'];
                $totals['deactivated'] += $report['deactivated'];
                $totals['created'] += $report['created'];
                if ($report['changed']) {
                    $totals['content_ids'][] = $content->id;
                }
            }

            return $totals;
        });

        $this->afterOffersChanged($totals['content_ids']);
        // The public name and colour are read live from the plan: a rename or recolour alone changes the storefront too.
        $this->storefrontCache->clear();

        return [
            'updated_offers' => $totals['updated'],
            'detached_offers' => $totals['deactivated'],
            'created_offers' => $totals['created'],
            'affected_contents' => count($totals['content_ids']),
        ];
    }

    /**
     * Links the plan to each title (keeping the plans they already have) and creates its offers.
     *
     * @param  Collection<int, Content>  $contents
     * @return array<int, array<string, mixed>>
     */
    public function attachToContents(PricePlan $plan, Collection $contents): array
    {
        return $this->changeLinks($contents, function (Content $content) use ($plan): void {
            if (! $content->pricePlans()->whereKey($plan->id)->exists()) {
                $nextSort = (int) $content->pricePlans()->max('content_price_plan.sort_order') + 1;
                $content->pricePlans()->attach($plan->id, ['sort_order' => $nextSort]);
            }
        });
    }

    /**
     * Unlinks the plan from each title; its offers there are switched off.
     *
     * @param  Collection<int, Content>  $contents
     * @return array<int, array<string, mixed>>
     */
    public function detachFromContents(PricePlan $plan, Collection $contents): array
    {
        return $this->changeLinks($contents, fn (Content $content) => $content->pricePlans()->detach($plan->id));
    }

    /**
     * Sets exactly which plans a title sells at, in this order (the first wins on a clash).
     *
     * @param  array<int, int>  $planIds
     * @return array<string, mixed>
     */
    public function setContentPlans(Content $content, array $planIds): array
    {
        $sync = [];
        foreach (array_values(array_unique($planIds)) as $index => $planId) {
            $sync[$planId] = ['sort_order' => $index];
        }

        return $this->changeLinks(collect([$content]), fn (Content $c) => $c->pricePlans()->sync($sync))[0];
    }

    /** Switches the plan's offers off and re-shows manual offers before the plan row goes away. */
    public function delete(PricePlan $plan): int
    {
        $contentIds = DB::transaction(function () use ($plan): array {
            $contents = $plan->contents()->get();
            $plan->contents()->detach();
            $plan->offers()->update(['is_active' => false]);
            $contents->each(fn (Content $content) => $this->syncContentOffers($content));
            // offers.price_plan_id is nullOnDelete: the switched-off offers stay for purchase history.
            $plan->delete();

            return $contents->pluck('id')->all();
        });

        $this->afterOffersChanged($contentIds);

        return count($contentIds);
    }

    /**
     * Brings one title's offers in line with its linked plans and Bunny formats, then refreshes
     * search and the storefront cache. Call after anything that changes plans, offers or formats.
     *
     * @return array<string, mixed>
     */
    public function syncContent(Content $content): array
    {
        $report = DB::transaction(fn (): array => $this->syncContentOffers($content));
        $this->afterOffersChanged([$content->id]);

        return $report;
    }

    /**
     * Same as syncContent() without touching search or the storefront cache — for callers that
     * refresh those themselves right after (saving a title, where Bunny formats may have changed).
     *
     * @return array<string, mixed>
     */
    public function syncContentOffersOnly(Content $content): array
    {
        return DB::transaction(fn (): array => $this->syncContentOffers($content));
    }

    /**
     * @param  Collection<int, Content>  $contents
     * @return array<int, array<string, mixed>>
     */
    protected function changeLinks(Collection $contents, callable $change): array
    {
        $reports = DB::transaction(function () use ($contents, $change): array {
            $reports = [];
            foreach ($contents as $content) {
                $change($content);
                $reports[] = $this->syncContentOffers($content);
            }

            return $reports;
        });

        $this->afterOffersChanged($contents->pluck('id')->all());

        return $reports;
    }

    /**
     * @return array{content_id: int, content_title: string, created: int, updated: int, deactivated: int, linked: int, skipped_qualities: array<int, string>, conflicts: array<int, string>, manual_hidden: bool, changed: bool}
     */
    protected function syncContentOffers(Content $content): array
    {
        $plans = $content->pricePlans()->get();
        $offers = $content->offers()->lockForUpdate()->get();
        $playableQualities = $content->formats()
            ->where('format_type', 'main')
            ->where('is_active', true)
            ->pluck('quality')
            ->all();
        $hasEpisodePlayback = $content->hasSeriesEpisodePlayback();
        // Titles not on Bunny play from a URL set on a manual offer; a plan offer of that quality uses the same URL.
        $manualPlaybackUrls = $offers
            ->filter(fn (Offer $offer): bool => ! $offer->isPlanOffer() && trim((string) $offer->playback_url) !== '')
            ->mapWithKeys(fn (Offer $offer): array => [$offer->quality => $offer->playback_url])
            ->all();
        $nextSortOrder = (int) $offers->max('sort_order') + 1;

        $report = [
            'content_id' => $content->id,
            'content_title' => $content->original_title,
            'created' => 0,
            'updated' => 0,
            'deactivated' => 0,
            'linked' => 0,
            'skipped_qualities' => [],
            'conflicts' => [],
            'manual_hidden' => false,
            'changed' => false,
        ];
        $claimed = [];
        $liveOfferIds = [];

        foreach ($plans as $plan) {
            foreach ($plan->items ?? [] as $item) {
                $values = $this->valuesFromItem($item, $plan->currency);
                $label = Offer::defaultName($item['offer_type'], $item['quality'], $values['rental_days'], $values['rental_hours']);
                $key = $item['offer_type'].'|'.$item['quality'].'|'.($values['rental_days'] ?? '').'|'.($values['rental_hours'] ?? '');
                $hasBunnyFormat = in_array($item['quality'], $playableQualities, true);
                $values['playback_url'] = $hasBunnyFormat || $hasEpisodePlayback
                    ? null
                    : ($manualPlaybackUrls[$item['quality']] ?? null);

                if (! $hasBunnyFormat && ! $hasEpisodePlayback && $values['playback_url'] === null) {
                    $report['skipped_qualities'][] = $plan->name.': '.$label;

                    continue;
                }

                if (isset($claimed[$key])) {
                    $report['conflicts'][] = $plan->name.': '.$label.' (deja în '.$claimed[$key].')';

                    continue;
                }
                $claimed[$key] = $plan->name;

                $offer = $offers->first(
                    fn (Offer $offer): bool => $offer->price_plan_id === $plan->id
                        && $offer->offer_type === $item['offer_type']
                        && $offer->quality === $item['quality']
                );

                if ($offer === null) {
                    $offer = $content->offers()->create($values + [
                        'price_plan_id' => $plan->id,
                        'name' => Offer::defaultName($item['offer_type'], $item['quality'], $values['rental_days'], $values['rental_hours']),
                        'offer_type' => $item['offer_type'],
                        'quality' => $item['quality'],
                        'is_active' => true,
                        'is_hidden_by_plan' => false,
                        'sort_order' => $nextSortOrder++,
                    ]);
                    $offers->push($offer);
                    $report['created']++;
                } else {
                    $wasLive = $offer->is_active && ! $offer->is_hidden_by_plan;
                    $priceChanged = $this->differs($offer, $values);
                    $offer->forceFill($values + [
                        'is_active' => true,
                        'is_hidden_by_plan' => false,
                        'name' => $this->nameAfterChange($offer, $values['rental_days'], $values['rental_hours']),
                    ]);
                    if ($offer->isDirty()) {
                        $offer->save();
                        if ($priceChanged) {
                            $report['updated']++;
                        }
                        if (! $wasLive) {
                            $report['linked']++;
                        }
                    }
                }

                $liveOfferIds[] = $offer->id;
            }
        }

        // Plan offers no longer backed by a linked plan row (or no longer playable) are switched off.
        foreach ($offers as $offer) {
            if ($offer->isPlanOffer() && $offer->is_active && ! in_array($offer->id, $liveOfferIds, true)) {
                $offer->forceFill(['is_active' => false])->save();
                $report['deactivated']++;
            }
        }

        // A title with a plan sells only at the plan's prices: manual offers are hidden (kept) while any plan is
        // linked, even before the video for the plan's qualities is uploaded.
        $hideManual = $plans->isNotEmpty();
        foreach ($offers as $offer) {
            if (! $offer->isPlanOffer() && $offer->is_hidden_by_plan !== $hideManual) {
                $offer->forceFill(['is_hidden_by_plan' => $hideManual])->save();
                $report['changed'] = true;
            }
        }

        $report['manual_hidden'] = $hideManual;
        $report['changed'] = $report['changed']
            || $report['created'] > 0
            || $report['updated'] > 0
            || $report['linked'] > 0
            || $report['deactivated'] > 0;

        $this->offerContentSync->sync($content);

        return $report;
    }

    protected function valuesFromItem(array $item, string $currency): array
    {
        $isRental = $item['offer_type'] === Offer::TYPE_RENTAL;
        $hours = $isRental && ! empty($item['rental_hours']) ? (int) $item['rental_hours'] : null;

        return [
            'price_amount' => round((float) $item['price_amount'], 2),
            'rental_days' => $isRental && $hours === null ? (int) ($item['rental_days'] ?? 0) : null,
            'rental_hours' => $hours,
            'currency' => $currency,
        ];
    }

    protected function differs(Offer $offer, array $next): bool
    {
        return round((float) $offer->price_amount, 2) !== $next['price_amount']
            || $offer->rental_days !== $next['rental_days']
            || $offer->rental_hours !== $next['rental_hours']
            || $offer->currency !== $next['currency'];
    }

    /** Keeps an auto-generated name ("2 days HD") in step with a new duration; custom names stay. */
    protected function nameAfterChange(Offer $offer, ?int $rentalDays, ?int $rentalHours = null): string
    {
        $autoName = Offer::defaultName($offer->offer_type, $offer->quality, $offer->rental_days, $offer->rental_hours);

        return $offer->name === $autoName
            ? Offer::defaultName($offer->offer_type, $offer->quality, $rentalDays, $rentalHours)
            : $offer->name;
    }

    protected function offerSummary(Offer $offer): array
    {
        return [
            'offer_id' => $offer->id,
            'content_id' => $offer->content_id,
            'content_title' => $offer->content?->original_title,
            'offer_type' => $offer->offer_type,
            'quality' => $offer->quality,
            'price_amount' => round((float) $offer->price_amount, 2),
            'rental_days' => $offer->rental_days,
            'rental_hours' => $offer->rental_hours,
            'currency' => $offer->currency,
        ];
    }

    /** @param  array<int, int>  $contentIds */
    protected function afterOffersChanged(array $contentIds): void
    {
        if ($contentIds === []) {
            return;
        }

        $this->contentSearch->syncContentIds(array_values(array_unique($contentIds)));
        $this->storefrontCache->clear();
    }
}
