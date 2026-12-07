<?php

namespace Tests\Feature;

use App\Mail\LoginVerificationCodeMail;
use App\Mail\RegistrationVerificationCodeMail;
use App\Models\RegistrationEmailVerification;
use App\Models\Role;
use App\Models\User;
use App\Support\ClientPlatform;
use App\Support\SanctumIdleTimeout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_active_user_can_log_in_view_their_profile_and_log_out(): void
    {
        $user = $this->createActiveUser();

        $loginResponse = $this->loginAndCompleteOtp($user, 'web');

        $loginResponse
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.username', $user->username)
            ->assertJsonPath('data.user.is_first_login', true);

        $token = $loginResponse->json('data.token');

        $this->withToken($token)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.username', $user->username)
            ->assertJsonPath('data.role.role_name', Role::GUEST);

        $this->withToken($token)
            ->postJson('/api/logout')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    public function test_a_first_login_password_change_updates_the_password_and_flag(): void
    {
        $user = $this->createActiveUser();

        $token = $this->loginAndCompleteOtp($user, 'web')->json('data.token');

        $this->withToken($token)
            ->postJson('/api/change-password', [
                'current_password' => 'Password123!',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.is_first_login', false);

        $user->refresh();

        $this->assertFalse($user->is_first_login);
        $this->assertTrue(Hash::check('NewPassword123!', $user->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_password_change_revokes_every_active_token_for_the_account(): void
    {
        $user = $this->createActiveUser();
        $first = $this->loginAndCompleteOtp($user, 'web')->assertOk()->json('data.token');
        $second = $this->loginAndCompleteOtp($user, 'web')->assertOk()->json('data.token');

        $this->withToken($first)->postJson('/api/change-password', [
            'current_password' => 'Password123!',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($first)->getJson('/api/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($second)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_login_tokens_expire_after_twenty_four_hours(): void
    {
        $user = $this->createActiveUser();
        $token = $this->loginAndCompleteOtp($user, 'web')->assertOk()->json('data.token');
        $storedToken = PersonalAccessToken::findToken($token);

        $this->assertSame(1440, config('sanctum.expiration'));
        $this->assertNotNull($storedToken?->expires_at);
        $this->withToken($token)->getJson('/api/me')->assertOk();

        // Keep the website idle limit out of the way so this checks only the absolute lifetime.
        config()->set('sanctum.web_idle_timeout', 5000);
        $this->travel(1441)->minutes();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_website_sign_in_ends_after_an_hour_without_use(): void
    {
        $user = $this->createActiveUser();
        $login = $this->loginAndCompleteOtp($user, 'web')->assertOk()->assertJsonPath('data.idle_timeout_minutes', 60);
        $token = $login->json('data.token');

        // Each use restarts the hour, so an active session is never cut off.
        $this->travel(50)->minutes();
        $this->withToken($token)->getJson('/api/me')->assertOk();
        $this->travel(50)->minutes();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertOk();

        // A browser left alone for an hour is signed out, and the token cannot be revived.
        $this->travel(61)->minutes();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    public function test_website_idle_limit_is_configurable_and_does_not_apply_to_desktop_tokens(): void
    {
        config()->set('sanctum.web_idle_timeout', '15');
        $user = $this->createActiveUser();
        $token = $this->loginAndCompleteOtp($user, 'web')->assertOk()->assertJsonPath('data.idle_timeout_minutes', 15)->json('data.token');
        $desktop = $user->createToken('desktop', [ClientPlatform::ability(ClientPlatform::DESKTOP)], now()->addDay())->accessToken;

        $this->travel(16)->minutes();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
        $this->assertFalse(SanctumIdleTimeout::isIdle($desktop->fresh()));
    }

    public function test_cached_expiration_configuration_controls_issued_and_authenticated_tokens(): void
    {
        config()->set('sanctum.expiration', '30');
        $user = $this->createActiveUser();
        $token = $this->loginAndCompleteOtp($user, 'web')->assertOk()->json('data.token');

        $this->assertEqualsWithDelta(30, now()->diffInMinutes(PersonalAccessToken::findToken($token)->expires_at), 0.1);
        $this->withToken($token)->getJson('/api/me')->assertOk();
        $this->travel(31)->minutes();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_invalid_cached_expiration_rejects_issuance_without_changing_account(): void
    {
        $user = $this->createActiveUser();
        config()->set('sanctum.expiration', 'invalid');

        config(['mail.default' => 'smtp']);
        Mail::fake();
        $challenge = $this->postJson('/api/login', [
            'username' => $user->username,
            'password' => 'Password123!',
        ])->assertAccepted();
        $code = null;
        Mail::assertSent(LoginVerificationCodeMail::class, function ($mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });
        $this->postJson('/api/auth/login/otp/verify', [
            'challenge_id' => $challenge->json('data.challenge_id'),
            'code' => $code,
        ])->assertStatus(500);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertNull($user->fresh()->last_login);
    }

    public function test_password_change_rolls_back_when_token_revocation_fails(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite trigger syntax is covered by the isolated SQLite suite.');
        }
        $user = $this->createActiveUser();
        $token = $this->loginAndCompleteOtp($user, 'web')->assertOk()->json('data.token');
        DB::statement("CREATE TRIGGER deny_token_delete BEFORE DELETE ON personal_access_tokens BEGIN SELECT RAISE(ABORT, 'token deletion failed'); END");

        $this->withToken($token)->postJson('/api/change-password', [
            'current_password' => 'Password123!',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertStatus(500);

        $this->assertTrue(Hash::check('Password123!', $user->fresh()->password));
        $this->assertTrue($user->fresh()->is_first_login);
        $this->assertSame(1, $user->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertOk();
    }

    public function test_invalid_credentials_use_the_authentication_error_envelope(): void
    {
        $response = $this->postJson('/api/login', [
            'username' => 'unknown-user',
            'password' => 'Password123!',
        ]);

        $response
            ->assertUnauthorized()
            ->assertExactJson([
                'success' => false,
                'message' => 'Invalid credentials.',
            ]);
    }

    public function test_a_guest_can_register_and_log_in(): void
    {
        $payload = $this->verifiedGuestPayload();
        $registration = $this->postJson('/api/register', $payload);

        $registration
            ->assertCreated()
            ->assertJsonPath('data.user.username', 'guest-user')
            ->assertJsonPath('data.user.role.role_name', Role::GUEST)
            ->assertJsonPath('data.user.profile.email', 'guest@example.com');

        $this->assertNotNull(
            RegistrationEmailVerification::query()->where('email', 'guest@example.com')->value('consumed_at'),
        );

        $registered = User::query()->where('username', 'guest-user')->firstOrFail();
        $this->loginAndCompleteOtp($registered, 'web')
            ->assertOk()
            ->assertJsonPath('data.user.role.role_name', Role::GUEST);
    }

    public function test_registration_email_codes_are_hashed_expiring_and_single_use(): void
    {
        config(['mail.default' => 'smtp']);
        Mail::fake();

        $this->postJson('/api/registration/email-verification/send', [
            'email' => 'verify@example.com',
        ])
            ->assertOk()
            ->assertJsonMissingPath('data.code')
            ->assertJsonMissingPath('code');

        $code = null;
        Mail::assertSent(RegistrationVerificationCodeMail::class, function ($mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        $record = RegistrationEmailVerification::query()->where('email', 'verify@example.com')->firstOrFail();
        $this->assertNotSame($code, $record->code_hash);
        $this->assertTrue(Hash::check($code, $record->code_hash));
        $this->assertTrue($record->expires_at->isFuture());

        $this->postJson('/api/registration/email-verification/verify', [
            'email' => 'verify@example.com',
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonStructure(['data' => ['verification_token']]);

        $this->postJson('/api/registration/email-verification/verify', [
            'email' => 'verify@example.com',
            'code' => $code,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');
    }

    public function test_registration_requires_terms_acceptance_and_verified_email(): void
    {
        $payload = $this->verifiedGuestPayload(['terms_accepted' => false]);

        $this->postJson('/api/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('terms_accepted');

        $payload['terms_accepted'] = true;
        unset($payload['email_verification_token']);

        $this->postJson('/api/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email_verification_token');
    }

    public function test_email_verification_reports_when_delivery_is_not_configured(): void
    {
        config(['mail.default' => 'log']);

        $this->postJson('/api/registration/email-verification/send', [
            'email' => 'guest@example.com',
        ])
            ->assertStatus(503)
            ->assertJsonPath('success', false);
    }

    public function test_guest_registration_returns_validation_errors_for_duplicate_identity_fields(): void
    {
        $user = $this->createActiveUser();
        $user->profile()->update([
            'first_name' => 'Existing',
            'last_name' => 'User',
            'gender' => 'Prefer not to say',
            'email' => 'existing@example.com',
        ]);

        $this->postJson('/api/register', [
            'username' => $user->username,
            'email' => 'existing@example.com',
            'password' => 'short',
            'password_confirmation' => 'mismatch',
            'first_name' => '',
            'last_name' => '',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['username', 'email', 'password', 'first_name', 'last_name', 'gender']);
    }

    private function createActiveUser(): User
    {
        $role = Role::query()->firstOrCreate([
            'role_name' => Role::GUEST,
        ], [
            'description' => 'Guest role for authentication tests.',
        ]);

        $user = User::factory()->create([
            'role_id' => $role->id,
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'is_first_login' => true,
        ]);
        $user->profile()->create([
            'first_name' => 'Authentication',
            'last_name' => 'User',
            'gender' => 'Prefer not to say',
            'email' => 'auth-'.$user->id.'@example.com',
        ]);

        return $user->fresh('profile');
    }

    /** @param array<string, mixed> $overrides */
    private function verifiedGuestPayload(array $overrides = []): array
    {
        config(['mail.default' => 'smtp']);
        Mail::fake();

        $email = $overrides['email'] ?? 'guest@example.com';
        $this->postJson('/api/registration/email-verification/send', ['email' => $email])->assertOk();

        $code = null;
        Mail::assertSent(RegistrationVerificationCodeMail::class, function ($mail) use (&$code, $email): bool {
            if (! $mail->hasTo($email)) {
                return false;
            }

            $code = $mail->code;

            return true;
        });

        $token = $this->postJson('/api/registration/email-verification/verify', [
            'email' => $email,
            'code' => $code,
        ])->assertOk()->json('data.verification_token');

        return array_merge([
            'username' => 'guest-user',
            'email' => $email,
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'first_name' => 'Guest',
            'last_name' => 'User',
            'gender' => 'Prefer not to say',
            'birth_date' => '2000-01-15',
            'contact_number' => '09171234567',
            'address' => '1 Main Street, Barangay San Jose, Montalban, Rizal',
            'terms_accepted' => true,
            'email_verification_token' => $token,
        ], $overrides);
    }
}
