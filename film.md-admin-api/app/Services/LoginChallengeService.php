<?php

namespace App\Services;

use App\Mail\LoginCodeMail;
use App\Models\EmailVerificationCode;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The steps between a correct password and an access token.
 *
 *   1. POST /auth/login             password ok → challenge (next_step = email_code | change_password)
 *   2. POST /auth/login/verify      6-digit code from the email
 *   3. POST /auth/login/password    only when the account must pick a new password
 *
 * One opaque challenge token carries the user through every step. Only its
 * SHA-256 hash is stored, it lives for a few minutes, and the code behind it
 * is burned after EmailVerificationCode::MAX_ATTEMPTS wrong guesses.
 */
class LoginChallengeService
{
    public const STEP_EMAIL_CODE = 'email_code';

    public const STEP_CHANGE_PASSWORD = 'change_password';

    /** Extra minutes granted to choose a new password once the code is confirmed. */
    private const PASSWORD_STEP_MINUTES = 15;

    public function __construct(
        protected AuditLogService $audit,
    ) {}

    /**
     * Opens a challenge, or returns null when the login needs no further step.
     *
     * @return array<string, mixed>|null
     */
    public function start(User $user, string $app, Request $request): ?array
    {
        $needsCode = $user->requiresEmailTwoFactor($app);
        $needsPasswordChange = (bool) $user->must_change_password;

        if (! $needsCode && ! $needsPasswordChange) {
            return null;
        }

        return DB::transaction(function () use ($user, $app, $request, $needsCode): array {
            EmailVerificationCode::query()
                ->where('user_id', $user->id)
                ->where('purpose', EmailVerificationCode::PURPOSE_LOGIN)
                ->whereNull('consumed_at')
                ->delete();

            $token = bin2hex(random_bytes(32));
            $code = $this->newCode();
            $ttl = $this->ttlMinutes();

            $challenge = EmailVerificationCode::query()->create([
                'user_id' => $user->id,
                'email' => $user->email,
                'purpose' => EmailVerificationCode::PURPOSE_LOGIN,
                'code_hash' => hash('sha256', $code),
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addMinutes($ttl),
                'attempts' => 0,
                'meta' => [
                    'app' => $app,
                    'ip' => $request->ip(),
                    'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
                    'resends' => 0,
                    'code_verified_at' => $needsCode ? null : now()->toIso8601String(),
                ],
            ]);

            if ($needsCode) {
                $this->sendCode($user, $code, $ttl, $request->ip());
            }

            return $this->payload($challenge, $token, $user);
        });
    }

    /**
     * Checks the emailed code. Returns the user and the step that follows:
     * null means the login is complete and a token may be issued.
     *
     * @return array{user: User, challenge: EmailVerificationCode, next_step: string|null}
     */
    public function verifyCode(string $token, string $code, Request $request): array
    {
        $result = DB::transaction(function () use ($token, $code): array|string {
            $challenge = $this->findActive($token, lock: true);

            if ($challenge === null || $challenge->user === null) {
                return 'expired';
            }

            if (! $this->isCodeVerified($challenge)) {
                if (! $challenge->checkCode($code)) {
                    return $challenge->consumed_at !== null ? 'locked' : 'invalid';
                }

                $meta = $challenge->meta ?? [];
                $meta['code_verified_at'] = now()->toIso8601String();
                $challenge->forceFill(['meta' => $meta]);
            }

            $user = $challenge->user;

            if ($user->must_change_password) {
                $challenge->forceFill(['expires_at' => now()->addMinutes(self::PASSWORD_STEP_MINUTES)])->save();

                return ['user' => $user, 'challenge' => $challenge, 'next_step' => self::STEP_CHANGE_PASSWORD];
            }

            $challenge->forceFill(['consumed_at' => now()])->save();

            return ['user' => $user, 'challenge' => $challenge, 'next_step' => null];
        });

        if (is_string($result)) {
            $challenge = $this->findAny($token);
            $this->audit->record('auth.login_code_failed', 'user', $challenge?->user_id, [
                'reason' => $result,
            ], $challenge?->user, $request);

            throw ValidationException::withMessages([
                'code' => [match ($result) {
                    'invalid' => 'The code is incorrect.',
                    'locked' => 'Too many incorrect codes. Sign in again to receive a new one.',
                    default => 'This sign-in request expired. Sign in again.',
                }],
            ]);
        }

        return $result;
    }

