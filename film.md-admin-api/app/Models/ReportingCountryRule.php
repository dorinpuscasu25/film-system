<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The VAT regime of sales delivered to one country, valid for a period. It takes precedence over
 * the general rule for foreign countries (reporting_settings_versions.foreign_country_regime).
 * regime: domestic (taxed at vat_rate, else the domestic rate), export (0%), unvalidated.
 */
#[Fillable(['country_code', 'regime', 'vat_rate', 'effective_from', 'effective_until', 'is_active', 'notes', 'created_by'])]
class ReportingCountryRule extends Model
{
    public const REGIMES = ['domestic', 'export', 'unvalidated'];

    protected function casts(): array
    {
        return ['vat_rate' => 'float', 'effective_from' => 'datetime', 'effective_until' => 'datetime', 'is_active' => 'boolean'];
    }
}
