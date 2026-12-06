<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['uuid', 'content_entitlement_id', 'wallet_transaction_id', 'buyer_user_id', 'content_id', 'offer_id', 'settings_version_id', 'purchased_at', 'status', 'calculation_status', 'calculation_version', 'country_code', 'market', 'sales_channel', 'payment_method', 'payment_processor', 'currency', 'content_title', 'offer_name', 'quality', 'rental_days', 'rental_hours', 'gross_amount', 'promo_credits', 'own_credits', 'apple_credits', 'revenue_gross_amount', 'monetary_net_amount', 'channel_commission_amount', 'fx_cost_amount', 'other_deductions_amount', 'deductions_amount', 'distribution_base_amount', 'valuation_status', 'vat_rate', 'vat_base_amount', 'vat_amount', 'net_ex_vat_amount', 'holders_gross_amount', 'holders_vat_amount', 'holders_vat_deductible_amount', 'withholding_amount', 'holders_net_amount', 'platform_share_amount', 'platform_vat_amount', 'aggregator_result_amount', 'fiscal_regime', 'delivery_evidence', 'settlement_status', 'validation_reasons', 'refund_amount', 'refunded_at', 'source_snapshot', 'calculation_snapshot'])]
class ReportingSale extends Model
{
    public function allocations(): HasMany
    {
        return $this->hasMany(ReportingSaleAllocation::class);
    }

    public function fundings(): HasMany
    {
        return $this->hasMany(ReportingSaleFunding::class);
    }

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function entitlement(): BelongsTo
    {
        return $this->belongsTo(ContentEntitlement::class, 'content_entitlement_id');
    }

    protected function casts(): array
    {
        return [
            'purchased_at' => 'datetime', 'refunded_at' => 'datetime', 'source_snapshot' => 'array', 'calculation_snapshot' => 'array',
            'delivery_evidence' => 'array', 'validation_reasons' => 'array', 'monetary_net_amount' => 'float', 'other_deductions_amount' => 'float',
            'vat_base_amount' => 'float', 'holders_vat_deductible_amount' => 'float', 'aggregator_result_amount' => 'float',
            'gross_amount' => 'float', 'vat_rate' => 'float', 'vat_amount' => 'float', 'net_ex_vat_amount' => 'float',
            'holders_gross_amount' => 'float', 'holders_vat_amount' => 'float', 'withholding_amount' => 'float',
            'holders_net_amount' => 'float', 'platform_share_amount' => 'float', 'platform_vat_amount' => 'float', 'refund_amount' => 'float',
            'promo_credits' => 'float', 'own_credits' => 'float', 'apple_credits' => 'float', 'revenue_gross_amount' => 'float',
            'channel_commission_amount' => 'float', 'fx_cost_amount' => 'float', 'deductions_amount' => 'float', 'distribution_base_amount' => 'float',
        ];
    }
}
