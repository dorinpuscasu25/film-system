<?php

namespace App\Services\Reporting;

use App\Models\ContentCreator;
use App\Models\HolderViewerPseudonym;
use Illuminate\Support\Facades\DB;

/**
 * Viewer pseudonyms in the holder reports. Each titular numbers its own viewers in the order of
 * their first purchase (S000001, S000002, …) and the number is stored, so:
 *  - the same viewer has the same code in every report of that titular (month, year, whole history);
 *  - two titulars cannot link a viewer through the code (each has its own numbering);
 *  - a number is never reused, even after the viewer deletes the account.
 * One indexed row per (titular, viewer): it scales with the number of viewers, not with reports.
 */
class ViewerPseudonymService
{
    public function codeFor(int $holderId, ?int $userId): string
    {
        if ($userId !== null) {
            $existing = HolderViewerPseudonym::query()->where('content_creator_id', $holderId)->where('user_id', $userId)->value('code');
            if ($existing !== null) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($holderId, $userId): string {
            // Serialises the numbering of one titular.
            ContentCreator::query()->whereKey($holderId)->lockForUpdate()->first();
            if ($userId !== null) {
                $existing = HolderViewerPseudonym::query()->where('content_creator_id', $holderId)->where('user_id', $userId)->value('code');
                if ($existing !== null) {
                    return $existing;
                }
            }
            $sequence = (int) HolderViewerPseudonym::query()->where('content_creator_id', $holderId)->max('sequence') + 1;
            $code = self::format($sequence);
            HolderViewerPseudonym::query()->create(['content_creator_id' => $holderId, 'user_id' => $userId, 'sequence' => $sequence, 'code' => $code]);

            return $code;
        });
    }

    public static function format(int $sequence): string
    {
        return sprintf('S%06d', $sequence);
    }
}
