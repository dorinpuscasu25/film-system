<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A regularisation reported in `month` for a sale of an already closed month (spec §16.15). */
#[Fillable(['month', 'kind', 'reporting_sale_id', 'content_creator_id', 'content_id', 'content_title', 'original_month',
    'price_amount', 'bonus_amount', 'refund_amount', 'monetary_net_amount', 'deductions_amount', 'vat_collected_amount',
    'vat_excluded_amount', 'distribution_base_amount', 'remuneration_amount', 'invoice_vat_amount', 'vat_deductible_amount',
    'withholding_amount', 'net_amount', 'aggregator_share_amount', 'reason', 'created_by', 'meta'])]
class ReportingAdjustment extends Model
{
    public const KIND_PURCHASE_RETURN = 'purchase_return';

    public const KIND_APPLE_SETTLEMENT = 'apple_settlement';

    public const KIND_APPLE_REFUND = 'apple_refund';

    public const KIND_MANUAL = 'manual';

    public const SALE_AMOUNTS = ['price', 'bonus', 'refund', 'monetary_net', 'deductions', 'vat_collected'];

    public const HOLDER_AMOUNTS = ['vat_excluded', 'distribution_base', 'remuneration', 'invoice_vat', 'vat_deductible', 'withholding', 'net', 'aggregator_share'];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(ReportingSale::class, 'reporting_sale_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(ContentCreator::class, 'content_creator_id');
    }

    protected function casts(): array
    {
        $casts = ['meta' => 'array'];
        foreach ([...self::SALE_AMOUNTS, ...self::HOLDER_AMOUNTS] as $amount) {
            $casts["{$amount}_amount"] = 'float';
        }

        return $casts;
    }
}
