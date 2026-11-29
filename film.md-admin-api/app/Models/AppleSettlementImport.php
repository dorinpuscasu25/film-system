<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['month', 'file_name', 'partner_currency', 'partner_share_total', 'received_mdl', 'effective_rate', 'products', 'matched_lots', 'revalued_sales', 'regularised_sales', 'created_by'])]
class AppleSettlementImport extends Model
{
    protected function casts(): array
    {
        return ['partner_share_total' => 'float', 'received_mdl' => 'float', 'effective_rate' => 'float', 'products' => 'array'];
    }
}
