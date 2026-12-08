<?php

namespace Tests\Feature;

use App\Mail\NewErrorAlertMail;
use App\Models\ErrorEvent;
use App\Models\Role;
use App\Models\User;
use App\Services\Monitoring\ErrorMonitor;
use App\Support\ClientPlatform;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ErrorMonitorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.error_monitor.enabled' => true]);
        Mail::fake();
    }

    public function test_an_unexpected_server_error_is_recorded_once_and_counted_after(): void
    {
        $admin = $this->admin();
        Route::get('/api/test-crash', fn () => throw new RuntimeException('Student 2024-00123 (ana@example.com) crashed'));

        $this->getJson('/api/test-crash')->assertStatus(500);
        $this->getJson('/api/test-crash')->assertStatus(500);

        $event = ErrorEvent::query()->sole();
        $this->assertSame('server', $event->source);
        $this->assertSame(RuntimeException::class, $event->kind);
        $this->assertSame(2, $event->occurrences);
        $this->assertSame('/api/test-crash', $event->path);
        // Personal data is masked before it is stored.
        $this->assertStringNotContainsString('ana@example.com', $event->message);
        $this->assertStringNotContainsString('00123', $event->message);
        $this->assertStringContainsString('[email]', $event->message);
        // One alert for the new error, not one per occurrence.
        Mail::assertQueued(NewErrorAlertMail::class, 1);
        Mail::assertQueued(NewErrorAlertMail::class, fn (NewErrorAlertMail $mail) => $mail->hasTo($admin->profile->email));
    }

    public function test_expected_errors_such_as_validation_and_404_are_not_recorded(): void
    {
        $this->getJson('/api/does-not-exist')->assertNotFound();
        $this->postJson('/api/login', [], [ClientPlatform::HEADER => ClientPlatform::WEB])->assertUnprocessable();

        $this->assertDatabaseCount('error_events', 0);
    }

    public function test_sql_errors_are_stored_without_their_values(): void
    {
        $exception = new QueryException('sqlite', 'select * from students where student_number = ?', ['2024-00123'], new \PDOException('boom'));
        app(ErrorMonitor::class)->recordServerException($exception);

        $event = ErrorEvent::query()->sole();
        $this->assertStringContainsString('select * from students where student_number = ?', $event->message);
        $this->assertStringNotContainsString('00123', (string) $event->message.$event->trace);
    }

    public function test_the_apps_report_their_own_errors_grouped_across_builds(): void
    {
        $student = User::factory()->create(['role_id' => Role::query()->firstOrCreate(['role_name' => Role::STUDENT])->id, 'status' => 'active']);
        $token = $student->createToken('t', [ClientPlatform::ability(ClientPlatform::MOBILE)])->plainTextToken;

        foreach (['index-AbC123xy.js', 'index-ZZtop999.js'] as $bundle) {
            $this->withToken($token)->postJson('/api/client-errors', [
                'name' => 'TypeError',
                'message' => "Cannot read properties of undefined (reading 'name')",
                'stack' => "TypeError: Cannot read properties of undefined\n    at renderCard (https://cdmportal.xyz/assets/{$bundle}:1:2345)",
                'path' => '/document-requests?token=abc',
                'app_version' => '0.1.0',
            ], [ClientPlatform::HEADER => ClientPlatform::MOBILE])->assertAccepted();
        }

        $event = ErrorEvent::query()->sole();
        $this->assertSame('mobile', $event->source);
        $this->assertSame(2, $event->occurrences);
        $this->assertSame(1, $event->affected_users);
        $this->assertSame('/document-requests', $event->path);
    }

    public function test_client_reports_are_rate_limited(): void
    {
        foreach (range(1, 10) as $ignored) {
            $this->postJson('/api/client-errors', ['message' => 'x'], [ClientPlatform::HEADER => ClientPlatform::WEB])->assertAccepted();
        }
        $this->postJson('/api/client-errors', ['message' => 'x'], [ClientPlatform::HEADER => ClientPlatform::WEB])->assertTooManyRequests();
    }

    public function test_a_fixed_error_that_comes_back_reopens_and_alerts_again(): void
    {
        $this->admin();
        $monitor = app(ErrorMonitor::class);
        // Same code location both times, so it is the same kind of error.
        $crash = fn () => new RuntimeException('first');
        $monitor->recordServerException($crash());
        ErrorEvent::query()->update(['resolved_at' => now()]);

        $monitor->recordServerException($crash());

        $this->assertNull(ErrorEvent::query()->sole()->resolved_at);
        Mail::assertQueued(NewErrorAlertMail::class, 2);
    }

    public function test_only_admins_see_system_health_and_can_mark_errors_fixed(): void
    {
        $admin = $this->admin();
        app(ErrorMonitor::class)->recordServerException(new RuntimeException('broken'));
        $event = ErrorEvent::query()->sole();
        $adminToken = $admin->createToken('t', [ClientPlatform::ability(ClientPlatform::DESKTOP)])->plainTextToken;

        $this->withToken($adminToken)->getJson('/api/admin/system-health/errors', [ClientPlatform::HEADER => ClientPlatform::DESKTOP])
            ->assertOk()->assertJsonPath('data.summary.open', 1)->assertJsonPath('data.items.0.kind', RuntimeException::class);
        $this->withToken($adminToken)->patchJson("/api/admin/system-health/errors/{$event->id}/resolve", [], [ClientPlatform::HEADER => ClientPlatform::DESKTOP])->assertOk();
        $this->assertNotNull($event->fresh()->resolved_at);

        $this->app['auth']->forgetGuards();
        $student = User::factory()->create(['role_id' => Role::query()->firstOrCreate(['role_name' => Role::STUDENT])->id, 'status' => 'active']);
        $studentToken = $student->createToken('t', [ClientPlatform::ability(ClientPlatform::WEB)])->plainTextToken;
        $this->withToken($studentToken)->getJson('/api/admin/system-health/errors', [ClientPlatform::HEADER => ClientPlatform::WEB])->assertForbidden();
    }

    public function test_monitoring_can_be_switched_off(): void
    {
        config(['services.error_monitor.enabled' => false]);
        Route::get('/api/test-crash', fn () => throw new RuntimeException('off'));

        $this->getJson('/api/test-crash')->assertStatus(500);
        $this->postJson('/api/client-errors', ['message' => 'x'], [ClientPlatform::HEADER => ClientPlatform::WEB])->assertAccepted();

        $this->assertDatabaseCount('error_events', 0);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['role_id' => Role::query()->firstOrCreate(['role_name' => Role::ADMIN])->id, 'status' => 'active']);
        $admin->profile()->create(['first_name' => 'Ada', 'last_name' => 'Admin', 'gender' => 'Prefer not to say', 'email' => 'admin@example.test']);

        return $admin->load('profile');
    }
}
