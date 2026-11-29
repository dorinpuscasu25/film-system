<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money actually transferred to a titular for a report month (spec §14.5, §14.6). */
#[Fillable(['content_creator_id', 'month', 'amount', 'currency', 'paid_at', 'reference', 'fiscal_document_received', 'fiscal_document_reference', 'notes', 'created_by'])]
class HolderPayout extends Model
{
    public function creator(): BelongsTo
    {
        return $this->belongsTo(ContentCreator::class, 'content_creator_id');
    }

    protected function casts(): array
    {
        return ['amount' => 'float', 'paid_at' => 'date', 'fiscal_document_received' => 'boolean'];
    }
}
