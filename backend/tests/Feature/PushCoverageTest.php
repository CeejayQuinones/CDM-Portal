<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\AcademicYear;
use App\Models\CampusNotice;
use App\Models\Enrollment\EnrollmentPeriod;
use App\Models\PushDeviceToken;
use App\Models\Role;
use App\Models\Semester;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdmissionConversionFixture;
use Tests\TestCase;

/** Announcements, enrollment openings and admission updates reach phones, each once. */
class PushCoverageTest extends TestCase
{
    use RefreshDatabase;

    private ?string $credentialsPath = null;

    protected function setUp(): void
    {
        parent::setUp();
        $openssl = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + (is_file($openssl) ? ['config' => $openssl] : []));
        if ($key === false) {
            $this->markTestSkipped('OpenSSL cannot create keys on this machine.');
        }
        openssl_pkey_export($key, $pem, null, is_file($openssl) ? ['config' => $openssl] : []);
        $this->credentialsPath = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->credentialsPath, json_encode(['client_email' => 'push@cdm-test.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token']));
        config(['services.fcm.project_id' => 'cdm-test', 'services.fcm.credentials' => $this->credentialsPath]);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        if ($this->credentialsPath && is_file($this->credentialsPath)) {
            unlink($this->credentialsPath);
        }
        parent::tearDown();
    }

    public function test_a_published_announcement_is_pushed_once_to_its_audience_only(): void
    {
        $student = $this->userWithPhone(Role::STUDENT);
        $guest = $this->userWithPhone(Role::GUEST);
        $notice = $this->notice(['category' => 'class_suspension', 'title' => 'No classes Friday', 'audiences' => [Role::STUDENT]]);

        Artisan::call('push:send-announcements');
        Artisan::call('push:send-announcements');

        Queue::assertPushed(SendPushNotification::class, 1);
        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job) => $job->userId === $student->id
            && $job->title === 'Class suspension: No classes Friday' && $job->data === ['route' => 'student-dashboard']);
        Queue::assertNotPushed(SendPushNotification::class, fn (SendPushNotification $job) => $job->userId === $guest->id);
        $this->assertNotNull($notice->fresh()->push_sent_at);
    }

    public function test_bell_notices_reach_student_phones_but_never_a_professor_phone(): void
    {
        // Professors are website-only; a phone a professor signed in on before that change gets no pushes.
        $professor = $this->userWithPhone(Role::PROFESSOR);
        $student = $this->userWithPhone(Role::STUDENT);

        $professor->notify(new \App\Notifications\EnrollmentNotice('grade_sheet_returned', 'The Registrar returned your Midterm and Final grades.', 1, 'grading'));
        $student->notify(new \App\Notifications\EnrollmentNotice('application_approved', 'Your enrollment was approved.', 1));

        Queue::assertPushed(SendPushNotification::class, 1);
        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job) => $job->userId === $student->id);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $professor->id]);
    }

    public function test_scheduled_and_draft_announcements_wait(): void
    {
        $this->userWithPhone(Role::STUDENT);
        $scheduled = $this->notice(['publication_start_at' => now()->addHour()]);
        $this->notice(['status' => 'draft']);

        Artisan::call('push:send-announcements');
        Queue::assertNothingPushed();

        $this->travel(2)->hours();
        Artisan::call('push:send-announcements');
        Queue::assertPushed(SendPushNotification::class, 1);
        $this->assertNotNull($scheduled->fresh()->push_sent_at);
    }

    public function test_enrollment_opening_is_pushed_once_when_the_period_opens(): void
    {
        $student = $this->userWithPhone(Role::STUDENT);
        $staff = User::factory()->create();
        $year = AcademicYear::create(['school_year' => '2027-2028', 'start_date' => now(), 'end_date' => now()->addYear(), 'status' => 'active']);
        $semester = Semester::create(['semester_name' => 'First Semester', 'semester_order' => 1, 'status' => 'active']);
        $period = EnrollmentPeriod::create(['academic_year_id' => $year->id, 'semester_id' => $semester->id, 'opens_at' => now()->addMinutes(30), 'closes_at' => now()->addDays(14), 'enabled' => true, 'document_requirements' => [], 'created_by' => $staff->id, 'updated_by' => $staff->id]);

        Artisan::call('push:send-announcements');
        Queue::assertNothingPushed();

        $this->travel(1)->hours();
        Artisan::call('push:send-announcements');
        Artisan::call('push:send-announcements');
        Queue::assertPushed(SendPushNotification::class, 1);
        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job) => $job->userId === $student->id
            && $job->title === 'Enrollment is open for First Semester 2027-2028' && $job->data === ['route' => 'enrollment']);
        $this->assertNotNull($period->fresh()->opening_push_sent_at);
    }

    public function test_admission_status_changes_and_published_results_are_pushed(): void
    {
        $case = AdmissionConversionFixture::create('push')['cases'][0];
        PushDeviceToken::query()->create(['user_id' => $case['user']->id, 'token' => 'guest-phone']);

        $case['applicant']->forceFill(['status' => 'under_review'])->save();
        $case['applicant']->forceFill(['status' => 'under_review'])->save();
        Queue::assertPushed(SendPushNotification::class, 1);
        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job) => $job->title === 'Admission application under review' && $job->data === ['route' => 'admission']);

        DB::table('admission_exam_results')->where('id', $case['result']->id)->update(['official_status' => 'pending']);
        $case['result']->refresh()->forceFill(['official_status' => 'published'])->save();
        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job) => $job->userId === $case['user']->id && $job->title === 'Your admission exam result is out');
    }

    private function notice(array $overrides = []): CampusNotice
    {
        $admin = User::factory()->create();

        return CampusNotice::query()->create(array_replace([
            'title' => 'Registrar announcement', 'message' => 'Office hours change on Monday.',
            'category' => 'general', 'priority' => 'normal', 'audiences' => [Role::STUDENT, Role::GUEST],
            'status' => 'published', 'publication_start_at' => now()->subMinute(), 'publication_end_at' => now()->addDay(),
            'is_recurring' => false, 'requires_acknowledgement' => false, 'official_source' => 'CDM Registrar',
            'created_by_user_id' => $admin->id, 'updated_by_user_id' => $admin->id, 'published_at' => now(),
        ], $overrides));
    }

    private function userWithPhone(string $roleName): User
    {
        $role = Role::query()->firstOrCreate(['role_name' => $roleName]);
        $user = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        PushDeviceToken::query()->create(['user_id' => $user->id, 'token' => 'phone-'.$user->id]);

        return $user;
    }
}
