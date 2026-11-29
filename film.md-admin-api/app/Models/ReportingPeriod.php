<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A reporting month (YYYY-MM). Once closed, its sales are frozen; later changes become regularisations. */
#[Fillable(['month', 'status', 'closed_at', 'closed_by', 'statements', 'notes'])]
class ReportingPeriod extends Model
{
    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public static function monthOf(CarbonInterface $at): string
    {
        return $at->format('Y-m');
    }

    public static function isClosed(string $month): bool
    {
        return static::query()->where('month', $month)->where('status', self::CLOSED)->exists();
    }

    public static function lastClosedMonth(): ?string
    {
        return static::query()->where('status', self::CLOSED)->max('month');
    }

    protected function casts(): array
    {
        return ['closed_at' => 'datetime', 'statements' => 'array'];
    }
}
