<?php

namespace App\Http\Controllers\Api;

use App\Models\AccountProfile;
use App\Models\Content;
use App\Services\AccountProfileService;
use App\Services\ParentalControlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StorefrontProfileController extends ApiController
{
    public function __construct(
        protected AccountProfileService $profiles,
        protected ParentalControlService $parental,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'avatar_color' => ['nullable', 'string', 'max:120'],
            'avatar_label' => ['nullable', 'string', 'max:16'],
            'is_kids' => ['nullable', 'boolean'],
            'pin' => ['nullable', 'string', 'regex:/^\d{4,6}$/'],
        ]);

        // A child on a kids profile must not get around the PIN by adding an adult profile.
        if (! ($validated['is_kids'] ?? false) && ! $this->parental->accountPinMatches($request->user(), $validated['pin'] ?? null)) {
            return $this->pinRequired();
        }

        $profile = $this->profiles->create($request->user(), $validated);
        $profile->loadMissing('favorites');

        return response()->json([
            'profile' => $this->accountProfileData($profile),
            'profiles' => $this->accountProfilesData($request->user(), true),
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, AccountProfile $profile): JsonResponse
    {
        $this->abortIfProfileDoesNotBelongToUser($request, $profile);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'avatar_color' => ['nullable', 'string', 'max:120'],
            'avatar_label' => ['nullable', 'string', 'max:16'],
            'is_kids' => ['nullable', 'boolean'],
            'pin' => ['nullable', 'string', 'regex:/^\d{4,6}$/'],
        ]);

        $pin = $validated['pin'] ?? null;
        if ($profile->hasPin() && ! $profile->checkPin((string) $pin)) {
            return $this->pinRequired();
        }
        // Turning a kids profile into an adult one takes the parental PIN of the account.
        if ($profile->is_kids && ! ($validated['is_kids'] ?? false) && ! $this->parental->accountPinMatches($request->user(), $pin)) {
            return $this->pinRequired();
        }

        $profile = $this->profiles->update($profile, $validated);
        $profile->loadMissing('favorites');

        return response()->json([
            'profile' => $this->accountProfileData($profile),
            'profiles' => $this->accountProfilesData($request->user(), true),
        ]);
    }

    public function destroy(Request $request, AccountProfile $profile): JsonResponse
    {
        $this->abortIfProfileDoesNotBelongToUser($request, $profile);
        if ($profile->hasPin() && ! $profile->checkPin((string) $request->input('pin'))) {
            return $this->pinRequired();
        }
        $this->profiles->delete($profile);

        return response()->json([
            'profiles' => $this->accountProfilesData($request->user(), true),
        ]);
    }

    public function favorite(Request $request, AccountProfile $profile, string $identifier): JsonResponse
    {
        $this->abortIfProfileDoesNotBelongToUser($request, $profile);
        $content = $this->resolvePublishedContent($identifier);

        if ($content === null) {
            return response()->json([
                'message' => 'The requested content was not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        $this->profiles->toggleFavorite($profile, $content, true);
        $profile->load('favorites');

        return response()->json([
            'favorites_by_profile' => $this->favoriteMapData($request->user()->profiles()->with('favorites')->get()),
        ]);
    }

    public function unfavorite(Request $request, AccountProfile $profile, string $identifier): JsonResponse
    {
        $this->abortIfProfileDoesNotBelongToUser($request, $profile);
        $content = $this->resolvePublishedContent($identifier);

        if ($content === null) {
            return response()->json([
                'message' => 'The requested content was not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        $this->profiles->toggleFavorite($profile, $content, false);
        $profile->load('favorites');

        return response()->json([
            'favorites_by_profile' => $this->favoriteMapData($request->user()->profiles()->with('favorites')->get()),
        ]);
    }

    protected function abortIfProfileDoesNotBelongToUser(Request $request, AccountProfile $profile): void
    {
        abort_unless($profile->user_id === $request->user()->id, Response::HTTP_NOT_FOUND);
    }

    protected function resolvePublishedContent(string $identifier): ?Content
    {
        return Content::query()
            ->published()
            ->where(function ($builder) use ($identifier): void {
                $builder->where('slug', $identifier);

                if (ctype_digit($identifier)) {
                    $builder->orWhere('id', (int) $identifier);
                }
            })
            ->first();
    }

    /** 403 the clients answer by asking for the PIN and sending it back as `pin`. */
    protected function pinRequired(): JsonResponse
    {
        return response()->json([
            'message' => 'Este necesar PIN-ul parental.',
            'requires_pin' => true,
        ], Response::HTTP_FORBIDDEN);
    }
}
