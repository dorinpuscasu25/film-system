<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

#[Fillable([
    'content_id',
    'price_plan_id',
    'name',
    'offer_type',
    'quality',
    'currency',
    'price_amount',
    'playback_url',
    'rental_days',
    'is_active',
    'is_hidden_by_plan',
    'starts_at',
    'ends_at',
    'sort_order',
])]
class Offer extends Model
{
    public const TYPE_FREE = 'free';

    public const TYPE_RENTAL = 'rental';

    public const TYPE_LIFETIME = 'lifetime';

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class);
    }

    public function pricePlan(): BelongsTo
    {
        return $this->belongsTo(PricePlan::class);
    }

    /** Created and priced by a price plan linked to the title — not edited by hand. */
    public function isPlanOffer(): bool
    {
        return $this->price_plan_id !== null;
    }

    public function entitlements(): HasMany
    {
        return $this->hasMany(ContentEntitlement::class);
    }

    public static function availableTypes(): array
    {
        return [
            self::TYPE_FREE,
            self::TYPE_RENTAL,
            self::TYPE_LIFETIME,
        ];
    }

    public static function typeLabels(): array
    {
        return [
            self::TYPE_FREE => 'Free',
            self::TYPE_RENTAL => 'Rental',
            self::TYPE_LIFETIME => 'Forever',
        ];
    }

    public static function defaultName(string $offerType, string $quality, ?int $rentalDays): string
    {
        if ($offerType === self::TYPE_FREE) {
            return "Free {$quality}";
        }

        if ($offerType === self::TYPE_LIFETIME) {
            return "Forever {$quality}";
        }

        return "{$rentalDays} days {$quality}";
    }

    public function isCurrentlyAvailable(?Carbon $now = null): bool
    {
        $now ??= now();

        if (! $this->is_active || $this->is_hidden_by_plan) {
            return false;
        }

        if ($this->starts_at !== null && $this->starts_at->gt($now)) {
            return false;
        }

        if ($this->ends_at !== null && $this->ends_at->lt($now)) {
            return false;
        }

        return true;
    }

    protected function casts(): array
    {
        return [
            'price_plan_id' => 'integer',
            'price_amount' => 'float',
            'rental_days' => 'integer',
            'is_active' => 'boolean',
            'is_hidden_by_plan' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'sort_order' => 'integer',
        ];
    }
}
