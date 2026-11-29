<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['domestic_country_code', 'domestic_vat_rate', 'min_payout_amount', 'bonus_in_vat_base', 'store_remits_vat', 'unknown_country_regime', 'foreign_country_regime', 'effective_from', 'effective_until', 'is_active', 'created_by', 'meta'])]
class ReportingSettingsVersion extends Model
{
    protected function casts(): array
    {
        return [
            'domestic_vat_rate' => 'float',
            'min_payout_amount' => 'float',
            'bonus_in_vat_base' => 'boolean',
            'store_remits_vat' => 'boolean',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
            'is_active' => 'boolean',
            'meta' => 'array',
        ];
    }
}
