<?php

namespace Tests\Feature;

use App\Models\AccountAuditEvent;
use App\Models\RegistrarActivityLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class RegistrarActivityLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([Role::ADMIN, Role::REGISTRAR_STAFF, Role::PROFESSOR] as $role) {
            Role::query()->firstOrCreate(['role_name' => $role]);
        }
    }

    public function test_registrar_can_see_activity_from_their_modules_but_reading_the_log_does_not_add_an_entry(): void
    {
        $registrar = $this->user(Role::REGISTRAR_STAFF);
        Sanctum::actingAs($registrar);

        $this->getJson('/api/registrar/professors')->assertOk();
        $this->assertDatabaseHas('registrar_activity_logs', [
            'actor_user_id' => $registrar->id,
            'module' => 'Account Management',
            'method' => 'GET',
            'response_status' => 200,
        ]);

        $this->getJson('/api/registrar/activity-logs')->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.actor.id', $registrar->id)
            ->assertJsonPath('data.data.0.module', 'Account Management');
        $this->assertSame(1, RegistrarActivityLog::query()->count());
    }

    public function test_logs_are_registrar_only_and_return_no_data_to_other_roles(): void
    {
        $this->getJson('/api/registrar/activity-logs')->assertUnauthorized();
        foreach ([Role::ADMIN, Role::PROFESSOR] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson('/api/registrar/activity-logs')->assertForbidden();
        }
    }

    public function test_change_details_are_linked_but_passwords_and_private_values_are_not_recorded(): void
    {
        $registrar = $this->user(Role::REGISTRAR_STAFF);
        $subject = $this->user(Role::PROFESSOR);
        Route::middleware(['api', 'auth:sanctum', 'client.platform', 'registrar.activity', 'role.registrar-staff'])
            ->post('/api/registrar/professors/activity-test', function () use ($registrar, $subject) {
                AccountAuditEvent::query()->create([
                    'actor_user_id' => $registrar->id,
                    'subject_user_id' => $subject->id,
                    'action' => 'professor_account_status_changed',
                    'metadata' => ['old' => ['status' => 'active', 'email' => 'private@cdm.edu.ph'], 'new' => ['status' => 'inactive', 'token' => 'hidden-token']],
                    'created_at' => now(),
                ]);

                return response()->json(['ok' => true]);
            });
        Sanctum::actingAs($registrar);

        $this->postJson('/api/registrar/professors/activity-test', [
            'status' => 'inactive', 'password' => 'HiddenPass123!', 'token' => 'hidden-token',
        ])->assertOk();

        $log = RegistrarActivityLog::query()->firstOrFail();
        $this->assertSame(['status'], $log->changed_fields);
        $this->assertSame('professor_account_status_changed', $log->audit_events[0]['action']);
        $this->assertSame(['old' => ['status' => 'active'], 'new' => ['status' => 'inactive']], $log->audit_events[0]['changes']);
        $this->assertStringNotContainsString('HiddenPass123!', json_encode($log->toArray()));
        $this->assertStringNotContainsString('private@cdm.edu.ph', json_encode($log->toArray()));
        $this->assertStringNotContainsString('hidden-token', json_encode($log->toArray()));
    }

    public function test_activity_rows_are_append_only(): void
    {
        $registrar = $this->user(Role::REGISTRAR_STAFF);
        $log = RegistrarActivityLog::query()->create([
            'actor_user_id' => $registrar->id,
            'module' => 'Other', 'action' => 'index', 'method' => 'GET',
            'route_pattern' => 'api/test', 'response_status' => 200, 'occurred_at' => now(),
        ]);
        $this->expectException(LogicException::class);
        $log->update(['action' => 'changed']);
    }

    public function test_validation_failure_records_its_actual_http_status(): void
    {
        $registrar = $this->user(Role::REGISTRAR_STAFF);
        Route::middleware(['api', 'auth:sanctum', 'client.platform', 'registrar.activity', 'role.registrar-staff'])
            ->post('/api/registrar/professors/validation-test', function () {
                throw ValidationException::withMessages(['name' => 'A name is required.']);
            });
        Sanctum::actingAs($registrar);

        $this->postJson('/api/registrar/professors/validation-test', ['password' => 'Private123!'])
            ->assertUnprocessable();

        $log = RegistrarActivityLog::query()->firstOrFail();
        $this->assertSame(422, $log->response_status);
        $this->assertSame([], $log->changed_fields);
        $this->assertSame([], $log->audit_events);
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('role_name', $role)->value('id'),
            'status' => 'active',
        ]);
    }
}
