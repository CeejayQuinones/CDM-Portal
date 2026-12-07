<?php

namespace Tests\Feature;

use App\Mail\RegistrationVerificationCodeMail;
use App\Mail\StudentAccountVisitMail;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentAccountVisitRequest;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\StudentAccountVisitService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudentAccountVisitTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private User $registrar;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'smtp']);
        Mail::fake();
        $this->registrar = $this->user(Role::REGISTRAR_STAFF);
        $this->token = $this->registrar->createToken('registrar', ['client:desktop'])->plainTextToken;
    }

    public function test_request_emails_the_reference_and_a_repeat_recovers_it_instead_of_duplicating(): void
    {
        $payload = $this->payload('26-90001', 'new@example.test');
        $first = $this->fromNewAddress()->postJson('/api/student-account/visit-requests', $payload)->assertCreated()
            ->assertJsonPath('data.status', 'requested')
            ->assertJsonMissingPath('data.contact_email');
        $reference = $first->json('data.reference');
        $this->assertSame(StudentAccountVisitService::shortCode($reference), $first->json('data.short_code'));
        Mail::assertSent(StudentAccountVisitMail::class, fn (StudentAccountVisitMail $mail) => $mail->hasTo('new@example.test')
            && $mail->event === 'requested' && str_contains($mail->checkUrl, '#/login?visit='.$reference));

        // Lost the reference: asking again returns the same open request and e-mails it again.
        $this->fromNewAddress()->postJson('/api/student-account/visit-requests', [...$payload, 'contact_email' => 'NEW@example.test '])->assertOk()
            ->assertJsonPath('data.reference', $reference);
        $this->assertDatabaseCount('student_account_visit_requests', 1);
        Mail::assertSent(StudentAccountVisitMail::class, 2);

        $this->getJson('/api/student-account/visit-requests/'.$reference)->assertOk()
            ->assertJsonPath('data.full_name', 'Juan Dela Cruz')
            ->assertJsonPath('data.is_today', false)
            ->assertJsonMissingPath('data.contact_email');
        $this->getJson('/api/registrar/student-account/visit-requests')->assertUnauthorized();
    }

    public function test_dates_follow_the_school_day_not_the_server_day(): void
    {
        // 07:00 in Manila is still the previous day in UTC.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 07:00', 'Asia/Manila'));
        try {
            $this->fromNewAddress()->postJson('/api/student-account/visit-requests', $this->payload('26-90002', 'a@example.test', '2026-12-08'))
                ->assertUnprocessable()->assertJsonValidationErrors('preferred_date');
            $reference = $this->fromNewAddress()->postJson('/api/student-account/visit-requests', $this->payload('26-90002', 'a@example.test', '2026-12-09'))
                ->assertCreated()->json('data.reference');
            $this->stepUp();
            $this->registrarPatch($reference, ['status' => 'scheduled', 'scheduled_date' => '2026-12-07', 'scheduled_time' => '09:00'])
                ->assertUnprocessable()->assertJsonValidationErrors('scheduled_date');
            $this->registrarPatch($reference, ['status' => 'scheduled', 'scheduled_date' => '2026-12-08', 'scheduled_time' => '09:00'])->assertOk()
                ->assertJsonPath('data.is_today', true);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_registrar_queue_shows_todays_visits_first_and_what_each_number_matches(): void
    {
        $eligible = $this->student('26-90010', 'old@school.test');
        $activated = $this->student('26-90011', 'used@school.test', 'active');
        $later = $this->request('26-90010', 'later@example.test');
        $unknown = $this->request('26-99999', 'unknown@example.test');
        $usedAccount = $this->request('26-90011', 'used@example.test');
        $today = $this->request('26-90010', 'today@example.test');
        $this->stepUp();
        $this->registrarPatch($today, ['status' => 'scheduled', 'scheduled_date' => StudentAccountVisitService::today(), 'scheduled_time' => '14:30'])->assertOk();

        $queue = $this->withToken($this->token)->getJson('/api/registrar/student-account/visit-requests')->assertOk()
            ->assertJsonPath('counts.open', 4)->assertJsonPath('counts.today', 1);
        $rows = collect($queue->json('data'))->keyBy('reference');
        $this->assertSame($today, $queue->json('data.0.reference'));
        $this->assertTrue($rows[$today]['is_today']);
        $this->assertSame('14:30', $rows[$today]['scheduled_time']);
        $this->assertTrue($rows[$later]['can_correct_email']);
        $this->assertSame($eligible->id, $rows[$later]['student']['id']);
        $this->assertSame('old@school.test', $rows[$later]['student']['recorded_email']);
        $this->assertSame(1, $rows[$later]['other_open_requests']);
        $this->assertFalse($rows[$unknown]['can_correct_email']);
        $this->assertNull($rows[$unknown]['student']);
        $this->assertSame('No Student record has this student number.', $rows[$unknown]['correction_blocker']);
        $this->assertSame($activated->id, $rows[$usedAccount]['student']['id']);
        $this->assertStringContainsString('already activated', $rows[$usedAccount]['correction_blocker']);

        // The visit pass the student shows at the window carries the same short code.
        $this->getJson('/api/student-account/visit-requests/'.$today)->assertOk()
            ->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.is_today', true)
            ->assertJsonPath('data.short_code', StudentAccountVisitService::shortCode($today));
        Mail::assertSent(StudentAccountVisitMail::class, fn (StudentAccountVisitMail $mail) => $mail->event === 'scheduled' && $mail->hasTo('today@example.test'));
    }

    public function test_resolving_checks_the_id_and_corrects_the_email_in_one_step(): void
    {
        $student = $this->student('26-90020', 'lost@school.test');
        $reference = $this->request('26-90020', 'Found@example.test');
        $unknown = $this->request('26-99998', 'nobody@example.test');
        $this->registrarPatch($reference, ['status' => 'resolved', 'physical_school_id_checked' => true, 'email' => 'found@example.test'])->assertStatus(428);
        $this->stepUp();

        $this->registrarPatch($reference, ['status' => 'resolved', 'physical_school_id_checked' => false, 'email' => 'found@example.test'])->assertUnprocessable();
        $this->registrarPatch($unknown, ['status' => 'resolved', 'physical_school_id_checked' => true, 'email' => 'nobody@example.test'])
            ->assertUnprocessable()->assertJsonValidationErrors('student');
        $this->assertSame('requested', StudentAccountVisitRequest::query()->where('reference', $unknown)->value('status'));

        $this->registrarPatch($reference, ['status' => 'resolved', 'physical_school_id_checked' => true, 'email' => 'found@example.test'])->assertOk()
            ->assertJsonPath('data.status', 'resolved');
        $this->assertSame('found@example.test', $student->userProfile->fresh()->email);
        $this->assertDatabaseHas('student_account_visit_requests', ['reference' => $reference, 'corrected_email' => 'found@example.test', 'identity_checked_by_user_id' => $this->registrar->id]);
        $this->assertDatabaseHas('student_record_audit_events', ['student_id' => $student->id, 'action' => 'student_account_activation_email_corrected']);
        Mail::assertSent(StudentAccountVisitMail::class, fn (StudentAccountVisitMail $mail) => $mail->event === 'resolved' && $mail->hasTo('found@example.test'));

        // A closed visit cannot be changed again.
        $this->registrarPatch($reference, ['status' => 'declined', 'decline_reason' => 'Already handled.'])->assertConflict();

        // The student can now activate with the corrected email. (Rate-limit counters are reset
        // first: this test sends many Registrar requests within one minute.)
        $this->app['cache']->store()->flush();
        $this->fromNewAddress()->postJson('/api/student-account/send-code', ['student_number' => '26-90020', 'email' => 'found@example.test'])->assertOk();
        Mail::assertSent(RegistrationVerificationCodeMail::class, fn ($mail) => $mail->hasTo('found@example.test'));
    }

    public function test_declining_needs_a_reason_the_student_can_read(): void
    {
        $reference = $this->request('26-99997', 'someone@example.test');
        $this->stepUp();
        $this->registrarPatch($reference, ['status' => 'declined'])->assertUnprocessable()->assertJsonValidationErrors('decline_reason');
        $this->registrarPatch($reference, ['status' => 'declined', 'decline_reason' => 'No Student record has this number. Bring your ID during office hours.'])->assertOk();
        $this->getJson('/api/student-account/visit-requests/'.$reference)->assertOk()
            ->assertJsonPath('data.status', 'declined')
            ->assertJsonPath('data.decline_reason', 'No Student record has this number. Bring your ID during office hours.');
        Mail::assertSent(StudentAccountVisitMail::class, fn (StudentAccountVisitMail $mail) => $mail->event === 'declined');
    }

    public function test_each_email_renders_with_the_details_the_student_needs(): void
    {
        $reference = $this->request('26-99994', 'mail@example.test');
        $visit = StudentAccountVisitRequest::query()->where('reference', $reference)->firstOrFail();
        $visit->forceFill(['scheduled_date' => '2026-12-09', 'scheduled_time' => '14:30', 'decline_reason' => 'Wrong student number.', 'corrected_email' => 'mail@example.test'])->save();
        $service = app(StudentAccountVisitService::class);
        $code = StudentAccountVisitService::shortCode($reference);
        foreach ([
            'requested' => ['not confirmed yet', $code],
            'scheduled' => ['Show this to the Registrar', 'Wednesday, December 9, 2026, 2:30 PM', 'physical school ID', '26-99994'],
            'resolved' => ['mail@example.test', 'Activate student or alumni account'],
            'declined' => ['Wrong student number.'],
        ] as $event => $expected) {
            $visit->status = $event;
            $html = (new StudentAccountVisitMail($visit, $event, $service->publicData($visit), StudentAccountVisitService::checkUrl($reference)))->render();
            foreach ([...$expected, 'login?visit='.$reference] as $text) {
                $this->assertStringContainsString($text, $html, $event);
            }
        }
    }

    public function test_unhandled_requests_expire_a_week_after_their_date(): void
    {
        $stale = $this->request('26-99996', 'stale@example.test');
        $fresh = $this->request('26-99995', 'fresh@example.test');
        StudentAccountVisitRequest::query()->where('reference', $stale)->update(['preferred_date' => CarbonImmutable::now('Asia/Manila')->subDays(8)->toDateString()]);

        $this->withToken($this->token)->getJson('/api/registrar/student-account/visit-requests')->assertOk()
            ->assertJsonPath('counts.open', 1)->assertJsonPath('data.0.reference', $fresh);
        $this->getJson('/api/student-account/visit-requests/'.$stale)->assertOk()->assertJsonPath('data.status', 'expired');
        // An expired request no longer blocks a new one.
        $this->fromNewAddress()->postJson('/api/student-account/visit-requests', $this->payload('26-99996', 'stale@example.test'))->assertCreated();
    }

    /** Each public request from its own address, so the per-minute limits do not trip in tests. */
    private function fromNewAddress(): static
    {
        static $address = 0;
        $this->app["auth"]->forgetGuards();

        return $this->flushHeaders()->withServerVariables(["REMOTE_ADDR" => "10.0.".intdiv(++$address, 250).".".($address % 250 + 1)]);
    }

    private function registrarPatch(string $reference, array $data)
    {
        $id = StudentAccountVisitRequest::query()->where('reference', $reference)->value('id');

        return $this->withToken($this->token)->patchJson('/api/registrar/student-account/visit-requests/'.$id, $data);
    }

    private function stepUp(): void
    {
        $this->withToken($this->token)->postJson('/api/step-up/verify', ['password' => 'password'])->assertOk();
    }

    private function request(string $number, string $email): string
    {
        return $this->fromNewAddress()->postJson('/api/student-account/visit-requests', $this->payload($number, $email))->assertCreated()->json('data.reference');
    }

    /** @return array<string, string> */
    private function payload(string $number, string $email, ?string $date = null): array
    {
        return [
            'student_number' => $number, 'full_name' => 'Juan Dela Cruz', 'contact_email' => $email,
            'preferred_date' => $date ?? CarbonImmutable::now('Asia/Manila')->addDays(3)->toDateString(), 'preferred_time' => 'morning',
        ];
    }

    private function student(string $number, string $email, string $status = 'inactive'): Student
    {
        $user = $this->user(Role::STUDENT, $status);
        if ($status === 'active') {
            $user->forceFill(['last_login' => now(), 'is_first_login' => false])->save();
        }
        $profile = UserProfile::query()->create(['user_id' => $user->id, 'first_name' => 'Juan', 'last_name' => 'Dela Cruz', 'gender' => 'Prefer not to say', 'email' => $email]);
        DB::table('departments')->insertOrIgnore(['id' => 1, 'department_code' => 'IT', 'department_name' => 'IT', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $course = DB::table('courses')->insertGetId(['department_id' => 1, 'course_code' => 'BSIT-'.$number, 'course_name' => 'BSIT', 'years' => 4, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $curriculum = DB::table('curriculums')->insertGetId(['course_id' => $course, 'curriculum_code' => 'CUR-'.$number, 'curriculum_name' => 'Curriculum', 'effective_year' => 2026, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return Student::query()->create(['user_id' => $user->id, 'user_profile_id' => $profile->id, 'course_id' => $course, 'curriculum_id' => $curriculum, 'student_number' => $number, 'admission_date' => today(), 'year_level' => 1, 'student_status' => 'regular']);
    }

    private function user(string $role, string $status = 'active'): User
    {
        return User::factory()->create(['role_id' => Role::query()->firstOrCreate(['role_name' => $role])->id, 'status' => $status, 'username' => Str::lower(Str::random(10))]);
    }
}
