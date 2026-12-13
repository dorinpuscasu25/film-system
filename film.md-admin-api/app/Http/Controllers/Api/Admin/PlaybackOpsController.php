<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\BunnyStreamStatsDaily;
use App\Models\ContentEntitlement;
use App\Models\PlaybackSession;
use App\Services\AuditLogService;
use App\Services\ContentScopeService;
use App\Services\PlaybackLifecycleService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class PlaybackOpsController extends ApiController
{
    public function __construct(
        protected ContentScopeService $contentScope,
        protected AuditLogService $auditLog,
    ) {}

    public function index(): JsonResponse
    {
        $user = request()->user();
        $assignedContentIds = $this->contentScope->assignedContentIds($user);
        $isScoped = $this->contentScope->isScoped($user);

        $sessions = PlaybackSession::query()
            ->with(['user', 'content', 'format'])
            ->when($isScoped, fn ($query) => $query->whereIn('content_id', $assignedContentIds))
            ->latest('started_at')
            ->limit(50)
            ->get();
        $completedToday = PlaybackSession::query()
            ->whereDate('ended_at', today())
            ->when($isScoped, fn ($query) => $query->whereIn('content_id', $assignedContentIds))
            ->count();

        $allSessions = PlaybackSession::query()->when($isScoped, fn ($q) => $q->whereIn('content_id', $assignedContentIds));
        $purchases = ContentEntitlement::query()->whereIn('access_type', ['rental', 'lifetime'])
            ->when($isScoped, fn ($q) => $q->whereIn('content_id', $assignedContentIds));
        $played = (clone $allSessions)->whereNotNull('first_played_at')->whereNotNull('content_entitlement_id');
        $playCount = (int) (clone $played)->sum('play_count');
        $firstViewings = (clone $played)->distinct()->count('content_entitlement_id');
        $traffic = BunnyStreamStatsDaily::query()->when($isScoped, fn ($q) => $q->whereIn('content_id', $assignedContentIds));

        return response()->json([
            'stats' => [
                'active_streams' => (clone $allSessions)->where('status', PlaybackSession::STATUS_STARTED)->where('last_heartbeat_at', '>', now()->subSeconds(PlaybackLifecycleService::LEASE_SECONDS))->count(),
                'purchases' => (clone $purchases)->count(),
                'activations' => (clone $purchases)->whereNotNull('activated_at')->count(),
                'awaiting_activation' => (clone $purchases)->active()->whereNull('activated_at')->whereNotNull('activation_deadline_at')->count(),
                'repeat_viewings' => max(0, $playCount - $firstViewings),
                'bandwidth_bytes' => (int) (clone $traffic)->sum('bandwidth_bytes'),
                'traffic_synced_at' => (clone $traffic)->max('synced_at'),
                'completed_today' => $completedToday,
                'total_watch_time_seconds' => (int) (clone $allSessions)->sum('watch_time_seconds'),
            ],
            'sessions' => $sessions->map(fn (PlaybackSession $session) => [
                'id' => $session->id,
                'user_name' => $session->user?->name,
                'user_email' => $session->user?->email,
                'content_title' => $session->content?->original_title,
                'quality' => $session->format?->quality,
                'country_code' => $session->country_code,
                'device_type' => $session->device_type,
                'status' => $session->status,
                'started_at' => $session->started_at?->toIso8601String(),
                'first_played_at' => $session->first_played_at?->toIso8601String(),
                'play_count' => $session->play_count,
                'content_entitlement_id' => $session->content_entitlement_id,
                'ended_at' => $session->ended_at?->toIso8601String(),
                'watch_time_seconds' => $session->watch_time_seconds,
                'max_position_seconds' => $session->max_position_seconds,
            ])->values(),
        ]);
    }

    public function revoke(PlaybackSession $playbackSession): JsonResponse
    {
        $this->contentScope->assertCanAccessContent(request()->user(), $playbackSession->content_id);

        $playbackSession->forceFill([
            'status' => PlaybackSession::STATUS_REVOKED,
            'ended_at' => now(),
        ])->save();
        $this->auditLog->record(
            'playback.revoked',
            'playback_session',
            $playbackSession->id,
            ['content_id' => $playbackSession->content_id, 'status' => $playbackSession->status],
            request()->user(),
            request(),
        );

        return response()->json([], Response::HTTP_NO_CONTENT);
    }
}
