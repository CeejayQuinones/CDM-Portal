<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\PushDeviceToken;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\EnrollmentNotice;
use App\Services\Push\PushNotificationService;
use App\Support\ClientPlatform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private ?string $credentialsPath = null;

    protected function tearDown(): void
    {
        if ($this->credentialsPath && is_file($this->credentialsPath)) {
            unlink($this->credentialsPath);
        }
        parent::tearDown();
    }

    public function test_the_android_app_registers_and_removes_its_token(): void
    {
        $user = $this->user();
        $this->asMobile($user)->postJson('/api/push/tokens', ['token' => 'fcm-token-1'])->assertOk();
        $this->assertDatabaseHas('push_device_tokens', ['user_id' => $user->id, 'token' => 'fcm-token-1']);

        $this->asMobile($user)->deleteJson('/api/push/tokens', ['token' => 'fcm-token-1'])->assertOk();
        $this->assertDatabaseCount('push_device_tokens', 0);
    }

    public function test_the_website_cannot_register_push_tokens(): void
    {
        $user = $this->user();
        $token = $user->createToken('test', [ClientPlatform::ability(ClientPlatform::WEB)])->plainTextToken;

        $this->withToken($token)->postJson('/api/push/tokens', ['token' => 'fcm-token-1'], [ClientPlatform::HEADER => ClientPlatform::WEB])->assertForbidden();
    }

    public function test_a_phone_that_changes_account_moves_its_token(): void
    {
        $first = $this->user();
        $second = $this->user();
        $this->asMobile($first)->postJson('/api/push/tokens', ['token' => 'shared-phone'])->assertOk();
        $this->asMobile($second)->postJson('/api/push/tokens', ['token' => 'shared-phone'])->assertOk();

        $this->assertSame($second->id, PushDeviceToken::query()->sole()->user_id);
    }

    public function test_nothing_is_queued_while_firebase_is_not_configured(): void
    {
        Queue::fake();
        $user = $this->user();
        PushDeviceToken::query()->create(['user_id' => $user->id, 'token' => 't1']);

        $user->notify(new EnrollmentNotice('hand_in_scheduled', 'Bring your originals on Monday.', 1));

        Queue::assertNothingPushed();
    }

    public function test_an_enrollment_notice_is_also_pushed_to_the_users_phones(): void
    {
        $this->configureFirebase();
        Queue::fake();
        $user = $this->user();
        PushDeviceToken::query()->create(['user_id' => $user->id, 'token' => 't1']);

        $user->notify(new EnrollmentNotice('hand_in_scheduled', 'Bring your originals on Monday.', 1));

        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job) => $job->userId === $user->id
            && $job->body === 'Bring your originals on Monday.' && $job->data === ['route' => 'enrollment']);
    }

    public function test_users_without_a_phone_or_who_switched_updates_off_get_no_push(): void
    {
        $this->configureFirebase();
        Queue::fake();
        $push = app(PushNotificationService::class);
        $withoutPhone = $this->user();
        $push->toUser($withoutPhone, 'Title', 'Body');

        $student = $this->user(Role::STUDENT);
        PushDeviceToken::query()->create(['user_id' => $student->id, 'token' => 't2']);
        $this->studentRecord($student)->settings()->create(['notification_preferences' => [PushNotificationService::DOCUMENT_UPDATES => false]]);
        $push->toUser($student, 'Approved', 'Body', [], PushNotificationService::DOCUMENT_UPDATES);

        Queue::assertNothingPushed();
        $push->toUser($student, 'Reminder', 'Body', [], PushNotificationService::APPOINTMENT_REMINDERS);
        Queue::assertPushed(SendPushNotification::class, 1);
    }

    public function test_the_job_sends_through_fcm_v1_and_forgets_uninstalled_phones(): void
    {
        $this->configureFirebase();
        $user = $this->user();
        PushDeviceToken::query()->create(['user_id' => $user->id, 'token' => 'live-phone']);
        PushDeviceToken::query()->create(['user_id' => $user->id, 'token' => 'uninstalled-phone']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'access-123', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => function (HttpRequest $request) {
                return $request['message']['token'] === 'uninstalled-phone'
                    ? Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404)
                    : Http::response(['name' => 'projects/cdm-test/messages/1']);
            },
        ]);

        (new SendPushNotification($user->id, 'Document approved', 'Claim it on Monday.', ['route' => 'student-document-requests']))->handle();

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/v1/projects/cdm-test/messages:send')
            && $request->hasHeader('Authorization', 'Bearer access-123')
            && $request['message']['notification'] === ['title' => 'Document approved', 'body' => 'Claim it on Monday.']
            && $request['message']['data'] === ['route' => 'student-document-requests']);
        $this->assertSame(['live-phone'], PushDeviceToken::query()->pluck('token')->all());
    }

    public function test_the_reminder_command_does_nothing_while_push_is_off(): void
    {
        $this->artisan('push:send-reminders')->expectsOutputToContain('not configured')->assertSuccessful();
    }

    private function configureFirebase(): void
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        // Windows PHP builds ship their openssl.cnf beside php.exe but do not point OpenSSL at it.
        $bundledConfig = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (PHP_OS_FAMILY === 'Windows' && getenv('OPENSSL_CONF') === false && is_file($bundledConfig)) {
            $options['config'] = $bundledConfig;
        }
        $key = openssl_pkey_new($options);
        if ($key === false) {
            $this->markTestSkipped('OpenSSL cannot generate a test key on this machine.');
        }
        openssl_pkey_export($key, $privateKey, null, $options);
        $this->credentialsPath = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->credentialsPath, json_encode(['client_email' => 'push@cdm-test.iam.gserviceaccount.com', 'private_key' => $privateKey]));
        config(['services.fcm.project_id' => 'cdm-test', 'services.fcm.credentials' => $this->credentialsPath]);
    }

    private function asMobile(User $user): self
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', [ClientPlatform::ability(ClientPlatform::MOBILE)])->plainTextToken;

        return $this->withToken($token)->withHeader(ClientPlatform::HEADER, ClientPlatform::MOBILE);
    }

    private function studentRecord(User $user): Student
    {
        DB::table('departments')->insertOrIgnore([
            'id' => 1, 'department_code' => 'ICS', 'department_name' => 'Computing', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $course = Course::query()->firstOrCreate(['course_code' => 'BSIT'], [
            'department_id' => 1, 'course_name' => 'Information Technology', 'years' => 4, 'status' => 'active',
        ]);
        $curriculum = Curriculum::query()->firstOrCreate(['curriculum_code' => 'BSIT-2026'], [
            'course_id' => $course->id, 'curriculum_name' => 'BSIT 2026', 'effective_year' => 2026, 'status' => 'active',
        ]);
        $profile = UserProfile::query()->create([
            'user_id' => $user->id, 'first_name' => 'Push', 'last_name' => 'Student',
            'gender' => 'Prefer not to say', 'email' => 'push'.$user->id.'@example.test',
        ]);

        return Student::query()->create([
            'user_id' => $user->id, 'user_profile_id' => $profile->id,
            'course_id' => $course->id, 'curriculum_id' => $curriculum->id,
            'student_number' => '26-'.$user->id, 'admission_date' => '2026-08-01', 'year_level' => 1, 'student_status' => 'regular',
        ]);
    }

    private function user(string $roleName = Role::GUEST): User
    {
        $role = Role::query()->firstOrCreate(['role_name' => $roleName]);

        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }
}
