<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'email', 'purpose', 'code_hash', 'token_hash', 'expires_at', 'consumed_at', 'attempts', 'meta'])]
class EmailVerificationCode extends Model
{
    public const PURPOSE_REGISTRATION = 'registration';

    public const PURPOSE_PASSWORD_RESET = 'password_reset';

    public const PURPOSE_LOGIN = 'login';

    /** Wrong guesses allowed before a code is burned and a new one is needed. */
    public const MAX_ATTEMPTS = 5;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(?CarbonInterface $now = null): bool
    {
        $now ??= now();

        return $this->expires_at->lte($now);
    }

    /**
     * Constant-time check of a submitted code. A wrong guess is counted and the
     * code is invalidated once MAX_ATTEMPTS is reached, so a 6-digit code can
     * not be brute forced even across many IP addresses.
     */
    public function checkCode(string $code): bool
    {
        if ($this->attempts >= self::MAX_ATTEMPTS) {
            return false;
        }

        if (hash_equals($this->code_hash, hash('sha256', trim($code)))) {
            return true;
        }

        $this->attempts++;

        if ($this->attempts >= self::MAX_ATTEMPTS) {
            $this->consumed_at = now();
        }

        $this->save();

        return false;
    }

    public function scopeActive($query, ?CarbonInterface $now = null)
    {
        $now ??= now();

        return $query
            ->whereNull('consumed_at')
            ->where('expires_at', '>', $now);
    }

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'meta' => 'array',
            'attempts' => 'integer',
        ];
    }
}
