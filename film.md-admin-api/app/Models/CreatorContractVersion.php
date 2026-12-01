<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['content_creator_id', 'content_id', 'share_percent', 'territories', 'exploitation_models', 'effective_from', 'effective_until', 'contract_reference', 'contract_code', 'status', 'notes', 'created_by'])]
class CreatorContractVersion extends Model
{
    /** Exploitation models a contract can authorise (spec §5): rental, purchase, subscription, ad-supported. */
    public const EXPLOITATION_MODELS = ['TVOD', 'EST', 'SVOD', 'AVOD'];

    protected static function booted(): void
    {
        static::creating(function (CreatorContractVersion $contract): void {
            $contract->contract_code ??= static::codeFor((int) $contract->content_creator_id, (int) $contract->content_id, $contract->contract_reference);
        });
    }

    /**
     * The contract ID, starting from the titular (T0001-C001, T0001-C002, …). A new version keeps
     * the code of its contract: the same titular and film, else the same paper reference. Otherwise
     * the titular's next number.
     */
    public static function codeFor(int $holderId, int $contentId, ?string $reference): string
    {
        $holder = ContentCreator::query()->lockForUpdate()->find($holderId);
        $prefix = ($holder?->code ?: sprintf('T%04d', $holderId)).'-C';
        $ofHolder = static::query()->where('content_creator_id', $holderId)->whereNotNull('contract_code');
        $existing = (clone $ofHolder)->where('content_id', $contentId)->latest('id')->value('contract_code');
        $reference = trim((string) $reference);
        if ($existing === null && $reference !== '') {
            $existing = (clone $ofHolder)->whereRaw('LOWER(contract_reference) = ?', [mb_strtolower($reference)])->latest('id')->value('contract_code');
        }
        if ($existing !== null) {
            return $existing;
        }
        $last = (int) ((clone $ofHolder)->pluck('contract_code')
            ->map(fn (string $code) => str_starts_with($code, $prefix) ? (int) substr($code, strlen($prefix)) : 0)->max() ?? 0);

        return sprintf('%s%03d', $prefix, $last + 1);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(ContentCreator::class, 'content_creator_id');
    }

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class);
    }

    protected function casts(): array
    {
        return ['share_percent' => 'float', 'territories' => 'array', 'exploitation_models' => 'array', 'effective_from' => 'date', 'effective_until' => 'date'];
    }
}
