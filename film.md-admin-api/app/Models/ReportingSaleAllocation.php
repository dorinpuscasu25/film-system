<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['reporting_sale_id', 'content_creator_id', 'contract_version_id', 'fiscal_profile_id', 'holder_name', 'viewer_code', 'share_percent', 'vat_excluded_amount', 'distribution_base_amount', 'base_share_amount', 'vat_amount', 'vat_deductible_amount', 'gross_share_amount', 'withholding_rate', 'withholding_amount', 'net_payable_amount', 'aggregator_share_amount', 'validation_status', 'available_amount', 'pending_settlement_amount', 'person_type', 'tax_residency', 'is_vat_registered', 'vat_status', 'vat_deductible', 'invoice_vat_rate', 'contract_snapshot', 'fiscal_snapshot'])]
class ReportingSaleAllocation extends Model
{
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
        return [
            'share_percent' => 'float', 'base_share_amount' => 'float', 'vat_amount' => 'float', 'gross_share_amount' => 'float',
            'withholding_rate' => 'float', 'withholding_amount' => 'float', 'net_payable_amount' => 'float',
            'available_amount' => 'float', 'pending_settlement_amount' => 'float', 'vat_excluded_amount' => 'float',
            'distribution_base_amount' => 'float', 'vat_deductible_amount' => 'float', 'aggregator_share_amount' => 'float',
            'invoice_vat_rate' => 'float', 'vat_deductible' => 'boolean',
            'is_vat_registered' => 'boolean', 'contract_snapshot' => 'array', 'fiscal_snapshot' => 'array',
        ];
    }
}
