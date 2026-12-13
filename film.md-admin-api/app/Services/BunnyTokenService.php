<?php

namespace App\Services;

use App\Models\ContentFormat;
use Illuminate\Support\Carbon;

class BunnyTokenService
{
    public function __construct(
        protected BunnyLibraryResolver $libraries,
    ) {}

    public function signedStreamUrl(ContentFormat $format, int $ttlMinutes = 120, ?int $expiresAt = null): string
    {
        if ($format->stream_url) {
            return $format->stream_url;
        }

        $base = rtrim((string) config('services.bunny.stream_base_url', ''), '/');
        $tokenKey = (string) config('services.bunny.token_key', '');
        $pullZone = trim((string) ($format->token_path ?: "{$format->bunny_library_id}/{$format->bunny_video_id}"), '/');

        if ($base === '' || $tokenKey === '') {
            return "{$base}/{$pullZone}";
        }

        $expires = Carbon::now()->addMinutes($ttlMinutes)->timestamp;
        if ($expiresAt !== null) {
            $expires = min($expires, $expiresAt);
        }
        $signature = hash('sha256', $tokenKey.$pullZone.$expires);

        return "{$base}/{$pullZone}?token={$signature}&expires={$expires}";
    }

    /** Bunny iframe authentication differs from the native SDK's HMAC token. */
    public function iframeViewToken(ContentFormat $format, ?string $videoId = null, int $ttlSeconds = 300): ?array
    {
        $kind = $this->libraries->forFormat($format)['kind'];
        $key = (string) config("services.bunny.libraries.{$kind}.token_key", config('services.bunny.token_key'));
        $videoId = $videoId ?: (string) $format->bunny_video_id;
        if ($key === '' || $videoId === '') {
            return null;
        }
        $expires = now()->addSeconds(max(1, $ttlSeconds))->timestamp;

        return ['token' => hash('sha256', $key.$videoId.$expires), 'expires' => $expires];
    }

    /**
     * Generate Bunny's short-lived Embed View token for native mobile players.
     *
     * This is intentionally generated on the backend: the Video Library API
     * key is a secret and must never be shipped in an iOS or Android build.
     *
     * @return array{token: string, expires: int}|null
     */
    public function embedViewToken(
        ContentFormat $format,
        ?string $videoId = null,
        int $ttlSeconds = 300,
    ): ?array {
        $videoId = trim($videoId ?: (string) $format->bunny_video_id);
        $apiKey = (string) ($this->libraries->forFormat($format)['api_key'] ?? '');

        if ($videoId === '' || $apiKey === '') {
            return null;
        }

        $expires = now()->addSeconds(max(1, $ttlSeconds))->timestamp;
        $payload = $apiKey.$videoId.$expires;
        $signature = hash_hmac('sha256', $payload, $apiKey);

        return [
            'token' => base64_encode($signature.':'.$expires),
            'expires' => $expires,
        ];
    }
}
