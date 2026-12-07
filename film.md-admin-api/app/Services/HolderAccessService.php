<?php

namespace App\Services;

use App\Mail\UserInvitationMail;
use App\Models\ContentCreator;
use App\Models\Invitation;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The login account of a titular (producer portal), in one place for every screen:
 *  - invite: an account that does not exist yet gets an emailed invitation with the Producer role,
 *    tied to the titular, so accepting it links the new account to it;
 *    an email that already has an account is linked right away instead;
 *  - link / unlink an existing account; resend or cancel a pending invitation.
 * A linked account sees only the titular's films and reports (ContentScope + reporting scope).
 */
class HolderAccessService
{
    public const INVITATION_HOURS = 72;

    /** The role of a titular's login (admin: own films only; storefront: like a client). */
    public const PRODUCER_ROLE = Role::TITULAR;

    public function __construct(protected AuditLogService $auditLog) {}

    /**
     * @return array{mode: 'invited'|'linked', invitation: ?Invitation, user: ?User, accept_url: ?string}
     */
    public function invite(ContentCreator $holder, string $email, ?string $name, User $actor): array
    {
        $email = strtolower(trim($email));
        if ($holder->user_id !== null) {
            throw ValidationException::withMessages(['email' => ['Titularul are deja un cont legat. Dezleagă-l întâi ca să inviți altă persoană.']]);
        }
        $existing = User::query()->whereRaw('LOWER(email) = ?', [$email])->where('status', '!=', AccountDeletionService::STATUS_DELETED)->first();
        if ($existing !== null) {
            $this->link($holder, $existing, $actor);

            return ['mode' => 'linked', 'invitation' => null, 'user' => $existing->fresh(), 'accept_url' => null];
        }

        $producerRoleId = Role::query()->where('name', self::PRODUCER_ROLE)->value('id');
        if ($producerRoleId === null) {
            throw ValidationException::withMessages(['email' => ['Rolul Producer nu există; nu pot trimite invitația.']]);
        }

        [$invitation, $plainToken] = DB::transaction(function () use ($holder, $email, $name, $actor, $producerRoleId): array {
            $this->cancelPendingInvitations($holder, $actor, 'replaced');
            $plainToken = Str::random(64);
            $invitation = Invitation::query()->create([
                'email' => $email,
                'name' => $name ?: $holder->name,
                'token_hash' => hash('sha256', $plainToken),
                'role_ids' => [$producerRoleId],
                // The titular's films come from the titular itself (they follow later changes).
                'assigned_content_ids' => [],
                'status' => 'pending',
                'invited_by' => $actor->id,
                'content_creator_id' => $holder->id,
                'expires_at' => now()->addHours(self::INVITATION_HOURS),
            ]);
            if ($holder->email === null) {
                $holder->forceFill(['email' => $email])->save();
            }

            return [$invitation, $plainToken];
        });

        $acceptUrl = rtrim((string) config('services.frontend.admin_url'), '/').'/accept-invite?token='.$plainToken;
        Mail::to($invitation->email)->send(new UserInvitationMail(
            appName: config('app.name'),
            inviteeName: $invitation->name,
            inviterName: $actor->name,
            acceptUrl: $acceptUrl,
            expiresAt: $invitation->expires_at,
            roleNames: [self::PRODUCER_ROLE],
        ));
        $this->auditLog->record('content_creator.access_invited', 'content_creator', $holder->id, ['email' => $email, 'invitation_id' => $invitation->id], $actor);

        return ['mode' => 'invited', 'invitation' => $invitation, 'user' => null, 'accept_url' => $acceptUrl];
    }

    /** A new invitation (new link) to the address of the pending one; the old link stops working. */
    public function resend(ContentCreator $holder, User $actor): array
    {
        $pending = $this->pendingInvitation($holder, includeExpired: true);
        if ($pending === null) {
            throw ValidationException::withMessages(['invitation' => ['Titularul nu are o invitație de retrimis.']]);
        }

        return $this->invite($holder, $pending->email, $pending->name, $actor);
    }

    public function link(ContentCreator $holder, User $user, ?User $actor = null): void
    {
        if ($user->status === AccountDeletionService::STATUS_DELETED) {
            throw ValidationException::withMessages(['user_id' => ['Contul a fost șters și nu poate fi legat.']]);
        }
        DB::transaction(function () use ($holder, $user, $actor): void {
            $previous = $holder->user_id !== null && (int) $holder->user_id !== $user->id ? User::query()->find($holder->user_id) : null;
            $holder->forceFill(['user_id' => $user->id])->save();
            $this->grantProducer($user);
            $this->cancelPendingInvitations($holder, $actor, 'linked');
            if ($previous !== null) {
                $this->revokeProducerIfUnused($previous);
            }
        });
        $this->auditLog->record('content_creator.access_linked', 'content_creator', $holder->id, ['user_id' => $user->id], $actor);
    }

