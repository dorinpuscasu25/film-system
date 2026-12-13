<?php

namespace App\Http\Controllers\Api;

use App\Jobs\ProcessVideoAnalyticsEvent;
use App\Models\Content;
use App\Models\PlaybackSession;
use App\Models\WatchProgress;
use App\Services\IpGeoLocationService;
use App\Services\ParentalControlService;
use App\Services\PlaybackAccessService;
use App\Services\PlaybackLifecycleService;
use App\Services\RecommendationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class StorefrontTrackingController extends ApiController
{
    public function __construct(
        protected RecommendationService $recommendations,
        protected IpGeoLocationService $geoLocation,
        protected PlaybackAccessService $playbackAccess,
        protected ParentalControlService $parentalControls,
    ) {}

    public function startPlaybackSession(Request $request, string $identifier): JsonResponse
    {
        // One preparation path: legacy clients get the same ownership, format,
        // territory and purchase checks as the main playback endpoint.
        $response = app(StorefrontController::class)->playback($request, $identifier);
        if ($response->getStatusCode() !== Response::HTTP_OK) {
            return $response;
        }
        $body = $response->getData(true);
        $session = PlaybackSession::query()->where('session_token', $body['playback']['session_token'])->firstOrFail();

        return response()->json(['session' => [
            'id' => $session->id, 'token' => $session->session_token,
            'status' => $session->status, 'started_at' => $session->started_at?->toIso8601String(),
        ]], Response::HTTP_CREATED);
    }

    public function updateWatchProgress(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'session_token' => ['required', 'string', 'max:80'],
            'content_id' => ['required', 'integer'],
            'content_format_id' => ['nullable', 'integer'],
            'episode_id' => ['nullable', 'string', 'max:128'],
            'position_seconds' => ['nullable', 'integer', 'min:0'],
            'duration_seconds' => ['nullable', 'integer', 'min:0'],
            'watch_time_seconds' => ['nullable', 'integer', 'min:0'],
            'watch_time_delta_seconds' => ['nullable', 'integer', 'min:0', 'max:120'],
            'event_type' => ['required', Rule::in(['play', 'playing', 'progress', 'heartbeat', 'pause', 'stop', 'complete'])],
            'country_code' => ['nullable', 'string', 'max:5'],
        ]);

        $result = app(PlaybackLifecycleService::class)->record(
            $request->user(), $payload['session_token'], $payload, $this->geoLocation->resolveCountryCode($request),
        );
        $session = $result['session'];
        if ($session->first_played_at !== null) {
            ProcessVideoAnalyticsEvent::dispatch([
                'content_id' => $session->content_id,
                'content_format_id' => $session->content_format_id,
                'playback_session_id' => $session->id,
                'event_type' => $result['new_play'] ? 'play' : $payload['event_type'],
                'country_code' => $session->country_code,
                'position_seconds' => $payload['position_seconds'] ?? 0,
                'watch_time_seconds' => $result['watch_delta'],
                'occurred_at' => now()->toIso8601String(),
            ]);
        }

        return response()->json(['session' => [
            'id' => $session->id, 'status' => $session->status,
            'watch_time_seconds' => $session->watch_time_seconds,
            'max_position_seconds' => $session->max_position_seconds,
            'expires_at' => $result['entitlement']?->expires_at?->toIso8601String(),
            'activated_at' => $result['entitlement']?->activated_at?->toIso8601String(),
        ]]);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'session_token' => ['required', 'string', 'max:80'],
            'position_seconds' => ['required', 'integer', 'min:0'],
            'watch_time_delta_seconds' => ['nullable', 'integer', 'min:0', 'max:120'],
        ]);
        // A delta is translated to a cumulative value while holding the same
        // account/session locks as progress updates (no lost concurrent beats).
        $session = PlaybackSession::query()->where('user_id', $request->user()->id)
            ->where('session_token', $payload['session_token'])->firstOrFail();
        $request->merge([
            'content_id' => $session->content_id, 'event_type' => 'heartbeat',
            'watch_time_delta_seconds' => (int) ($payload['watch_time_delta_seconds'] ?? 30),
        ]);

        $response = $this->updateWatchProgress($request);
        $body = $response->getData(true);
        $response->setData([
            ...$body, 'session_id' => $body['session']['id'],
            'watch_time_seconds' => $body['session']['watch_time_seconds'], 'next_heartbeat_in_seconds' => 30,
        ]);

        return $response;
    }

    public function continueWatching(Request $request): JsonResponse
    {
        $user = $request->user();
        $profileId = $request->integer('account_profile_id') ?: null;

        if ($profileId !== null && ! $user->profiles()->whereKey($profileId)->exists()) {
            return response()->json([
                'message' => 'The requested profile was not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        $freeContentCutoff = now()->subDays(7);
        $progressQuery = WatchProgress::query()
            ->where('user_id', $user->id)
            ->when($profileId !== null, fn ($query) => $query->where('account_profile_id', $profileId))
            ->where('is_completed', false)
            ->where(function ($query) use ($freeContentCutoff): void {
                $query
                    ->where('last_watched_at', '>=', $freeContentCutoff)
                    ->orWhereHas('content', function ($contentQuery): void {
                        $contentQuery
                            ->where('is_free', false)
                            ->orWhereNull('is_free');
                    });
            });

        $latestContentIds = (clone $progressQuery)
            ->select('content_id')
            ->selectRaw('MAX(last_watched_at) AS latest_watch')
            ->groupBy('content_id')
            ->orderByDesc('latest_watch')
            ->limit(12)
            ->get()
            ->pluck('content_id');

        $items = (clone $progressQuery)
            ->with('content')
            ->whereIn('content_id', $latestContentIds)
            ->latest('last_watched_at')
            ->get()
            ->unique('content_id')
            ->take(12)
            ->values();

        return response()->json([
            'items' => $items->map(fn (WatchProgress $item) => [
                'content_id' => $item->content_id,
                'content_slug' => $item->content?->slug,
                'title' => $item->content?->original_title,
                'poster_url' => $item->content?->poster_url,
                'position_seconds' => $item->position_seconds,
                'duration_seconds' => $item->duration_seconds,
                'progress_percent' => $item->duration_seconds > 0
                    ? round(($item->position_seconds / $item->duration_seconds) * 100, 2)
                    : 0,
                'last_watched_at' => $item->last_watched_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function recommendations(Request $request, string $identifier): JsonResponse
    {
        $content = Content::query()
            ->with('taxonomies')
            ->where('slug', $identifier)
            ->orWhere('id', ctype_digit($identifier) ? (int) $identifier : 0)
            ->firstOrFail();

        $items = $this->recommendations->related($content, $request->user()?->id);

        return response()->json([
            'items' => $items->map(fn (Content $item) => [
                'id' => $item->id,
                'slug' => $item->slug,
                'title' => $item->original_title,
                'poster_url' => $item->poster_url,
                'backdrop_url' => $item->backdrop_url,
                'type' => $item->type,
            ])->values(),
        ]);
    }
}
