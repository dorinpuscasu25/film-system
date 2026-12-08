<?php

namespace App\Services;

use App\Models\AccountProfile;
use App\Models\Content;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class AccountProfileService
{
    public const MAX_PROFILES_PER_ACCOUNT = 3;

    public const KIDS_MAX_AGE_RATING = 'A.P.-12';

    protected array $defaultColors = [
        'from-blue-500 to-purple-600',
        'from-pink-500 to-rose-500',
        'from-green-400 to-emerald-600',
        'from-orange-500 to-red-500',
        'from-cyan-500 to-blue-600',
        'from-violet-500 to-purple-600',
    ];

    public function ensureDefaultProfile(User $user): AccountProfile
    {
        $existingProfile = $user->profiles()->orderByDesc('is_default')->orderBy('sort_order')->first();
        if ($existingProfile !== null) {
            if (! $user->profiles()->where('is_default', true)->exists()) {
                $existingProfile->forceFill(['is_default' => true])->save();
            }

            return $existingProfile;
        }

        return $user->profiles()->create([
            'name' => trim((string) $user->name) !== '' ? $user->name : $user->email,
            'avatar_label' => mb_strtoupper(mb_substr(trim((string) $user->name) !== '' ? $user->name : $user->email, 0, 1)),
            'avatar_color' => $this->defaultColorForUser($user->id),
            'is_kids' => false,
            'is_default' => true,
            'sort_order' => 0,
        ]);
    }

    public function create(User $user, array $payload): AccountProfile
    {
        if ($user->profiles()->count() >= self::MAX_PROFILES_PER_ACCOUNT) {
            throw ValidationException::withMessages([
                'profiles' => ['You can create up to '.self::MAX_PROFILES_PER_ACCOUNT.' profiles on one account.'],
            ]);
        }

        $isKids = (bool) ($payload['is_kids'] ?? false);

        return $user->profiles()->create([
            'name' => trim((string) $payload['name']),
            'avatar_label' => $payload['avatar_label'] ?? mb_strtoupper(mb_substr(trim((string) $payload['name']), 0, 1)),
            'avatar_color' => $payload['avatar_color'] ?? $this->defaultColorForUser($user->id + $user->profiles()->count()),
            'is_kids' => $isKids,
            'is_default' => ! $user->profiles()->exists(),
            'max_age_rating' => $isKids ? self::KIDS_MAX_AGE_RATING : null,
            'sort_order' => ((int) $user->profiles()->max('sort_order')) + 10,
        ]);
    }

    public function update(AccountProfile $profile, array $payload): AccountProfile
    {
        $isKids = (bool) ($payload['is_kids'] ?? false);

        // An adult profile keeps the age limit its parental PIN guards; a profile that stops
        // being a kids profile drops the kids limit.
        $maxAgeRating = match (true) {
            $isKids => self::KIDS_MAX_AGE_RATING,
            (bool) $profile->is_kids => null,
            default => $profile->max_age_rating,
        };

        $profile->fill([
            'name' => trim((string) $payload['name']),
            'avatar_label' => $payload['avatar_label'] ?? mb_strtoupper(mb_substr(trim((string) $payload['name']), 0, 1)),
            'avatar_color' => $payload['avatar_color'] ?? $profile->avatar_color,
            'is_kids' => $isKids,
            'max_age_rating' => $maxAgeRating,
        ]);
        $profile->save();

        return $profile->fresh();
    }

    public function delete(AccountProfile $profile): void
    {
        $user = $profile->user;

        if ($user->profiles()->count() <= 1) {
            throw ValidationException::withMessages([
                'profiles' => ['At least one profile must remain on the account.'],
            ]);
        }

        $wasDefault = $profile->is_default;
        $profile->favorites()->detach();
        $profile->delete();

        if ($wasDefault) {
            $replacement = $user->profiles()->orderBy('sort_order')->first();
            if ($replacement !== null) {
                $replacement->forceFill(['is_default' => true])->save();
            }
        }
    }

    public function toggleFavorite(AccountProfile $profile, Content $content, bool $favorite): void
    {
        if ($favorite) {
            $profile->favorites()->syncWithoutDetaching([$content->id]);

            return;
        }

        $profile->favorites()->detach([$content->id]);
    }

    protected function defaultColorForUser(int $seed): string
    {
        return $this->defaultColors[$seed % count($this->defaultColors)];
    }
}
