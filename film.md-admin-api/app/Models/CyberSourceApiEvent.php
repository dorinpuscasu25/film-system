<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One redacted call to CyberSource (or a step of the browser flow), kept as test evidence
 * for Victoriabank. See EvidenceRecorder.
 */
class CyberSourceApiEvent extends Model
{
    protected $table = 'cybersource_api_events';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'request' => 'array',
            'response' => 'array',
            'recorded_at' => 'datetime',
        ];
    }

    public function topUp(): BelongsTo
    {
        return $this->belongsTo(PaymentTopUp::class, 'payment_top_up_id');
    }
}
