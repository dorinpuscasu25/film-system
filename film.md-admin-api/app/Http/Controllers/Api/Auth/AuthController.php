<?php

namespace App\Http\Controllers\Api\Auth;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Http\Controllers\Api\ApiController;
use App\Models\PersonalAccessToken;
use App\Models\Role;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\AccountProfileService;
use App\Services\AuditLogService;
use App\Services\EmailAddressNormalizer;
use App\Services\EmailVerificationService;
use App\Services\LoginChallengeService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends ApiController
{
    use PasswordValidationRules;
    use ProfileValidationRules;

    public function __construct(
        protected EmailAddressNormalizer $emailAddressNormalizer,
        protected EmailVerificationService $emailVerification,
        protected AccountProfileService $profiles,
        protected WalletService $wallets,
        protected LoginChallengeService $challenges,
        protected AuditLogService $audit,
    ) {}

    /**
     * Bcrypt hash of a random string, checked when the email is unknown so a
     * failed login takes the same time whether or not the account exists.
     */
    private const DUMMY_PASSWORD_HASH = '$2y$12$VmeCmeIAyBgiY4hP8rge7uIMWGCU16F8UJ304kKlVj2.61GHZ14s6';

    public function register(Request $request): JsonResponse
    {
        $this->normalizeRequestEmail($request);

        $validated = $request->validate([
            'name' => $this->nameRules(),
            'email' => ['required', 'email', 'max:255'],
            'password' => $this->passwordRules(),
            'preferred_locale' => ['nullable', 'in:en,ro,ru'],
        ]);

        $email = strtolower($validated['email']);
        $existingUser = User::query()->where('email', $email)->first();

        if ($existingUser !== null && $existingUser->status !== 'pending_verification') {
            return response()->json([
                'message' => 'An account with this email already exists.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user = DB::transaction(function () use ($validated, $existingUser, $email): User {
            $user = $existingUser ?? new User;
            $user->fill([
                'name' => $validated['name'],
                'email' => $email,
                'password' => $validated['password'],
                'preferred_locale' => $validated['preferred_locale'] ?? 'ro',
                'status' => 'pending_verification',
                'email_verified_at' => null,
                'last_seen_at' => null,
            ]);
            $user->save();

            return $user->fresh();
        });

        $verification = $this->emailVerification->issueRegistrationCode($user);

        return response()->json([
            'message' => 'We sent a confirmation code to your email address.',
            'email' => $user->email,
            'expires_at' => $verification->expires_at?->toIso8601String(),
        ], Response::HTTP_ACCEPTED);
    }

    public function verifyRegistration(Request $request): JsonResponse
    {
        $this->normalizeRequestEmail($request);

        $validated = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'digits:6'],
        ]);

        // Outside a transaction on purpose: a wrong code must keep its attempt
        // count even though the request fails.
        $user = $this->emailVerification->consumeRegistrationCode($validated['email'], $validated['code']);
        $user = $this->completeRegistration($user);

        [, $plainTextToken] = PersonalAccessToken::issue($user, 'client-register');

        return response()->json([
            'token' => $plainTextToken,
            'user' => $this->userData($user),
        ], Response::HTTP_CREATED);
    }

    public function confirmRegistrationLink(string $token): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('services.frontend.client_url'), '/');

        try {
            DB::transaction(function () use ($token): void {
                $user = $this->emailVerification->consumeRegistrationToken($token);
                $this->completeRegistration($user);
            });

            return redirect()->away($frontendUrl.'/registration-confirmed?status=success');
        } catch (ValidationException) {
            return redirect()->away($frontendUrl.'/registration-confirmed?status=invalid');
        }
    }

    public function resendRegistrationCode(Request $request): JsonResponse
    {
        $this->normalizeRequestEmail($request);

        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $user = User::query()
            ->where('email', strtolower($validated['email']))
            ->where('status', 'pending_verification')
            ->first();

        if ($user === null) {
            return response()->json([
                'message' => 'No pending registration was found for this email.',
            ], Response::HTTP_NOT_FOUND);
        }

        $verification = $this->emailVerification->issueRegistrationCode($user);

        return response()->json([
            'message' => 'A new confirmation code was sent.',
            'email' => $user->email,
            'expires_at' => $verification->expires_at?->toIso8601String(),
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $this->normalizeRequestEmail($request);

        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
            'app' => ['nullable', 'in:admin,client'],
        ]);

        $user = User::query()
            ->where('email', strtolower($validated['email']))
            ->first();

        $passwordMatches = Hash::check($validated['password'], $user?->password ?? self::DUMMY_PASSWORD_HASH);

        if ($user === null || ! $passwordMatches) {
            if ($user !== null) {
                $this->audit->record('auth.login_failed', 'user', $user->id, [
                    'app' => $validated['app'] ?? 'client',
                    'user_agent' => substr((string) $request->userAgent(), 0, 250),
                ], $user, $request);
            }

            return response()->json([
                'message' => 'Invalid email or password.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($user->status === 'pending_verification') {
            return response()->json([
                'message' => 'Confirm your email with the verification code we sent before logging in.',
            ], Response::HTTP_FORBIDDEN);
        }

        if ($user->status === 'suspended') {
            return response()->json([
                'message' => 'This account is suspended. Contact an administrator.',
            ], Response::HTTP_FORBIDDEN);
        }

        // Deleted accounts keep an anonymised row for accounting; the original
        // email is released, so this is only reachable via the placeholder address.
        if ($user->status !== 'active') {
            return response()->json([
                'message' => 'Invalid email or password.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $app = $validated['app'] ?? 'client';

        if ($app === 'admin' && ! $user->hasAdminPanelAccess()) {
            return response()->json([
                'message' => 'This account does not have access to the admin dashboard.',
            ], Response::HTTP_FORBIDDEN);
        }

        $challenge = $this->challenges->start($user, $app, $request);

        if ($challenge !== null) {
            return response()->json($challenge, Response::HTTP_ACCEPTED);
        }

        return $this->completeLogin($user, $app, $request);
    }

    /**
     * Second step: the 6-digit code from the sign-in email.
     */
    public function verifyLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'size:64'],
            'code' => ['required', 'string', 'digits:6'],
        ]);

        $result = $this->challenges->verifyCode($validated['challenge_token'], $validated['code'], $request);

        if ($result['next_step'] === LoginChallengeService::STEP_CHANGE_PASSWORD) {
            return response()->json(
                $this->challenges->payload($result['challenge'], $validated['challenge_token'], $result['user']),
                Response::HTTP_ACCEPTED,
            );
        }

        return $this->completeLogin($result['user'], $this->challenges->appFor($result['challenge']), $request);
    }

    public function resendLoginCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'size:64'],
        ]);

        return response()->json(
            $this->challenges->resend($validated['challenge_token'], $request),
            Response::HTTP_ACCEPTED,
        );
    }

    /**
     * Last step for accounts that must pick a new password before entering.
     */
    public function changePasswordOnLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'size:64'],
            'password' => $this->passwordRules(),
        ]);

        $challenge = $this->challenges->changePassword($validated['challenge_token'], $validated['password'], $request);

        return $this->completeLogin($challenge->user->fresh(), $this->challenges->appFor($challenge), $request);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $this->normalizeRequestEmail($request);

        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = strtolower($validated['email']);
        $user = User::query()->where('email', $email)->first();

        // Everyone, staff included, resets with a 6-digit code: the same flow
        // works in the browser, in the admin panel and in the mobile apps.
        if ($user !== null && $user->status === 'active') {
            $this->emailVerification->issuePasswordResetCode($user);
        }

        return response()->json([
            'message' => 'Dacă există un cont asociat acestui email, vei primi instrucțiuni pentru resetarea parolei.',
        ], Response::HTTP_ACCEPTED);
    }

    /**
     * Completes the code-based reset for storefront customers.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $this->normalizeRequestEmail($request);

        $validated = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string', 'digits:6'],
            'password' => $this->passwordRules(),
        ]);

        $user = $this->emailVerification->consumePasswordResetCode(
            $validated['email'],
            $validated['code'],
            $validated['password'],
        );

        $this->audit->record('auth.password_changed', 'user', $user->id, [
            'reason' => 'reset_code',
        ], $user, $request);

        return response()->json([
            'message' => 'Parola a fost schimbată. Autentifică-te cu parola nouă.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->wallets->ensureWallet($user);
        $this->profiles->ensureDefaultProfile($user);
        $user->loadMissing('roles.permissions', 'wallet', 'profiles.favorites');

        return response()->json([
            'user' => $this->userData($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var PersonalAccessToken|null $token */
        $token = $request->attributes->get('currentAccessToken');

        if ($token !== null) {
            $token->delete();
        }

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function completeLogin(User $user, string $app, Request $request): JsonResponse
    {
        $user->forceFill(['last_seen_at' => now()])->saveQuietly();
        $this->wallets->ensureWallet($user);
        $this->profiles->ensureDefaultProfile($user);
        $user->loadMissing('roles.permissions', 'wallet', 'profiles.favorites');

        [, $plainTextToken] = PersonalAccessToken::issue($user, "{$app}-login");

        $this->audit->record('auth.login', 'user', $user->id, [
            'app' => $app,
            'user_agent' => substr((string) $request->userAgent(), 0, 250),
        ], $user, $request);

        return response()->json([
            'token' => $plainTextToken,
            'user' => $this->userData($user),
        ]);
    }

    private function normalizeRequestEmail(Request $request): void
    {
        if ($request->has('email')) {
            $request->merge([
                'email' => $this->emailAddressNormalizer->normalize((string) $request->input('email')),
            ]);
        }
    }

    private function completeRegistration(User $user): User
    {
        $viewerRole = Role::query()
            ->where('is_default', true)
            ->firstOrFail();

        $user = DB::transaction(function () use ($user, $viewerRole): User {
            $user->forceFill([
                'status' => 'active',
                'email_verified_at' => now(),
                'last_seen_at' => now(),
            ])->save();

            $user->roles()->syncWithoutDetaching([$viewerRole->id]);

            return $user->fresh();
        });

        $this->wallets->ensureWallet($user);
        $this->profiles->ensureDefaultProfile($user);
        $user->loadMissing('roles.permissions', 'wallet', 'profiles.favorites');

        return $user;
    }
}
