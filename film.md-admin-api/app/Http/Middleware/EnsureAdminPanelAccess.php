<?php

namespace App\Http\Middleware;

use App\Models\PersonalAccessToken;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminPanelAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->hasAdminPanelAccess()) {
            return new JsonResponse([
                'message' => 'This account does not have access to the admin dashboard.',
            ], Response::HTTP_FORBIDDEN);
        }

        // A storefront sign-in skips the emailed code, so its token must not
        // open the admin API; staff sign in to the admin app for that.
        $token = $request->attributes->get('currentAccessToken');

        if (! $token instanceof PersonalAccessToken || ! $token->allowsAdminPanel()) {
            return new JsonResponse([
                'message' => 'Sign in to the admin dashboard to use this.',
                'code' => 'admin_login_required',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
