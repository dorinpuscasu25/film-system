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
    'rental_hours',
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

    public const MAX_RENTAL_DAYS = 365;

    public const MAX_RENTAL_HOURS = 720;

    public static function defaultName(string $offerType, string $quality, ?int $rentalDays, ?int $rentalHours = null): string
    {
        if ($offerType === self::TYPE_FREE) {
            return "Free {$quality}";
        }

        if ($offerType === self::TYPE_LIFETIME) {
            return "Forever {$quality}";
        }

        if ($rentalHours) {
            return "{$rentalHours} hours {$quality}";
        }

        return "{$rentalDays} days {$quality}";
    }

    /** How long the access lasts, in hours: a rental's hours or days, else null (no end). */
    public function accessHours(): ?int
    {
        if ($this->rental_hours) {
            return (int) $this->rental_hours;
        }

        return $this->rental_days ? (int) $this->rental_days * 24 : null;
    }

    /** "12 hours" / "2 days", for a rental. */
    public function rentalDurationLabel(): string
    {
        return $this->rental_hours ? "{$this->rental_hours} hours" : "{$this->rental_days} days";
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
            'rental_hours' => 'integer',
            'is_active' => 'boolean',
            'is_hidden_by_plan' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'sort_order' => 'integer',
        ];
    }
}
