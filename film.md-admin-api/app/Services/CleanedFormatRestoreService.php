<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Content;
use App\Models\ContentFormat;
use Illuminate\Support\Collection;

/**
 * Brings back the Bunny formats that the former weekly "unused format" cleanup switched off.
 * That cleanup deactivated every format with no views in 30 days, so published titles lost their
 * only playback source and dropped off the storefront and the Home carousel. It was removed; this
 * only repairs the titles it already hit, using the audit trail it left behind.
 */
class CleanedFormatRestoreService
{
    /** Audit action written by the removed cleanup for every format it switched off. */
    public const CLEANUP_AUDIT_ACTION = 'content_format.cleanup_deactivated';

    public const RESTORE_AUDIT_ACTION = 'content_format.cleanup_restored';

    public function __construct(
        protected AuditLogService $auditLog,
    ) {}

    /**
     * Inactive formats of titles still in the catalog that point to a Bunny video the cleanup
     * switched off. Matched on the Bunny video id, not the format id: the admin re-creates every
     * format on each save, so the id recorded in the audit log is usually gone by now.
     *
     * @return Collection<int, ContentFormat>
     */
    public function restorableFormats(): Collection
    {
        $videoIds = AuditLog::query()
            ->where('action', self::CLEANUP_AUDIT_ACTION)
            ->get(['payload'])
            ->map(fn (AuditLog $log): string => trim((string) data_get($log->payload, 'previous.bunny_video_id', '')))
            ->filter()
            ->unique()
            ->values();

        if ($videoIds->isEmpty()) {
            return collect();
        }

        return ContentFormat::query()
            ->where('is_active', false)
            ->whereNotNull('bunny_library_id')
            ->where('bunny_library_id', '!=', '')
            ->whereIn('bunny_video_id', $videoIds->all())
            ->whereHas('content', fn ($query) => $query->where('status', '!=', Content::STATUS_ARCHIVED))
            ->with('content:id,title,slug,status')
            ->orderBy('content_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, ContentFormat>  $formats
     */
    public function restore(Collection $formats): int
    {
        $restored = 0;
        foreach ($formats as $format) {
            $format->is_active = true;
            $format->save();
            $restored++;

            $this->auditLog->record(self::RESTORE_AUDIT_ACTION, 'content_format', $format->id, [
                'content_id' => $format->content_id,
                'bunny_library_id' => $format->bunny_library_id,
                'bunny_video_id' => $format->bunny_video_id,
            ]);
        }

        return $restored;
    }
}
