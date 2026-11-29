<?php

namespace App\Http\Middleware;

use App\Models\PersonalAccessToken;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearerToken = $request->bearerToken();

        if (! is_string($bearerToken) || trim($bearerToken) === '') {
            return new JsonResponse([
                'message' => 'Authentication token is required.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $accessToken = PersonalAccessToken::findValidToken($bearerToken);

        if ($accessToken === null || $accessToken->user === null) {
            return new JsonResponse([
                'message' => 'Authentication token is invalid or expired.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $user = $accessToken->user;
        if ($user->status !== 'active') {
            return new JsonResponse([
                'message' => 'This account is not active.',
            ], Response::HTTP_FORBIDDEN);
        }

        // Defence in depth: tokens are revoked when an account is flagged, but a
        // flagged account must never reach anything except logout until it
        // picks a new password through the login flow.
        if ($user->must_change_password && ! $request->is('api/v1/auth/logout')) {
            return new JsonResponse([
                'message' => 'You must choose a new password. Sign in again to continue.',
                'code' => 'password_change_required',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $request->attributes->set('currentAccessToken', $accessToken);
        $request->setUserResolver(fn () => $user);
        Auth::setUser($user);

        if ($accessToken->last_used_at === null || $accessToken->last_used_at->lt(now()->subMinutes(5))) {
            $accessToken->forceFill(['last_used_at' => now()])->saveQuietly();
            $user->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}
