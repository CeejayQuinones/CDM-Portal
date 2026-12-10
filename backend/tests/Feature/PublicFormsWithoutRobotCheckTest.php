<?php

namespace Tests\Feature;

use App\Mail\LoginVerificationCodeMail;
use App\Mail\RegistrationVerificationCodeMail;
use App\Models\LoginOtpChallenge;
use App\Models\Role;
use App\Models\User;
use App\Support\ClientPlatform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The portal uses no human-verification (Cloudflare Turnstile) check. Sign-in relies on the
 * password and, where required, the e-mailed code; the public registration, activation and
 * Registrar-visit forms rely on their per-minute request limits. None of them calls an outside
 * verification service.
 */
class PublicFormsWithoutRobotCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'smtp']);
        Mail::fake();
        Http::preventStrayRequests();
    }

    public function test_student_login_requires_the_emailed_code(): void
    {
        $user = $this->user(Role::STUDENT);

        $this->postJson('/api/login', [
            'username' => $user->username,
            'password' => 'Password123!',
        ])->assertAccepted()
            ->assertJsonPath('data.requires_otp', true)
            ->assertJsonMissingPath('data.token');

        $this->assertSame(1, LoginOtpChallenge::query()->count());
        $this->assertSame(0, $user->tokens()->count());
        Mail::assertSent(LoginVerificationCodeMail::class);
    }

    public function test_invalid_password_creates_no_challenge_or_session(): void
    {
        $user = $this->user(Role::STUDENT);

        $this->postJson('/api/login', [
            'username' => $user->username,
            'password' => 'IncorrectPassword123!',
        ])->assertUnauthorized();

        $this->assertSame(0, LoginOtpChallenge::query()->count());
        $this->assertSame(0, $user->tokens()->count());
        Mail::assertNothingSent();
    }

    public function test_professor_login_issues_a_token_without_an_emailed_code(): void
    {
        $user = $this->user(Role::PROFESSOR);

        $this->postJson('/api/login', [
            'username' => $user->profile->email,
            'password' => 'Password123!',
        ], [ClientPlatform::HEADER => ClientPlatform::WEB])
            ->assertOk()->assertJsonPath('data.user.id', $user->id)
            ->assertJsonStructure(['data' => ['token']]);

        // Professors are website-only: the Android app is refused without a token.
        $this->postJson('/api/login', [
            'username' => $user->profile->email,
            'password' => 'Password123!',
        ], [ClientPlatform::HEADER => ClientPlatform::MOBILE])
            ->assertForbidden()
            ->assertJsonPath('message', 'Professor accounts are available only through the CDM Portal website.');

        $this->assertDatabaseCount('login_otp_challenges', 0);
        $this->assertSame(1, $user->tokens()->count());
        Mail::assertNothingSent();
    }

    public function test_google_handoff_creates_the_emailed_code_step(): void
    {
        $user = $this->user(Role::STUDENT);
        $code = Str::random(64);
        $key = 'google-auth-handoff:'.hash('sha256', $code);
        Cache::put($key, ['user_id' => $user->id, 'client' => ClientPlatform::WEB], now()->addMinute());

        $this->postJson('/api/auth/google/exchange', ['code' => $code])->assertAccepted()
            ->assertJsonPath('data.requires_otp', true)
            ->assertJsonMissingPath('data.token');

        $this->assertFalse(Cache::has($key));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_desktop_staff_login_is_unchanged(): void
    {
        $user = $this->user(Role::REGISTRAR_STAFF);

        $this->postJson('/api/login', [
            'username' => $user->username,
            'password' => 'Password123!',
        ], [ClientPlatform::HEADER => ClientPlatform::DESKTOP])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonStructure(['data' => ['token']]);
    }

    public function test_public_forms_work_without_a_verification_token(): void
    {
        $this->postJson('/api/registration/email-verification/send', [
            'email' => 'new-guest@example.com',
        ])->assertOk();
        Mail::assertSent(RegistrationVerificationCodeMail::class);

        // An unknown Student number answers the same as a known one and sends nothing.
        $this->postJson('/api/student-account/send-code', [
            'student_number' => '26-99999', 'email' => 'someone@example.com',
        ])->assertOk();

        $this->postJson('/api/student-account/visit-requests', [
            'student_number' => '26-99999', 'full_name' => 'Juan Dela Cruz',
            // Visit dates follow the school's day (Manila), not UTC: UTC "today" is a day behind before 8 AM.
            'contact_email' => 'someone@example.com', 'preferred_date' => now('Asia/Manila')->addDay()->toDateString(),
            'preferred_time' => 'morning',
        ])->assertCreated()->assertJsonStructure(['data' => ['reference']]);
    }

    public function test_the_request_limits_still_apply_to_the_visit_form(): void
    {
        $payload = [
            'student_number' => '26-99998', 'full_name' => 'Maria Santos',
            'contact_email' => 'maria@example.com', 'preferred_date' => now('Asia/Manila')->addDay()->toDateString(),
            'preferred_time' => 'afternoon',
        ];
        // The limit follows the student number (and each contact e-mail per day), not the whole network:
        // other students on the same campus address can still send theirs.
        $this->postJson('/api/student-account/visit-requests', $payload)->assertCreated();
        foreach (range(2, 3) as $attempt) {
            $this->postJson('/api/student-account/visit-requests', $payload)->assertOk();
        }
        $this->postJson('/api/student-account/visit-requests', $payload)->assertTooManyRequests();
        $this->postJson('/api/student-account/visit-requests', [...$payload, 'student_number' => '26-99991', 'contact_email' => 'other@example.com'])->assertCreated();
    }

    private function user(string $roleName): User
    {
        $role = Role::firstOrCreate(['role_name' => $roleName]);
        $user = User::factory()->create([
            'role_id' => $role->id,
            'password' => bcrypt('Password123!'),
            'status' => 'active',
        ]);
        $user->profile()->create([
            'first_name' => 'Public',
            'last_name' => 'Forms',
            'gender' => 'Prefer not to say',
            'email' => Str::lower(str_replace(' ', '-', $roleName)).'-'.Str::random(8).'@example.com',
        ]);

        return $user;
    }
}