    /** The account stays; it only loses access to this titular (and the Producer role if it was its only one). */
    public function unlink(ContentCreator $holder, ?User $actor = null): void
    {
        DB::transaction(function () use ($holder, $actor): void {
            $user = $holder->user_id !== null ? User::query()->find($holder->user_id) : null;
            $holder->forceFill(['user_id' => null])->save();
            $this->cancelPendingInvitations($holder, $actor, 'unlinked');
            if ($user !== null) {
                $this->revokeProducerIfUnused($user);
            }
        });
        $this->auditLog->record('content_creator.access_unlinked', 'content_creator', $holder->id, [], $actor);
    }

    /** Called when an invitation is accepted: the titular it was sent for, else one waiting for that email. */
    public function linkAcceptedInvitation(Invitation $invitation, User $user): void
    {
        $holder = $invitation->content_creator_id !== null
            ? ContentCreator::query()->find($invitation->content_creator_id)
            : ContentCreator::query()->whereNull('user_id')->whereRaw('LOWER(email) = ?', [strtolower($invitation->email)])->first();
        if ($holder === null || ($holder->user_id !== null && (int) $holder->user_id !== $user->id)) {
            return;
        }
        $holder->forceFill(['user_id' => $user->id])->save();
        $this->grantProducer($user);
    }

    public function pendingInvitation(ContentCreator $holder, bool $includeExpired = false): ?Invitation
    {
        return Invitation::query()->where('content_creator_id', $holder->id)->where('status', 'pending')
            ->when(! $includeExpired, fn ($q) => $q->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->latest('id')->first();
    }

    /** @return array{user: ?array<string, mixed>, invitation: ?array<string, mixed>} */
    public function accessData(ContentCreator $holder, ?Invitation $pending = null): array
    {
        $user = $holder->relationLoaded('user') ? $holder->user : $holder->user()->first();
        $pending ??= $user === null ? $this->pendingInvitation($holder, includeExpired: true) : null;

        return [
            'user' => $user ? [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'status' => $user->status,
                'last_seen_at' => $user->last_seen_at?->toIso8601String(),
            ] : null,
            'invitation' => $pending ? [
                'id' => $pending->id, 'email' => $pending->email, 'created_at' => $pending->created_at?->toIso8601String(),
                'expires_at' => $pending->expires_at?->toIso8601String(), 'is_expired' => $pending->isExpired(),
            ] : null,
        ];
    }

    protected function cancelPendingInvitations(ContentCreator $holder, ?User $actor, string $reason): void
    {
        Invitation::query()->where('content_creator_id', $holder->id)->where('status', 'pending')->get()
            ->each(function (Invitation $invitation) use ($actor, $reason): void {
                $invitation->forceFill(['status' => 'cancelled'])->save();
                $this->auditLog->record('user.invitation_cancelled', 'invitation', $invitation->id, ['email' => $invitation->email, 'reason' => $reason], $actor);
            });
    }

    protected function grantProducer(User $user): void
    {
        $user->loadMissing('roles.permissions');
        if ($user->hasAdminPanelAccess() && $user->hasPermission('content.scope_assigned') && $user->hasPermission('content.view_financials')) {
            return;
        }
        $producerRoleId = Role::query()->where('name', self::PRODUCER_ROLE)->value('id');
        if ($producerRoleId !== null && ! $user->roles->contains('id', $producerRoleId)) {
            $user->syncRoleIds([...$user->roles->pluck('id')->all(), $producerRoleId]);
        }
    }

    protected function revokeProducerIfUnused(User $user): void
    {
        if (ContentCreator::query()->where('user_id', $user->id)->exists()) {
            return;
        }
        $user->loadMissing('roles');
        $producerRoleId = Role::query()->where('name', self::PRODUCER_ROLE)->value('id');
        $others = $user->roles->pluck('id')->reject(fn ($id) => (int) $id === (int) $producerRoleId)->values()->all();
        // Never leave an account without any role: the Producer role then stays (with no titular, it sees nothing).
        if ($others !== [] && count($others) !== $user->roles->count()) {
            $user->syncRoleIds($others);
        }
    }
}
