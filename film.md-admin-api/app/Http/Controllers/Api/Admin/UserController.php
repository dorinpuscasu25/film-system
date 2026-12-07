<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Mail\UserInvitationMail;
use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\EmailVerificationCode;
use App\Models\Invitation;
use App\Models\Role;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AccountDeletionService;
use App\Services\AccountProfileService;
use App\Services\AuditLogService;
use App\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class UserController extends ApiController
{
    /** Maximum number of accounts one bulk-delete request may target. */
    public const BULK_DELETE_LIMIT = 100;

    private const ADMIN_ROLE = Role::ADMINISTRATOR;

    /** @var array<int, string>|null */
    private ?array $baselinePermissions = null;

    /** @var array<string, string> */
    private const DELETION_BLOCKERS = [
        'self' => 'You cannot delete your own account from the admin panel.',
        'already_deleted' => 'This account has already been deleted.',
        'not_found' => 'This account does not exist.',
        'forbidden' => 'You cannot delete an account that has permissions you do not have.',
        'last_admin' => 'This is the last active administrator and cannot be deleted.',
    ];

    public function __construct(
        protected AuditLogService $auditLog,
        protected AccountProfileService $profiles,
        protected WalletService $wallets,
    ) {}

    public function index(): JsonResponse
    {
        $users = User::query()
            ->with('roles.permissions', 'contentAccesses.content', 'wallet')
            ->where('status', '!=', AccountDeletionService::STATUS_DELETED)
            ->latest()
            ->get();

        $invitations = Invitation::query()
            ->with('contentCreator:id,code,name')
            ->latest()
            ->limit(500)
            ->get();
        // The titular(s) each account logs in for (producer portal).
        $holders = ContentCreator::query()->whereIn('user_id', $users->pluck('id'))->get(['id', 'code', 'name', 'user_id'])->groupBy('user_id');
        $holderData = fn (ContentCreator $holder): array => ['id' => $holder->id, 'code' => $holder->code, 'name' => $holder->name];

        $invitationRoles = Role::query()
            ->whereIn('id', $invitations->flatMap(fn (Invitation $invitation) => $invitation->role_ids ?? [])->unique())
            ->get()
            ->keyBy('id');

        return response()->json([
            'users' => $users->map(fn (User $user) => [
                ...$this->userData($user),
                'holders' => ($holders->get($user->id) ?? collect())->map($holderData)->values(),
            ]),
            'invitations' => $invitations->map(function (Invitation $invitation) use ($invitationRoles, $holderData): array {
                $roles = collect($invitation->role_ids ?? [])
                    ->map(fn (mixed $roleId) => $invitationRoles->get((int) $roleId))
                    ->filter();

                return [
                    ...$this->invitationData($invitation, $roles),
                    'content_creator' => $invitation->contentCreator ? $holderData($invitation->contentCreator) : null,
                ];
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

    /**
     * Withdraws a pending invitation: its emailed link stops working (show/accept only take
     * pending invitations). An invitation that was already accepted cannot be withdrawn.
     */
    public function cancelInvitation(Request $request, Invitation $invitation): JsonResponse
    {
        if ($invitation->status === 'accepted') {
            return response()->json([
                'message' => 'Invitația a fost deja acceptată și nu mai poate fi anulată.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($invitation->status !== 'cancelled') {
            $invitation->forceFill(['status' => 'cancelled'])->save();

            $this->auditLog->record(
                'user.invitation_cancelled',
                'invitation',
                $invitation->id,
                ['email' => $invitation->email],
                $request->user(),
                $request,
            );
        }

        return response()->json([
            'invitation' => $this->invitationData($invitation->fresh()),
        ]);
    }

    /**
     * Cancels several invitations at once. Pending and expired ones are cancelled (their links stop
     * working); accepted ones are skipped with a reason, already cancelled ones are left as they are.
     */
    public function bulkCancelInvitations(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::BULK_DELETE_LIMIT],
            'ids.*' => ['required', 'integer', 'min:1'],
        ]);
        $ids = collect($validated['ids'])->map(fn (mixed $id): int => (int) $id)->unique()->values();

        $result = DB::transaction(function () use ($ids, $request): array {
            $invitations = Invitation::query()->whereKey($ids->all())->lockForUpdate()->get()->keyBy('id');
            $cancelled = [];
            $skipped = [];
            foreach ($ids as $id) {
                $invitation = $invitations->get($id);
                if ($invitation === null) {
                    $skipped[] = ['id' => $id, 'email' => null, 'reason' => 'not_found'];

                    continue;
                }
                if ($invitation->status === 'accepted') {
                    $skipped[] = ['id' => $id, 'email' => $invitation->email, 'reason' => 'accepted'];

                    continue;
                }
                if ($invitation->status !== 'cancelled') {
                    $invitation->forceFill(['status' => 'cancelled'])->save();
                    $this->auditLog->record('user.invitation_cancelled', 'invitation', $invitation->id, ['email' => $invitation->email, 'bulk' => true], $request->user(), $request);
                }
                $cancelled[] = $invitation->id;
            }

            return ['cancelled' => $cancelled, 'skipped' => $skipped];
        });

        return response()->json([
            'cancelled_ids' => $result['cancelled'],
            'skipped' => $result['skipped'],
            'invitations' => Invitation::query()->whereKey($result['cancelled'])->get()
                ->map(fn (Invitation $invitation) => $this->invitationData($invitation))->values(),
        ]);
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
    public function destroy(Request $request, User $user, AccountDeletionService $deletions): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $actor = $request->user();

        $blocker = DB::transaction(function () use ($actor, $user, $validated, $deletions, $request): ?string {
            $this->lockAdministrators();
            $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $blocker = $this->deletionBlocker($actor, $user);

            if ($blocker === null) {
                $this->deleteAccount($actor, $user, $validated['reason'] ?? null, $deletions, $request);
            }

            return $blocker;
        });

        return match ($blocker) {
            null, 'already_deleted' => response()->json([], Response::HTTP_NO_CONTENT),
            'forbidden' => response()->json(['message' => self::DELETION_BLOCKERS['forbidden']], Response::HTTP_FORBIDDEN),
            default => response()->json(['message' => self::DELETION_BLOCKERS[$blocker]], Response::HTTP_UNPROCESSABLE_ENTITY),
        };
    }

    /**
     * Deletes several accounts at once with exactly the same rules and
     * anonymisation as {@see destroy()}. Accounts that may not be deleted are
     * skipped and reported back instead of failing the whole request.
     */
    public function bulkDestroy(Request $request, AccountDeletionService $deletions): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::BULK_DELETE_LIMIT],
            'ids.*' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $actor = $request->user();
        $ids = collect($validated['ids'])
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        $result = DB::transaction(function () use ($actor, $ids, $validated, $deletions, $request): array {
            $this->lockAdministrators();

            $users = User::query()
                ->whereKey($ids->all())
                ->with('roles.permissions')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $deleted = [];
            $skipped = [];

            foreach ($ids as $id) {
                /** @var User|null $user */
                $user = $users->get($id);
                $blocker = $user === null ? 'not_found' : $this->deletionBlocker($actor, $user);

                if ($blocker !== null) {
                    $skipped[] = [
                        'id' => $id,
                        'email' => $blocker === 'not_found' || $blocker === 'already_deleted' ? null : $user?->email,
                        'reason' => $blocker,
                        'message' => self::DELETION_BLOCKERS[$blocker],
                    ];

                    continue;
                }

                $this->deleteAccount($actor, $user, $validated['reason'] ?? null, $deletions, $request, bulk: true);
                $deleted[] = $id;
            }

            return ['deleted_ids' => $deleted, 'skipped' => $skipped];
        });

        return response()->json($result);
    }

    /**
     * Why an account may not be deleted by this actor, or null when it may.
     * Shared by single and bulk deletion so both follow the same rules.
     */
    private function deletionBlocker(User $actor, User $user): ?string
    {
        if ($actor->is($user)) {
            return 'self';
        }

        if ($user->status === AccountDeletionService::STATUS_DELETED) {
            return 'already_deleted';
        }

        if (! $this->canManageUser($actor, $user)) {
            return 'forbidden';
        }

        if ($this->isLastAdministrator($user)) {
            return 'last_admin';
        }

        return null;
    }

    /**
     * Same anonymisation as self-service deletion: personal data and access are
     * wiped, while wallet transactions, purchases and payments stay for the
     * accounting records (they reference the user row).
     */
    private function deleteAccount(
        User $actor,
        User $user,
        ?string $reason,
        AccountDeletionService $deletions,
        Request $request,
        bool $bulk = false,
    ): void {
        $email = $user->email;
        $result = $deletions->delete($user, $reason ?? 'Deleted by an administrator', $request);

        $this->auditLog->record('user.deleted', 'user', $user->id, [
            'email' => $email,
            'forfeited_balance' => $result['forfeited_balance'],
            'currency' => $result['currency'],
            'reason' => $reason,
            ...($bulk ? ['bulk' => true] : []),
        ], $actor, $request);
    }

    /**
     * An administrator is a non-deleted account holding the Admin role. The
     * platform must always keep at least one active one, otherwise nobody can
     * manage roles or users any more.
     */
    private function isLastAdministrator(User $user): bool
    {
        $user->loadMissing('roles');

        if (! $user->roles->contains('name', self::ADMIN_ROLE)) {
            return false;
        }

        return ! $this->administrators()
            ->where('status', 'active')
            ->whereKeyNot($user->getKey())
            ->exists();
    }

    /**
     * Serialises concurrent deletions so two requests cannot each remove one of
     * the last two administrators.
     */
    private function lockAdministrators(): void
    {
        $this->administrators()->lockForUpdate()->pluck('id');
    }

    private function administrators(): Builder
    {
        return User::query()
            ->where('status', '!=', AccountDeletionService::STATUS_DELETED)
            ->whereHas('roles', fn ($query) => $query->where('name', self::ADMIN_ROLE));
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
            ? (string) config('services.frontend.admin_url')
            : (string) config('services.frontend.client_url');

        return rtrim($frontendUrl, '/').'/accept-invite?token='.$plainTextToken;
    }

    /**
     * Nobody can hand out access they do not hold themselves: a user with
     * "users.edit" but not full admin rights must not be able to make anyone
     * (including themselves) an Admin.
     *
     * @param  Collection<int, Role>  $roles
     */
    private function assertCanGrantRoles(User $actor, Collection $roles): void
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
        if (! $this->canManageUser($actor, $target)) {
            abort(response()->json([
                'message' => 'You cannot edit an account that has permissions you do not have.',
            ], Response::HTTP_FORBIDDEN));
        }
    }

    private function canManageUser(User $actor, User $target): bool
    {
        if ($actor->is($target)) {
            return true;
        }

        if ($actor->hasPermission('settings.manage_roles')) {
            return true;
        }

        $actorPermissions = [...$actor->permissionCodes(), ...$this->baselinePermissions()];

        return array_diff($target->permissionCodes(), $actorPermissions) === [];
    }

    /**
     * Permissions every registered viewer gets by default; granting them is
     * never an escalation.
     *
     * @return array<int, string>
     */
    private function baselinePermissions(): array
    {
        return $this->baselinePermissions ??= Role::query()
            ->where('is_default', true)
            ->with('permissions')
            ->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('code'))
            ->unique()
            ->values()
            ->all();
    }
}
