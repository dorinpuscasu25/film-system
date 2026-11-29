<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Mail\UserInvitationMail;
use App\Models\Content;
use App\Models\EmailVerificationCode;
use App\Models\Invitation;
use App\Models\Role;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AccountProfileService;
use App\Services\AuditLogService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class UserController extends ApiController
{
    public function __construct(
        protected AuditLogService $auditLog,
        protected AccountProfileService $profiles,
        protected WalletService $wallets,
    ) {}

    public function index(): JsonResponse
    {
        $users = User::query()
            ->with('roles.permissions', 'contentAccesses.content', 'wallet')
            ->where('status', '!=', \App\Services\AccountDeletionService::STATUS_DELETED)
            ->latest()
            ->get();

        $invitations = Invitation::query()
            ->latest()
            ->limit(25)
            ->get();

        $invitationRoles = Role::query()
            ->whereIn('id', $invitations->flatMap(fn (Invitation $invitation) => $invitation->role_ids ?? [])->unique())
            ->get()
            ->keyBy('id');

        return response()->json([
            'users' => $users->map(fn (User $user) => $this->userData($user)),
            'invitations' => $invitations->map(function (Invitation $invitation) use ($invitationRoles): array {
                $roles = collect($invitation->role_ids ?? [])
                    ->map(fn (mixed $roleId) => $invitationRoles->get((int) $roleId))
                    ->filter();

                return $this->invitationData($invitation, $roles);
            }),
            'content_options' => Content::query()
                ->orderBy('original_title')
                ->get(['id', 'original_title', 'slug'])
                ->map(fn (Content $content) => [
                    'id' => $content->id,
                    'title' => $content->original_title,
                    'slug' => $content->slug,
                ])
                ->values(),
        ]);
    }

    public function invite(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['integer', Rule::exists('roles', 'id')],
            'assigned_content_ids' => ['nullable', 'array'],
            'assigned_content_ids.*' => ['integer', Rule::exists('contents', 'id')],
            'expires_in_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
        ]);

        $plainTextToken = Str::random(64);
        $roleIds = collect($validated['role_ids'])
            ->map(fn (mixed $roleId): int => (int) $roleId)
            ->unique()
            ->values()
            ->all();

        $roles = Role::query()
            ->whereIn('id', $roleIds)
            ->get();
        $this->assertCanGrantRoles($request->user(), $roles);
        $assignedContentIds = collect($validated['assigned_content_ids'] ?? [])
            ->map(fn (mixed $contentId): int => (int) $contentId)
            ->unique()
            ->values()
            ->all();

        $invitation = Invitation::query()->create([
            'email' => strtolower($validated['email']),
            'name' => $validated['name'] ?? null,
            'token_hash' => hash('sha256', $plainTextToken),
            'role_ids' => $roleIds,
            'assigned_content_ids' => $assignedContentIds,
            'status' => 'pending',
            'invited_by' => $request->user()->id,
            'expires_at' => now()->addHours($validated['expires_in_hours'] ?? 72),
        ]);

        $acceptUrl = $this->buildAcceptUrl($plainTextToken, $roles->contains('admin_panel_access', true));

        Mail::to($invitation->email)->send(new UserInvitationMail(
            appName: config('app.name'),
            inviteeName: $invitation->name,
            inviterName: $request->user()->name,
            acceptUrl: $acceptUrl,
            expiresAt: $invitation->expires_at,
            roleNames: $roles->pluck('name')->all(),
        ));

        $this->auditLog->record(
            'user.invited',
            'invitation',
            $invitation->id,
            [
                'email' => $invitation->email,
                'role_ids' => $roleIds,
                'assigned_content_ids' => $assignedContentIds,
            ],
            $request->user(),
            $request,
        );

        return response()->json([
            'invitation' => $this->invitationData($invitation, $roles),
            'accept_url' => $acceptUrl,
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'status' => ['required', Rule::in(['active', 'suspended'])],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['integer', Rule::exists('roles', 'id')],
            'assigned_content_ids' => ['nullable', 'array'],
            'assigned_content_ids.*' => ['integer', Rule::exists('contents', 'id')],
            'preferred_locale' => ['nullable', Rule::in(['en', 'ro', 'ru'])],
            // Gates Apple Sandbox IAP redemptions — see AppleIapService. Only relevant for testing
            // the iOS credit-pack purchase flow before real App Store Connect products exist.
            'is_test_account' => ['nullable', 'boolean'],
        ]);

        $actor = $request->user();
        $this->assertCanManageUser($actor, $user);
        $this->assertCanGrantRoles($actor, Role::query()->whereIn('id', $validated['role_ids'])->get());

        $emailChanged = strtolower($validated['email']) !== strtolower((string) $user->email);

        DB::transaction(function () use ($validated, $user): void {
            $user->fill([
                'name' => $validated['name'],
                'email' => strtolower($validated['email']),
                'status' => $validated['status'],
                'preferred_locale' => $validated['preferred_locale'] ?? $user->preferred_locale,
                'is_test_account' => $validated['is_test_account'] ?? $user->is_test_account,
            ])->save();

            $user->syncRoleIds($validated['role_ids']);
            $user->syncAssignedContentIds($validated['assigned_content_ids'] ?? []);
        });

        // A changed address or a suspension must end every open session.
        if ($emailChanged || $validated['status'] === 'suspended') {
            $user->apiTokens()->delete();
        }

        $this->auditLog->record(
            'user.updated',
            'user',
            $user->id,
            [
                'email' => $user->email,
                'status' => $user->status,
                'assigned_content_ids' => $validated['assigned_content_ids'] ?? [],
            ],
            $request->user(),
            $request,
        );

        return response()->json([
            'user' => $this->userData($user->fresh()),
        ]);
    }

    /**
     * Deletes an account from the admin panel.
     *
     * Same anonymisation as self-service deletion: personal data and access are
     * wiped, while wallet transactions, purchases and payments stay for the
     * accounting records (they reference the user row).
     */
    public function destroy(Request $request, User $user, \App\Services\AccountDeletionService $deletions): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $actor = $request->user();

        if ($actor->is($user)) {
            return response()->json([
                'message' => 'You cannot delete your own account from the admin panel.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($user->status === \App\Services\AccountDeletionService::STATUS_DELETED) {
            return response()->json([], Response::HTTP_NO_CONTENT);
        }

        $this->assertCanManageUser($actor, $user);

        $email = $user->email;
        $result = $deletions->delete($user, $validated['reason'] ?? 'Deleted by an administrator', $request);

        $this->auditLog->record('user.deleted', 'user', $user->id, [
            'email' => $email,
            'forfeited_balance' => $result['forfeited_balance'],
            'currency' => $result['currency'],
            'reason' => $validated['reason'] ?? null,
        ], $actor, $request);

        return response()->json([], Response::HTTP_NO_CONTENT);
    }

    public function verifyEmail(Request $request, User $user): JsonResponse
    {
        $result = DB::transaction(function () use ($user): array {
            $lockedUser = User::query()
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();
            $wasPendingRegistration = $lockedUser->status === 'pending_verification';
            $changed = $lockedUser->email_verified_at === null || $wasPendingRegistration;

            if (! $changed) {
                return [
                    'user' => $lockedUser,
                    'changed' => false,
                    'completed_registration' => false,
                ];
            }

            $lockedUser->forceFill([
                'email_verified_at' => $lockedUser->email_verified_at ?? now(),
                'status' => $wasPendingRegistration ? 'active' : $lockedUser->status,
            ])->save();

            if ($wasPendingRegistration) {
                $viewerRole = Role::query()
                    ->where('is_default', true)
                    ->firstOrFail();
                $lockedUser->roles()->syncWithoutDetaching([$viewerRole->id]);
            }

            EmailVerificationCode::query()
                ->where('user_id', $lockedUser->id)
                ->where('purpose', EmailVerificationCode::PURPOSE_REGISTRATION)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            return [
                'user' => $lockedUser,
                'changed' => true,
                'completed_registration' => $wasPendingRegistration,
            ];
        });

        /** @var User $verifiedUser */
        $verifiedUser = $result['user'];

        if ($result['completed_registration']) {
            $this->wallets->ensureWallet($verifiedUser);
            $this->profiles->ensureDefaultProfile($verifiedUser);
        }

        if ($result['changed']) {
            $this->auditLog->record(
                'user.email_verified_manually',
                'user',
                $verifiedUser->id,
                [
                    'email' => $verifiedUser->email,
                    'completed_registration' => $result['completed_registration'],
                ],
                $request->user(),
                $request,
            );
        }

        return response()->json([
            'user' => $this->userData($verifiedUser->fresh()->load(
                'roles.permissions',
                'contentAccesses.content',
                'wallet',
                'profiles.favorites',
            )),
            'already_verified' => ! $result['changed'],
        ]);
    }

    public function adjustWallet(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'operation' => ['required', Rule::in(['add', 'set'])],
            'amount' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validated['operation'] === 'add' && (float) $validated['amount'] <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Suma adăugată trebuie să fie mai mare decât zero.'],
            ]);
        }

        $this->wallets->ensureWallet($user, false);
        $reason = trim((string) ($validated['reason'] ?? '')) ?: 'Ajustare manuală din admin';

        $result = DB::transaction(function () use ($request, $user, $validated, $reason): array {
            $wallet = $this->wallets->lockWallet($user);
            $previousBalance = round((float) $wallet->balance_amount, 2);
            $requestedAmount = round((float) $validated['amount'], 2);
            $targetBalance = $validated['operation'] === 'add'
                ? round($previousBalance + $requestedAmount, 2)
                : $requestedAmount;

            if ($targetBalance > 1000000) {
                throw ValidationException::withMessages([
                    'amount' => ['Soldul final nu poate depăși 1.000.000 MDL.'],
                ]);
            }

            $difference = round($targetBalance - $previousBalance, 2);

            if ($difference === 0.0) {
                throw ValidationException::withMessages([
                    'amount' => ['Soldul nou trebuie să fie diferit de soldul curent.'],
                ]);
            }

            $meta = [
                'source' => 'admin',
                'admin_user_id' => $request->user()->id,
                'target_user_id' => $user->id,
                'operation' => $validated['operation'],
                'reason' => $reason,
                'previous_balance' => $previousBalance,
                'target_balance' => $targetBalance,
            ];

            if ($difference > 0) {
                $this->wallets->credit(
                    $wallet,
                    $difference,
                    WalletTransaction::TYPE_ADJUSTMENT,
                    $reason,
                    [...$meta, 'funding_source' => 'platform'],
                );
            } elseif ($difference < 0) {
                $this->wallets->debit(
                    $wallet,
                    abs($difference),
                    WalletTransaction::TYPE_ADJUSTMENT,
                    $reason,
                    $meta,
                );
            }

            return [
                'wallet' => $wallet->fresh(),
                'previous_balance' => $previousBalance,
                'new_balance' => $targetBalance,
                'difference' => $difference,
            ];
        });

        $this->auditLog->record(
            'wallet.balance_adjusted',
            'wallet',
            $result['wallet']->id,
            [
                'target_user_id' => $user->id,
                'target_user_email' => $user->email,
                'operation' => $validated['operation'],
                'previous_balance' => $result['previous_balance'],
                'new_balance' => $result['new_balance'],
                'difference' => $result['difference'],
                'reason' => $reason,
            ],
            $request->user(),
            $request,
        );

        return response()->json([
            'user' => $this->userData($user->fresh()->load('roles.permissions', 'contentAccesses.content', 'wallet')),
            'wallet' => $this->walletSummaryData($result['wallet']),
            'previous_balance' => $result['previous_balance'],
            'difference' => $result['difference'],
        ]);
    }

    protected function buildAcceptUrl(string $plainTextToken, bool $adminAccess): string
    {
        $frontendUrl = $adminAccess
            ? (string) env('ADMIN_FRONTEND_URL', 'http://localhost:5174')
            : (string) env('CLIENT_FRONTEND_URL', 'http://localhost:5173');

        return rtrim($frontendUrl, '/').'/accept-invite?token='.$plainTextToken;
    }

    /**
     * Nobody can hand out access they do not hold themselves: a user with
     * "users.edit" but not full admin rights must not be able to make anyone
     * (including themselves) an Admin.
     *
     * @param  \Illuminate\Support\Collection<int, Role>  $roles
     */
    private function assertCanGrantRoles(User $actor, \Illuminate\Support\Collection $roles): void
    {
        // Role managers can rewrite any role anyway, so they may grant any role.
        if ($actor->hasPermission('settings.manage_roles')) {
            return;
        }

        $actorPermissions = [...$actor->permissionCodes(), ...$this->baselinePermissions()];
        $roles->loadMissing('permissions');

        foreach ($roles as $role) {
            $required = $role->permissions->pluck('code')->all();

            if ($role->admin_panel_access) {
                $required[] = 'admin.access';
            }

            if (array_diff($required, $actorPermissions) !== []) {
                abort(response()->json([
                    'message' => "You cannot assign the role \"{$role->name}\": it grants permissions you do not have.",
                ], Response::HTTP_FORBIDDEN));
            }
        }
    }

    /**
     * Editing a more privileged account (e.g. changing the Admin's email and
     * then resetting its password) would be a privilege escalation.
     */
    private function assertCanManageUser(User $actor, User $target): void
    {
        if ($actor->is($target)) {
            return;
        }

        if ($actor->hasPermission('settings.manage_roles')) {
            return;
        }

        $actorPermissions = [...$actor->permissionCodes(), ...$this->baselinePermissions()];

        if (array_diff($target->permissionCodes(), $actorPermissions) !== []) {
            abort(response()->json([
                'message' => 'You cannot edit an account that has permissions you do not have.',
            ], Response::HTTP_FORBIDDEN));
        }
    }

    /**
     * Permissions every registered viewer gets by default; granting them is
     * never an escalation.
     *
     * @return array<int, string>
     */
    private function baselinePermissions(): array
    {
        return Role::query()
            ->where('is_default', true)
            ->with('permissions')
            ->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('code'))
            ->unique()
            ->values()
            ->all();
    }
}
