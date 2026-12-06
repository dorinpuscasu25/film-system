<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A reusable price list ("Standard", "Premieră", …) linked to titles (content_price_plan). For
 * every linked title the plan owns one offer per row it can play; those offers carry the plan's
 * price (offers.price_amount stays the single column purchases, search, coupons and reports
 * read) and are re-priced whenever the plan changes — see PricePlanService.
 *
 * @property array<int, array{offer_type: string, quality: string, price_amount: float, rental_days: ?int, rental_hours?: ?int}> $items
 */
#[Fillable([
    'name',
    'display_name',
    'color',
    'description',
    'currency',
    'items',
    'sort_order',
])]
class PricePlan extends Model
{
    /** Offer types a plan can price — free offers have no price to manage. */
    public static function pricedOfferTypes(): array
    {
        return [Offer::TYPE_RENTAL, Offer::TYPE_LIFETIME];
    }

    /** What the website and apps show; the internal `name` is only for the admin. */
    public function publicName(): string
    {
        return trim((string) $this->display_name) !== '' ? (string) $this->display_name : (string) $this->name;
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    public function contents(): BelongsToMany
    {
        return $this->belongsToMany(Content::class, 'content_price_plan')
            ->withPivot('sort_order')
            ->withTimestamps();
    }

    /**
     * @return array{offer_type: string, quality: string, price_amount: float, rental_days: ?int, rental_hours?: ?int}|null
     */
    public function itemFor(string $offerType, string $quality): ?array
    {
        foreach ($this->items ?? [] as $item) {
            if (($item['offer_type'] ?? null) === $offerType && ($item['quality'] ?? null) === $quality) {
                return $item;
            }
        }

        return null;
    }

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'sort_order' => 'integer',
        ];
    }
}
