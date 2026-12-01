<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A card kept as CyberSource TMS tokens (customer + payment instrument) for customer-initiated
 * top-ups. The card number never reaches us: only the tokens, brand, last 4 digits and expiry.
 */
#[Fillable([
    'uuid',
    'user_id',
    'provider',
    'status',
    'provider_reference',
    'verification_id',
    'customer_id',
    'payment_instrument_id',
    'instrument_identifier_id',
    'card_brand',
    'card_last4',
    'expiration_month',
    'expiration_year',
    'is_default',
    'raw',
    'verified_at',
    'last_used_at',
    'deleted_at',
])]
class SavedPaymentCard extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DELETED = 'deleted';

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function isExpired(): bool
    {
        if (blank($this->expiration_month) || blank($this->expiration_year)) {
            return false;
        }

        return now()->startOfMonth()->gt(now()->setDate((int) $this->expiration_year, (int) $this->expiration_month, 1)->startOfMonth());
    }

    public function toClientArray(): array
    {
        return [
            'id' => $this->uuid,
            'brand' => $this->card_brand,
            'last4' => $this->card_last4,
            'expiration_month' => $this->expiration_month,
            'expiration_year' => $this->expiration_year,
            'expired' => $this->isExpired(),
            'is_default' => (bool) $this->is_default,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'raw' => 'array',
            'verified_at' => 'datetime',
            'last_used_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }
}
