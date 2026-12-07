<?php

namespace Tests\Feature\Api;

use App\Mail\RegistrationVerificationCodeMail;
use App\Models\EmailVerificationCode;
use App\Models\PersonalAccessToken;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccessControlSeeder::class);
    }

    public function test_viewer_can_register_through_the_api(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Viewer User',
            'email' => 'viewer@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertAccepted()
            ->assertJsonPath('email', 'viewer@example.com');

        $pendingUser = User::query()->where('email', 'viewer@example.com')->firstOrFail();
        $verification = EmailVerificationCode::query()
            ->where('user_id', $pendingUser->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertNotNull($verification->token_hash);

        Mail::assertSent(RegistrationVerificationCodeMail::class, function (RegistrationVerificationCodeMail $mail): bool {
            return $mail->user->email === 'viewer@example.com'
                && preg_match('/^\d{6}$/', $mail->code) === 1;
        });

        $this->assertDatabaseHas('users', [
            'email' => 'viewer@example.com',
            'status' => 'pending_verification',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'viewer@example.com',
            'password' => 'password',
            'app' => 'client',
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Confirm your email with the verification code we sent before logging in.');

        /** @var RegistrationVerificationCodeMail $sentMail */
        $sentMail = collect(Mail::sent(RegistrationVerificationCodeMail::class))->first();
        $mailHtml = $sentMail->locale('ro')->render();

        $this->assertStringContainsString('Confirmă contul', $mailHtml);
        $this->assertStringContainsString('white-space:nowrap', $mailHtml);
        $this->assertStringContainsString($sentMail->verificationUrl, $mailHtml);

        $verifyResponse = $this->postJson('/api/v1/auth/register/verify', [
            'email' => 'viewer@example.com',
            'code' => $sentMail->code,
        ]);

        $verifyResponse
            ->assertCreated()
            ->assertJsonPath('user.email', 'viewer@example.com')
            ->assertJsonPath('user.roles.0.name', 'Client')
            ->assertJsonPath('user.wallet.balance_amount', 20)
            ->assertJsonCount(1, 'user.profiles');

        $this->assertDatabaseHas('users', [
            'email' => 'viewer@example.com',
            'status' => 'active',
        ]);

        $this->assertNotNull($verification->fresh()->consumed_at);
    }

    public function test_registration_corrects_a_popular_email_provider_typo_before_validation(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Typo User',
            'email' => 'typo@gmal.con',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])
            ->assertAccepted()
            ->assertJsonPath('email', 'typo@gmail.com');

        $this->assertDatabaseHas('users', [
            'email' => 'typo@gmail.com',
            'status' => 'pending_verification',
        ]);

        Mail::assertSent(RegistrationVerificationCodeMail::class, function (RegistrationVerificationCodeMail $mail): bool {
            return $mail->user->email === 'typo@gmail.com';
        });
    }

    public function test_registration_can_be_confirmed_once_through_the_email_link(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Viewer User',
            'email' => 'viewer@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'preferred_locale' => 'ro',
        ])->assertAccepted();

        /** @var RegistrationVerificationCodeMail $sentMail */
        $sentMail = collect(Mail::sent(RegistrationVerificationCodeMail::class))->first();
        $confirmationPath = (string) parse_url($sentMail->verificationUrl, PHP_URL_PATH);

        $this->get($confirmationPath)
            ->assertRedirect('http://localhost:5173/registration-confirmed?status=success');

        $this->assertDatabaseHas('users', [
            'email' => 'viewer@example.com',
            'status' => 'active',
        ]);

        $this->get($confirmationPath)
            ->assertRedirect('http://localhost:5173/registration-confirmed?status=invalid');

        $this->postJson('/api/v1/auth/register/verify', [
            'email' => 'viewer@example.com',
            'code' => $sentMail->code,
        ])->assertUnprocessable();
    }

    public function test_invalid_and_expired_registration_codes_are_rejected(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Viewer User',
            'email' => 'viewer@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertAccepted();

        /** @var RegistrationVerificationCodeMail $sentMail */
        $sentMail = collect(Mail::sent(RegistrationVerificationCodeMail::class))->first();

        $this->postJson('/api/v1/auth/register/verify', [
            'email' => 'viewer@example.com',
            'code' => $sentMail->code === '000000' ? '111111' : '000000',
        ])->assertUnprocessable();

        EmailVerificationCode::query()->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/v1/auth/register/verify', [
            'email' => 'viewer@example.com',
            'code' => $sentMail->code,
        ])->assertUnprocessable();
    }

    public function test_pending_registration_can_resend_confirmation_code(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Viewer User',
            'email' => 'viewer@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertAccepted();

        /** @var RegistrationVerificationCodeMail $firstMail */
        $firstMail = collect(Mail::sent(RegistrationVerificationCodeMail::class))->first();

        $this->postJson('/api/v1/auth/register/resend', [
            'email' => 'viewer@example.com',
        ])
            ->assertOk()
            ->assertJsonPath('email', 'viewer@example.com');

        Mail::assertSent(RegistrationVerificationCodeMail::class, 2);

        /** @var RegistrationVerificationCodeMail $secondMail */
        $secondMail = collect(Mail::sent(RegistrationVerificationCodeMail::class))->last();

        $this->assertNotSame($firstMail->code, $secondMail->code);
    }

    public function test_admin_login_returns_a_bearer_token_and_me_payload(): void
    {
        Mail::fake();

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@filmoteca.md',
            'password' => 'password',
            'app' => 'admin',
        ]);

        $loginResponse
            ->assertAccepted()
            ->assertJsonPath('next_step', 'email_code');

        $code = collect(Mail::sent(\App\Mail\LoginCodeMail::class))->last()->code;

        $verifyResponse = $this->postJson('/api/v1/auth/login/verify', [
            'challenge_token' => $loginResponse->json('challenge_token'),
            'code' => $code,
        ])->assertOk()
            ->assertJsonPath('user.admin_panel_access', true);

        $token = $verifyResponse->json('token');

        $this->assertNotEmpty($token);
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$token,
        ])->assertOk()
            ->assertJsonPath('user.email', 'admin@filmoteca.md')
            ->assertJsonPath('user.roles.0.name', 'Administrator');
    }

    public function test_admin_can_invite_a_user_with_roles(): void
    {
        $admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        $viewerRole = Role::query()->where('name', 'Client')->firstOrFail();
        [$tokenModel, $plainToken] = PersonalAccessToken::issue($admin, 'test-admin');

        $response = $this->postJson('/api/v1/admin/users/invite', [
            'email' => 'invited@example.com',
            'name' => 'Invited User',
            'role_ids' => [$viewerRole->id],
            'expires_in_hours' => 24,
        ], [
            'Authorization' => 'Bearer '.$plainToken,
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('invitation.email', 'invited@example.com')
            ->assertJsonPath('invitation.role_names.0', 'Client');

        $this->assertDatabaseHas('invitations', [
            'email' => 'invited@example.com',
            'status' => 'pending',
        ]);
    }
    public function test_admin_can_cancel_a_pending_invitation_and_its_link_stops_working(): void
    {
        $admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        $viewerRole = Role::query()->where('name', 'Client')->firstOrFail();
        [, $plainToken] = PersonalAccessToken::issue($admin, 'test-admin');
        $headers = ['Authorization' => 'Bearer '.$plainToken];

        $acceptUrl = $this->postJson('/api/v1/admin/users/invite', [
            'email' => 'cancel-me@example.com',
            'role_ids' => [$viewerRole->id],
            'expires_in_hours' => 24,
        ], $headers)->assertCreated()->json('accept_url');
        $inviteToken = (string) str($acceptUrl)->after('token=');
        $invitationId = \App\Models\Invitation::query()->where('email', 'cancel-me@example.com')->value('id');

        $this->getJson('/api/v1/invites/'.$inviteToken)->assertOk();

        $this->postJson("/api/v1/admin/invitations/{$invitationId}/cancel", [], $headers)
            ->assertOk()
            ->assertJsonPath('invitation.status', 'cancelled');

        $this->getJson('/api/v1/invites/'.$inviteToken)->assertNotFound();
        $this->postJson('/api/v1/invites/'.$inviteToken.'/accept', [
            'name' => 'Too Late',
            'password' => 'Str0ng!Passw0rd#',
            'password_confirmation' => 'Str0ng!Passw0rd#',
        ])->assertNotFound();
        $this->assertDatabaseMissing('users', ['email' => 'cancel-me@example.com']);
    }

    public function test_admin_can_cancel_several_invitations_at_once_and_accepted_ones_are_skipped(): void
    {
        $admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        [, $plainToken] = PersonalAccessToken::issue($admin, 'test-admin');
        $make = fn (string $email, string $status, string $expires) => \App\Models\Invitation::query()->create([
            'email' => $email, 'token_hash' => hash('sha256', $email), 'role_ids' => [], 'status' => $status,
            'invited_by' => $admin->id, 'expires_at' => now()->modify($expires), 'accepted_at' => $status === 'accepted' ? now() : null,
        ]);
        $pending = $make('pending@example.com', 'pending', '+1 day');
        $expired = $make('expired@example.com', 'pending', '-1 day');
        $accepted = $make('accepted@example.com', 'accepted', '+1 day');
        $cancelled = $make('cancelled@example.com', 'cancelled', '+1 day');

        $this->postJson('/api/v1/admin/invitations/bulk-cancel', ['ids' => [$pending->id, $expired->id, $accepted->id, $cancelled->id, 999999]], ['Authorization' => 'Bearer '.$plainToken])
            ->assertOk()
            ->assertJsonPath('cancelled_ids', [$pending->id, $expired->id, $cancelled->id])
            ->assertJsonPath('skipped.0.reason', 'accepted')
            ->assertJsonPath('skipped.1.reason', 'not_found')
            ->assertJsonPath('invitations.0.status', 'cancelled');

        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->assertSame('cancelled', $expired->fresh()->status);
        $this->assertSame('accepted', $accepted->fresh()->status);
    }

    public function test_an_accepted_invitation_cannot_be_cancelled(): void
    {
        $admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        [, $plainToken] = PersonalAccessToken::issue($admin, 'test-admin');
        $invitation = \App\Models\Invitation::query()->create([
            'email' => 'done@example.com',
            'token_hash' => hash('sha256', 'accepted-token'),
            'role_ids' => [],
            'status' => 'accepted',
            'invited_by' => $admin->id,
            'expires_at' => now()->addDay(),
            'accepted_at' => now(),
        ]);

        $this->postJson("/api/v1/admin/invitations/{$invitation->id}/cancel", [], ['Authorization' => 'Bearer '.$plainToken])
            ->assertUnprocessable();
        $this->assertSame('accepted', $invitation->fresh()->status);
    }
}
