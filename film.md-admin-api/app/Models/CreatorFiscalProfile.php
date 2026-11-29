<?php

namespace App\Models;

use App\Support\FiscalStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['content_creator_id', 'person_type', 'tax_residency', 'vat_status', 'is_vat_registered', 'vat_rate', 'vat_deductible', 'withholding_enabled', 'withholding_rate', 'tax_identifier', 'iban', 'payment_currency', 'min_payout_amount', 'effective_from', 'effective_until', 'status', 'created_by', 'meta'])]
class CreatorFiscalProfile extends Model
{
    protected static function booted(): void
    {
        // vat_status is the source of truth; the old yes/no flag follows it. A write that still
        // sets only the old flag (explicitly) gets the matching status.
        static::saving(function (CreatorFiscalProfile $profile): void {
            if (! array_key_exists('vat_status', $profile->getAttributes()) && $profile->isDirty('is_vat_registered')) {
                $profile->vat_status = FiscalStatus::fromPayload(['is_vat_registered' => (bool) $profile->is_vat_registered, 'person_type' => $profile->person_type]);
            }
            $profile->is_vat_registered = $profile->vat_status === FiscalStatus::PAYER;
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(ContentCreator::class, 'content_creator_id');
    }

    public function isResident(): bool
    {
        return strtoupper((string) $this->tax_residency) === FiscalStatus::DOMESTIC_RESIDENCY;
    }

    protected function casts(): array
    {
        return [
            'is_vat_registered' => 'boolean', 'vat_rate' => 'float', 'vat_deductible' => 'boolean', 'withholding_enabled' => 'boolean',
            'withholding_rate' => 'float', 'min_payout_amount' => 'float', 'effective_from' => 'date', 'effective_until' => 'date', 'meta' => 'array',
        ];
    }
}
