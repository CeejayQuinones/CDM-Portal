<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

class PublicFormLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        // Any answer except 429: these requests are meant to fail validation or sign-in, not the limit.
        TestResponse::macro('assertNotThrottled', function () {
            Assert::assertNotSame(429, $this->status(), 'The request was rate limited.');

            return $this;
        });
    }

    private function fromClassroom(): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20']);
    }

    public function test_many_people_on_one_network_can_sign_in_without_blocking_each_other(): void
    {
        // Before, the sixth sign-in from one address got "Too Many Attempts" whoever it was.
        foreach (range(1, 12) as $person) {
            $this->fromClassroom()->postJson('/api/login', ['username' => "tester{$person}", 'password' => 'not-the-password'])
                ->assertNotThrottled();
        }
    }

    public function test_sign_in_activation_and_registration_do_not_share_one_counter(): void
    {
        foreach (range(1, 3) as $person) {
            $this->fromClassroom()->postJson('/api/login', ['username' => "student{$person}", 'password' => 'wrong'])->assertNotThrottled();
            $this->fromClassroom()->postJson('/api/student-account/send-code', ['student_number' => "26-9900{$person}", 'email' => "s{$person}@example.test"])->assertNotThrottled();
            $this->fromClassroom()->postJson('/api/registration/email-verification/send', ['email' => "guest{$person}@example.test"])->assertNotThrottled();
        }
    }

    public function test_guessing_one_accounts_password_is_still_stopped(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->fromClassroom()->postJson('/api/login', ['username' => 'registrar', 'password' => "guess{$attempt}"])->assertNotThrottled();
        }
        $this->fromClassroom()->postJson('/api/login', ['username' => 'registrar', 'password' => 'guess6'])->assertStatus(429);

        // Moving to other addresses only buys the rest of the 10-per-minute account allowance (the
        // blocked sixth try above is not counted).
        foreach (range(1, 5) as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$attempt}"])
                ->postJson('/api/login', ['username' => 'REGISTRAR ', 'password' => "other{$attempt}"]);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
            ->postJson('/api/login', ['username' => 'registrar', 'password' => 'last'])->assertStatus(429);
    }

    public function test_one_address_cannot_be_flooded_with_visit_e_mails(): void
    {
        $visit = fn (string $number, string $email) => ['student_number' => $number, 'full_name' => 'Test Student', 'contact_email' => $email,
            'preferred_date' => now('Asia/Manila')->addDay()->toDateString(), 'preferred_time' => 'morning'];

        // Rejected forms send no mail, so they do not use up the address's daily allowance.
        foreach (range(1, 6) as $request) {
            $this->withServerVariables(['REMOTE_ADDR' => "192.0.2.{$request}"])
                ->postJson('/api/student-account/visit-requests', ['student_number' => "26-7700{$request}", 'contact_email' => 'someone@example.test'])
                ->assertUnprocessable();
        }
        foreach (range(1, 5) as $request) {
            $this->withServerVariables(['REMOTE_ADDR' => "192.0.2.{$request}"])
                ->postJson('/api/student-account/visit-requests', $visit("26-8800{$request}", 'Someone@Example.test'))
                ->assertCreated();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->postJson('/api/student-account/visit-requests', $visit('26-88009', 'someone@example.test'))
            ->assertStatus(429);
    }

    public function test_a_list_sent_instead_of_text_is_a_validation_error_not_a_server_error(): void
    {
        $this->postJson('/api/login', ['username' => ['registrar'], 'password' => 'x'])->assertUnprocessable();
        $this->postJson('/api/student-account/visit-requests', ['student_number' => ['26-1'], 'contact_email' => ['a@example.test']])->assertUnprocessable();
    }
}
