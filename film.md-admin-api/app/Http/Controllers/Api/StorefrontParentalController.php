<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\AccountProfile;
use App\Services\ParentalControlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

class StorefrontParentalController extends ApiController
{
    public function __construct(
        protected ParentalControlService $parental,
    ) {}

    public function setPin(Request $request, AccountProfile $profile): JsonResponse
    {
        $this->assertOwn($request, $profile);
        $data = $request->validate([
            'pin' => ['required', 'string', 'regex:/^\d{4,6}$/'],
            'max_age_rating' => ['nullable', 'string', 'in:AG,A.P.-12,N-15,I.M.-18,I.M.-18-XXX,I.C.'],
            'current_pin' => ['nullable', 'string', 'regex:/^\d{4,6}$/'],
            'current_password' => ['nullable', 'string'],
        ]);
        // Changing an existing PIN takes the old one, or the account password when it was forgotten.
        if ($profile->hasPin() && ! $this->provesOwnership($request, $profile, $data['current_pin'] ?? null, $data['current_password'] ?? null)) {
            return response()->json(['message' => 'PIN-ul curent sau parola contului nu este corectă.'], Response::HTTP_FORBIDDEN);
        }
        $this->parental->setPin($profile, $data['pin']);
        if (array_key_exists('max_age_rating', $data)) {
            $profile->max_age_rating = $data['max_age_rating'];
            $profile->save();
        }

        return response()->json(['has_pin' => true, 'max_age_rating' => $profile->max_age_rating]);
    }

    public function clearPin(Request $request, AccountProfile $profile): JsonResponse
    {
        $this->assertOwn($request, $profile);
        // Require current PIN before clearing
        $data = $request->validate([
            'pin' => ['nullable', 'required_without:current_password', 'string', 'regex:/^\d{4,6}$/'],
            'current_password' => ['nullable', 'string'],
        ]);
        if (! $this->provesOwnership($request, $profile, $data['pin'] ?? null, $data['current_password'] ?? null)) {
            return response()->json(['message' => 'PIN incorect.'], Response::HTTP_FORBIDDEN);
        }
        $this->parental->clearPin($profile);
        $profile->max_age_rating = $profile->is_kids ? $profile->max_age_rating : null;
        $profile->save();

        return response()->json(['has_pin' => false]);
    }

    public function unlock(Request $request, AccountProfile $profile): JsonResponse
    {
        $this->assertOwn($request, $profile);
        $data = $request->validate([
            'pin' => ['required', 'string', 'regex:/^\d{4,6}$/'],
        ]);
        if (! $this->parental->verifyAndUnlock($profile, $data['pin'])) {
            return response()->json(['message' => 'PIN incorect.'], Response::HTTP_FORBIDDEN);
        }

        return response()->json(['unlocked' => true, 'unlocked_for_seconds' => 1800]);
    }

    /** The profile's PIN, or the account password (the way back for a forgotten PIN). */
    private function provesOwnership(Request $request, AccountProfile $profile, ?string $pin, ?string $password): bool
    {
        if ($pin !== null && $pin !== '' && $profile->checkPin($pin)) {
            return true;
        }

        return $password !== null && $password !== '' && Hash::check($password, (string) $request->user()?->password);
    }

    private function assertOwn(Request $request, AccountProfile $profile): void
    {
        if ($profile->user_id !== $request->user()?->id) {
            abort(Response::HTTP_FORBIDDEN, 'Profilul nu îți aparține.');
        }
    }
}
