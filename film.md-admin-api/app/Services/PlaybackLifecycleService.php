<?php

namespace App\Services;

use App\Models\ContentEntitlement;
use App\Models\Offer;
use App\Models\PlaybackSession;
use App\Models\User;
use App\Models\WatchProgress;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class PlaybackLifecycleService
{
    public const LEASE_SECONDS = 90;

    public function record(User $user, string $token, array $data, ?string $country): array
    {
        return DB::transaction(function () use ($user, $token, $data, $country): array {
            // Serialize starts across every profile, title and device on the account.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $session = PlaybackSession::query()->where('user_id', $user->id)
                ->where('session_token', $token)->lockForUpdate()->firstOrFail();
            if ($session->status === PlaybackSession::STATUS_REVOKED) {
                $this->refuse('playback_revoked', 'Redarea a fost oprită.', 403);
            }
            foreach (['content_id', 'content_format_id'] as $field) {
                if (isset($data[$field]) && (int) $data[$field] !== (int) $session->$field) {
                    $this->refuse('playback_session_mismatch', 'Sesiunea nu corespunde conținutului.', 422);
                }
            }
            if (isset($data['episode_id']) && $data['episode_id'] !== data_get($session->meta, 'episode_id')) {
                $this->refuse('playback_session_mismatch', 'Sesiunea nu corespunde episodului.', 422);
            }
            $content = $session->content;
            $access = app(PlaybackAccessService::class);
            if (! $content || ! $access->isContentCurrentlyAvailable($content)
                || ($session->format ? ! $access->isAllowedForCountry($content, $session->format, $country) : ! $access->isContentAllowedForCountry($content, $country))) {
                $this->refuse('playback_unavailable', 'Acest titlu nu este disponibil pentru redare.', 403);
            }
            $entitlement = $session->content_entitlement_id
                ? ContentEntitlement::query()->whereKey($session->content_entitlement_id)->lockForUpdate()->first()
                : null;
            // Historical sessions did not store the entitlement ID.
            if (! $entitlement && $session->offer_id) {
                $entitlement = ContentEntitlement::query()->where('user_id', $user->id)->where('content_id', $content->id)
                    ->where('offer_id', $session->offer_id)->active()->lockForUpdate()->latest('id')->first();
            }
            $hasFreeAccess = $content->is_free || $content->offers->contains(fn (Offer $offer): bool => $offer->offer_type === Offer::TYPE_FREE
                && $offer->isCurrentlyAvailable() && (! $session->format || $offer->quality === $session->format->quality));
            if (($entitlement && (! $entitlement->isActive() || (int) $entitlement->user_id !== (int) $user->id)) || (! $entitlement && ! $hasFreeAccess)) {
                $this->refuse('access_expired', 'Perioada de acces a expirat. Alege o nouă opțiune de vizionare.', 403);
            }
            if ($entitlement && $session->format && $entitlement->quality !== $session->format->quality) {
                $this->refuse('playback_quality_mismatch', 'Calitatea redării nu corespunde opțiunii procurate.', 403);
            }

            $event = $data['event_type'];
            $playing = in_array($event, ['play', 'playing', 'heartbeat', 'progress'], true);
            $newPlay = $playing && ($session->first_played_at === null || in_array($session->status, [PlaybackSession::STATUS_STOPPED, PlaybackSession::STATUS_COMPLETED], true));
            $otherStream = PlaybackSession::query()->where('user_id', $user->id)->where('id', '!=', $session->id)
                ->where('status', PlaybackSession::STATUS_STARTED)->where('last_heartbeat_at', '>', now()->subSeconds(self::LEASE_SECONDS))
                ->where(fn ($q) => $q->whereNull('content_entitlement_id')->orWhereHas('entitlement', fn ($grant) => $grant->active()))->exists();
            if ($playing) {
                if ($otherStream) {
                    $this->refuse('concurrent_playback', 'Contul redă deja un film pe alt dispozitiv. Oprește acea redare și încearcă din nou.', 409);
                }
                if ($entitlement?->activation_deadline_at !== null && $entitlement->activated_at === null) {
                    $entitlement->forceFill([
                        'activated_at' => now(), 'starts_at' => now(),
                        'expires_at' => now()->addSeconds($entitlement->rental_duration_seconds),
                    ])->save();
                }
            }
            // Loading/closing the player before a frame is played is not a view.
            if (! $playing && $session->first_played_at === null) {
                return ['session' => $session, 'entitlement' => $entitlement, 'new_play' => false, 'watch_delta' => 0];
            }

            $previousWatch = (int) $session->watch_time_seconds;
            $totalWatch = isset($data['watch_time_delta_seconds']) ? $previousWatch + (int) $data['watch_time_delta_seconds'] : max($previousWatch, (int) ($data['watch_time_seconds'] ?? $previousWatch));
            $session->forceFill([
                'content_entitlement_id' => $entitlement?->id,
                'first_played_at' => $session->first_played_at ?? now(),
                'last_heartbeat_at' => now(),
                'play_count' => (int) $session->play_count + ($newPlay ? 1 : 0),
                'status' => match ($event) {
                    'pause' => PlaybackSession::STATUS_PAUSED,
                    'stop' => PlaybackSession::STATUS_STOPPED,
                    'complete' => PlaybackSession::STATUS_COMPLETED,
                    default => PlaybackSession::STATUS_STARTED,
                },
                'ended_at' => in_array($event, ['stop', 'complete'], true) ? now() : null,
                'watch_time_seconds' => $totalWatch,
                'max_position_seconds' => max((int) $session->max_position_seconds, (int) ($data['position_seconds'] ?? 0)),
                'counted_as_view' => true,
            ])->save();
            if (isset($data['position_seconds']) && ! $otherStream) {
                WatchProgress::query()->updateOrCreate([
                    'user_id' => $user->id, 'account_profile_id' => $session->account_profile_id,
                    'content_id' => $session->content_id, 'episode_id' => data_get($session->meta, 'episode_id'),
                ], [
                    'content_format_id' => $session->content_format_id,
                    'position_seconds' => (int) $data['position_seconds'],
                    'duration_seconds' => (int) ($data['duration_seconds'] ?? 0),
                    'watch_time_seconds' => $totalWatch,
                    'last_watched_at' => now(), 'is_completed' => $event === 'complete',
                    'meta' => ['session_token' => $session->session_token],
                ]);
            }

            return ['session' => $session, 'entitlement' => $entitlement, 'new_play' => $newPlay, 'watch_delta' => $totalWatch - $previousWatch];
        });
    }

    private function refuse(string $code, string $message, int $status): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message], $status));
    }
}
