<?php

namespace Tests\Feature;

use App\Mail\PasswordResetCodeMail;
use App\Models\Role;
use App\Models\User;
use App\Services\PasswordResetService;
use App\Support\ClientPlatform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** "Forgot password?" on the website: emailed code, new password, signed out everywhere, nothing revealed. */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const WEB = [ClientPlatform::HEADER => ClientPlatform::WEB];

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'smtp']);
        Mail::fake();
    }

    public function test_an_applicant_resets_with_the_emailed_code_and_is_signed_out_everywhere(): void
    {
        $user = $this->user(Role::GUEST);
        $user->createToken('old session', ['client:web']);

        $this->forgot($user->username)->assertStatus(202)->assertJsonPath('message', PasswordResetService::GENERIC_SENT);
        $code = $this->sentCode($user);

        $this->postJson('/api/password/reset', ['identifier' => $user->username, 'code' => $code, 'password' => 'BrandNew123!', 'password_confirmation' => 'BrandNew123!'], self::WEB)
            ->assertOk()->assertJsonPath('message', 'Your password was changed. Sign in with your new password.');

        $this->assertTrue(Hash::check('BrandNew123!', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        // The code works once.
        $this->postJson('/api/password/reset', ['identifier' => $user->username, 'code' => $code, 'password' => 'Another123!', 'password_confirmation' => 'Another123!'], self::WEB)
            ->assertUnprocessable()->assertJsonPath('errors.code.0', PasswordResetService::INVALID_CODE);
    }

    public function test_a_professor_resets_with_their_school_email(): void
    {
        $user = $this->user(Role::PROFESSOR);

        $this->forgot(strtoupper($user->profile->email))->assertStatus(202);
        $code = $this->sentCode($user);
        $this->postJson('/api/password/reset', ['identifier' => $user->profile->email, 'code' => $code, 'password' => 'Faculty123!', 'password_confirmation' => 'Faculty123!'], self::WEB)->assertOk();

        $this->assertTrue(Hash::check('Faculty123!', $user->fresh()->password));
    }

    public function test_unknown_staff_and_inactive_accounts_get_the_same_answer_and_no_email(): void
    {
        $registrar = $this->user(Role::REGISTRAR_STAFF);
        $admin = $this->user(Role::ADMIN);
        $inactive = $this->user(Role::GUEST, 'inactive');

        foreach (['nobody-here', $registrar->username, $admin->username, $inactive->username] as $identifier) {
            $this->forgot($identifier)->assertStatus(202)->assertJsonPath('message', PasswordResetService::GENERIC_SENT);
        }

        Mail::assertNothingSent();
        $this->postJson('/api/password/reset', ['identifier' => $registrar->username, 'code' => '123456', 'password' => 'Takeover123!', 'password_confirmation' => 'Takeover123!'], self::WEB)
            ->assertUnprocessable();
        $this->assertTrue(Hash::check('Password123!', $registrar->fresh()->password));
    }

    public function test_five_wrong_codes_end_the_code_and_a_quick_repeat_request_sends_nothing_new(): void
    {
        $user = $this->user(Role::GUEST);
        $this->forgot($user->username)->assertStatus(202);
        $this->forgot($user->username)->assertStatus(202);
        Mail::assertSent(PasswordResetCodeMail::class, 1);
        $code = $this->sentCode($user);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < PasswordResetService::MAX_ATTEMPTS; $i++) {
            $this->postJson('/api/password/reset', ['identifier' => $user->username, 'code' => $wrong, 'password' => 'BrandNew123!', 'password_confirmation' => 'BrandNew123!'], self::WEB)->assertUnprocessable();
        }
        $this->postJson('/api/password/reset', ['identifier' => $user->username, 'code' => $code, 'password' => 'BrandNew123!', 'password_confirmation' => 'BrandNew123!'], self::WEB)
            ->assertUnprocessable();
        $this->assertTrue(Hash::check('Password123!', $user->fresh()->password));
    }

    public function test_password_rules_still_apply_and_the_code_expires(): void
    {
        $user = $this->user(Role::GUEST);
        $this->forgot($user->username);
        $code = $this->sentCode($user);

        $this->postJson('/api/password/reset', ['identifier' => $user->username, 'code' => $code, 'password' => 'short', 'password_confirmation' => 'short'], self::WEB)
            ->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->travel(PasswordResetService::CODE_TTL_MINUTES + 1)->minutes();
        $this->postJson('/api/password/reset', ['identifier' => $user->username, 'code' => $code, 'password' => 'BrandNew123!', 'password_confirmation' => 'BrandNew123!'], self::WEB)
            ->assertUnprocessable()->assertJsonPath('errors.code.0', PasswordResetService::INVALID_CODE);
    }

    public function test_only_the_website_offers_password_reset_and_it_needs_real_email_delivery(): void
    {
        $user = $this->user(Role::GUEST);
        foreach ([ClientPlatform::MOBILE, ClientPlatform::DESKTOP] as $client) {
            $this->postJson('/api/password/forgot', ['identifier' => $user->username], [ClientPlatform::HEADER => $client])
                ->assertForbidden()->assertJsonPath('message', 'Reset your password on the CDM Portal website.');
        }

        config(['mail.default' => 'log']);
        $this->forgot($user->username)->assertStatus(503);
        Mail::assertNothingSent();
    }

    private function forgot(string $identifier): TestResponse
    {
        return $this->postJson('/api/password/forgot', ['identifier' => $identifier], self::WEB);
    }

    private function sentCode(User $user): string
    {
        $code = null;
        Mail::assertSent(PasswordResetCodeMail::class, function (PasswordResetCodeMail $mail) use ($user, &$code): bool {
            $code = $mail->code;

            return $mail->hasTo($user->profile->email);
        });

        return (string) $code;
    }

    private function user(string $roleName, string $status = 'active'): User
    {
        $role = Role::query()->firstOrCreate(['role_name' => $roleName]);
        $user = User::factory()->create(['role_id' => $role->id, 'password' => Hash::make('Password123!'), 'status' => $status]);
        $user->profile()->create(['first_name' => 'Reset', 'last_name' => 'User', 'gender' => 'Prefer not to say', 'email' => 'reset-'.$user->id.'@example.com']);

        return $user->fresh(['profile', 'role']);
    }
}