    /**
     * Sets the new password for an account that had to change it.
     */
    public function changePassword(string $token, string $password, Request $request): EmailVerificationCode
    {
        $result = DB::transaction(function () use ($token, $password): EmailVerificationCode|string {
            $challenge = $this->findActive($token, lock: true);

            if ($challenge === null || $challenge->user === null || ! $this->isCodeVerified($challenge)) {
                return 'expired';
            }

            $user = $challenge->user;

            if (! $user->must_change_password) {
                return 'not_required';
            }

            if (Hash::check($password, $user->password)) {
                return 'same';
            }

            $user->changePassword($password);
            $user->apiTokens()->delete();
            $challenge->forceFill(['consumed_at' => now()])->save();

            return $challenge;
        });

        if ($result === 'same') {
            throw ValidationException::withMessages([
                'password' => ['Choose a password different from the previous one.'],
            ]);
        }

        if (is_string($result)) {
            throw ValidationException::withMessages([
                'challenge_token' => ['This sign-in request expired. Sign in again.'],
            ]);
        }

        $this->audit->record('auth.password_changed', 'user', $result->user_id, [
            'reason' => 'forced_change_on_login',
        ], $result->user, $request);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function resend(string $token, Request $request): array
    {
        $result = DB::transaction(function () use ($token, $request): array|string {
            $challenge = $this->findActive($token, lock: true);

            if ($challenge === null || $challenge->user === null || $this->isCodeVerified($challenge)) {
                return 'expired';
            }

            $meta = $challenge->meta ?? [];
            $resends = (int) ($meta['resends'] ?? 0);

            if ($resends >= (int) config('auth.login_code_max_resends', 3)) {
                return 'too_many';
            }

            $code = $this->newCode();
            $ttl = $this->ttlMinutes();
            $meta['resends'] = $resends + 1;

            $challenge->forceFill([
                'code_hash' => hash('sha256', $code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes($ttl),
                'meta' => $meta,
            ])->save();

            $this->sendCode($challenge->user, $code, $ttl, $request->ip());

            return $this->payload($challenge, $token, $challenge->user);
        });

        if (is_string($result)) {
            throw ValidationException::withMessages([
                'challenge_token' => [$result === 'too_many'
                    ? 'Too many codes requested. Sign in again.'
                    : 'This sign-in request expired. Sign in again.'],
            ]);
        }

        return $result;
    }

    public function appFor(EmailVerificationCode $challenge): string
    {
        $app = $challenge->meta['app'] ?? 'client';

        return in_array($app, ['admin', 'client'], true) ? $app : 'client';
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(EmailVerificationCode $challenge, string $token, User $user): array
    {
        $step = $this->isCodeVerified($challenge) ? self::STEP_CHANGE_PASSWORD : self::STEP_EMAIL_CODE;

        return [
            'next_step' => $step,
            'two_factor_required' => $step === self::STEP_EMAIL_CODE,
            'password_change_required' => (bool) $user->must_change_password,
            'challenge_token' => $token,
            'email' => $this->maskEmail($user->email),
            'expires_at' => $challenge->expires_at?->toIso8601String(),
            'message' => $step === self::STEP_EMAIL_CODE
                ? 'We sent a 6-digit sign-in code to your email address.'
                : 'For security reasons you must choose a new password before continuing.',
        ];
    }

    private function findActive(string $token, bool $lock = false): ?EmailVerificationCode
    {
        $query = EmailVerificationCode::query()
            ->with('user')
            ->where('purpose', EmailVerificationCode::PURPOSE_LOGIN)
            ->where('token_hash', hash('sha256', $token))
            ->active();

        if ($lock) {
            $query->lockForUpdate();
        }

        $challenge = $query->first();

        if ($challenge?->user !== null && $challenge->user->status !== 'active') {
            return null;
        }

        return $challenge;
    }

    private function findAny(string $token): ?EmailVerificationCode
    {
        return EmailVerificationCode::query()
            ->with('user')
            ->where('purpose', EmailVerificationCode::PURPOSE_LOGIN)
            ->where('token_hash', hash('sha256', $token))
            ->first();
    }

    private function isCodeVerified(EmailVerificationCode $challenge): bool
    {
        return ! empty($challenge->meta['code_verified_at'] ?? null);
    }

    private function sendCode(User $user, string $code, int $ttl, ?string $ip): void
    {
        $locale = in_array($user->preferred_locale, ['ro', 'ru', 'en'], true) ? $user->preferred_locale : 'ro';

        Mail::to($user->email)->locale($locale)->send(new LoginCodeMail(
            user: $user,
            code: $code,
            expiresInMinutes: $ttl,
            ipAddress: $ip,
        ));
    }

    private function newCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function ttlMinutes(): int
    {
        return max((int) config('auth.login_code_ttl_minutes', 10), 1);
    }

    private function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $visible = mb_substr($local, 0, min(2, max(mb_strlen($local) - 1, 1)));

        return $visible.str_repeat('*', max(mb_strlen($local) - mb_strlen($visible), 1)).'@'.$domain;
    }
}
