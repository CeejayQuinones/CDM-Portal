<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Cabinet;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\DocumentRequest;
use App\Models\DocumentType;
use App\Models\RegistrarStaff;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentRecordLocation;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RegistrarDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_registrar_dashboard_returns_aggregate_counts_and_limited_existing_records(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-26 09:30:00', 'Asia/Manila'));

        $first = $this->createStudent('26-02001', 'Ana', 'Reyes');
        $second = $this->createStudent('26-02002', 'Ben', 'Santos');
        $this->createStudent('26-02003', 'Cara', 'Cruz');
        $documentType = DocumentType::query()->create([
            'document_name' => 'Transcript of Records',
            'processing_fee' => 150,
            'processing_days' => 3,
            'requires_appointment' => true,
            'student_uploadable' => true,
            'status' => 'active',
        ]);

        StudentDocument::query()->create([
            'student_id' => $first->id,
            'document_type_id' => $documentType->id,
            'availability_status' => 'missing',
            'verification_status' => 'pending',
        ]);

        $pendingRequest = DocumentRequest::query()->create([
            'student_id' => $first->id,
            'document_type_id' => $documentType->id,
            'quantity' => 1,
            'total_fee' => 150,
            'status' => 'pending',
            'request_date' => '2026-08-26',
        ]);
        $releasedRequest = DocumentRequest::query()->create([
            'student_id' => $second->id,
            'document_type_id' => $documentType->id,
            'quantity' => 1,
            'total_fee' => 150,
            'status' => 'completed',
            'request_date' => '2026-08-25',
            'completed_at' => now(),
        ]);

        Appointment::query()->create([
            'student_id' => $first->id,
            'document_request_id' => $pendingRequest->id,
            'appointment_date' => '2026-08-26',
            'appointment_time' => '10:00',
            'purpose' => 'Document request',
            'status' => 'pending',
            'active_slot_key' => '2026-08-26 10:00',
        ]);
        Appointment::query()->create([
            'student_id' => $second->id,
            'document_request_id' => $releasedRequest->id,
            'appointment_date' => '2026-08-26',
            'appointment_time' => '09:00',
            'purpose' => 'Document release',
            'status' => 'completed',
        ]);
        Appointment::query()->create([
            'student_id' => $first->id,
            'document_request_id' => $pendingRequest->id,
            'appointment_date' => '2026-08-27',
            'appointment_time' => '11:00',
            'purpose' => 'Document request',
            'status' => 'confirmed',
            'active_slot_key' => '2026-08-27 11:00',
        ]);

        $cabinet = Cabinet::query()->create([
            'cabinet_code' => 'A',
            'description' => 'Registrar records',
            'rows' => 1,
            'columns' => 1,
        ]);
        $slot = $cabinet->slots()->create([
            'slot_code' => 'A1',
            'capacity' => 20,
        ]);
        StudentRecordLocation::query()->create([
            'student_id' => $first->id,
            'cabinet_slot_id' => $slot->id,
            'assigned_at' => now(),
        ]);

        Sanctum::actingAs($this->createRegistrar()->user);

        $response = $this->getJson('/api/registrar/dashboard')
            ->assertOk()
            ->assertJsonPath('data.summary.total_students', 3)
            ->assertJsonPath('data.summary.pending_document_requests', 1)
            ->assertJsonPath('data.summary.todays_appointments', 2)
            ->assertJsonPath('data.summary.students_without_record_location', 2)
            ->assertJsonPath('data.summary.students_with_missing_documents', 3)
            ->assertJsonPath('data.summary.students_with_unresolved_requirements', 3)
            ->assertJsonCount(2, 'data.todays_appointments')
            ->assertJsonPath('data.todays_appointments.0.student_number', '26-02002')
            ->assertJsonPath('data.todays_appointments.0.document', 'Transcript of Records')
            ->assertJsonFragment(['type' => 'record_location'])
            ->assertJsonMissing(['appointment_date' => '2026-08-27']);

        $this->assertLessThanOrEqual(8, count($response->json('data.recent_activity')));
        $this->getJson('/api/student-records/productivity')->assertOk()
            ->assertJsonPath('data.attention.requirements_students_total', 3);
    }

    public function test_admin_cannot_access_registrar_dashboard(): void
    {
        Sanctum::actingAs($this->userWithRole(Role::ADMIN));

        $this->getJson('/api/registrar/dashboard')->assertForbidden();
    }

    public function test_dashboard_and_student_records_share_the_same_unresolved_document_rule(): void
    {
        $student = $this->createStudent('26-04001', 'Shared', 'Rule');
        $type = DocumentType::query()->create([
            'document_name' => 'Shared checklist item', 'processing_fee' => 0,
            'processing_days' => 1, 'requires_appointment' => false,
            'student_uploadable' => true, 'status' => 'active',
        ]);
        $document = StudentDocument::query()->create([
            'student_id' => $student->id, 'document_type_id' => $type->id,
            'availability_status' => 'available', 'verification_status' => 'verified',
            'file_path' => 'student-documents/verified-example.pdf',
        ]);
        Sanctum::actingAs($this->createRegistrar()->user);

        $this->getJson('/api/registrar/dashboard')->assertOk()
            ->assertJsonPath('data.summary.students_with_unresolved_requirements', 0);
        $this->getJson('/api/student-records/productivity')->assertOk()
            ->assertJsonPath('data.attention.requirements_students_total', 0);

        $document->update(['file_path' => null]);
        $this->getJson('/api/registrar/dashboard')->assertOk()
            ->assertJsonPath('data.summary.students_with_unresolved_requirements', 1);
        $this->getJson('/api/student-records/productivity')->assertOk()
            ->assertJsonPath('data.attention.requirements_students_total', 1)
            ->assertJsonPath('data.attention.requirements_total', 1);
    }

    public function test_dashboard_includes_validation_students_and_their_activity(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-26 09:30:00', 'Asia/Manila'));
        $this->createStudent('26-03001', 'Real', 'Student');
        $fixture = $this->createStudent('26-03002', 'Fixture', 'Student');
        DB::table('generated_data_records')->insert([
            'dataset_key' => 'school-demo-v2', 'record_type' => 'students', 'record_id' => $fixture->id,
            'record_created_at' => $fixture->created_at, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $type = DocumentType::query()->create(['document_name' => 'Fixture document', 'processing_fee' => 0, 'processing_days' => 1, 'requires_appointment' => false, 'student_uploadable' => true, 'status' => 'active']);
        StudentDocument::query()->create(['student_id' => $fixture->id, 'document_type_id' => $type->id, 'availability_status' => 'missing', 'verification_status' => 'pending']);
        $request = DocumentRequest::query()->create(['student_id' => $fixture->id, 'document_type_id' => $type->id, 'quantity' => 1, 'total_fee' => 0, 'status' => 'pending', 'request_date' => '2026-08-26']);
        Appointment::query()->create(['student_id' => $fixture->id, 'document_request_id' => $request->id, 'appointment_date' => '2026-08-26', 'appointment_time' => '11:00', 'purpose' => 'Fixture', 'status' => 'pending', 'active_slot_key' => '2026-08-26 11:00']);

        Sanctum::actingAs($this->createRegistrar()->user);
        $this->getJson('/api/registrar/dashboard')->assertOk()
            ->assertJsonPath('data.summary.total_students', 2)
            ->assertJsonPath('data.summary.pending_document_requests', 1)
            ->assertJsonPath('data.summary.todays_appointments', 1)
            ->assertJsonPath('data.summary.students_without_record_location', 2)
            ->assertJsonPath('data.summary.students_with_missing_documents', 2)
            ->assertJsonPath('data.summary.students_with_unresolved_requirements', 2)
            ->assertJsonCount(1, 'data.todays_appointments')
            ->assertJsonCount(2, 'data.recent_activity')
            ->assertJsonFragment(['student_name' => 'Fixture Student']);
    }

    public function test_dashboard_lists_queues_with_waiting_time_and_groups_a_students_pickups_into_one_visit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-26 09:30:00', 'Asia/Manila'));
        $student = $this->createStudent('26-05001', 'Dana', 'Lopez');
        $type = fn (string $name) => DocumentType::query()->create([
            'document_name' => $name, 'processing_fee' => 0, 'processing_days' => 1,
            'requires_appointment' => true, 'student_uploadable' => false, 'status' => 'active',
        ]);
        $request = fn (string $name, string $status, string $created) => tap(DocumentRequest::query()->create([
            'student_id' => $student->id, 'document_type_id' => $type($name)->id, 'quantity' => 1, 'total_fee' => 0,
            'status' => $status, 'request_date' => substr($created, 0, 10),
        ]), fn (DocumentRequest $made) => $made->forceFill(['created_at' => $created])->save());
        $transcript = $request('Transcript of Records', 'approved', '2026-08-20 09:00:00');
        $moral = $request('Good Moral Certificate', 'pending', '2026-08-21 09:00:00');
        $request('Diploma', 'pending', '2026-08-26 08:00:00');
        foreach ([$transcript, $moral] as $made) {
            Appointment::query()->create([
                'student_id' => $student->id, 'document_request_id' => $made->id, 'appointment_date' => '2026-08-26',
                'appointment_time' => '10:00', 'purpose' => 'Document release', 'status' => 'confirmed',
            ]);
        }
        Appointment::query()->create([
            'student_id' => $student->id, 'document_request_id' => $moral->id, 'appointment_date' => '2026-08-27',
            'appointment_time' => '00:00', 'purpose' => 'Document release', 'status' => 'pending',
        ]);
        Sanctum::actingAs($this->createRegistrar()->user);

        $data = $this->getJson('/api/registrar/dashboard')->assertOk()->json('data');

        $this->assertSame('2026-08-26', $data['today']);
        $queues = collect($data['queues'])->keyBy('key');
        $this->assertSame(['count' => 2, 'overdue' => 1], collect($queues['document_requests_to_review'])->only(['count', 'overdue'])->all());
        $this->assertSame(1, $queues['document_requests_in_process']['count']);
        foreach (['uploads_to_verify', 'enrollment_applications_to_review', 'petitions_pending', 'grade_sheets_to_review', 'grades_to_release', 'visit_requests_to_schedule'] as $key) {
            $this->assertArrayHasKey($key, $queues->all());
        }
        // Two documents for one student at one time are one visit at the counter.
        $this->assertCount(1, $data['agenda']['items']);
        $this->assertSame(['appointments' => 2, 'students' => 1, 'done' => 0], collect($data['agenda'])->only(['appointments', 'students', 'done'])->all());
        $visit = $data['agenda']['items'][0];
        $this->assertSame(['10:00', 'Dana Lopez', 'confirmed'], [$visit['time'], $visit['student_name'], $visit['status']]);
        $this->assertSame([true, false], array_column($visit['documents'], 'ready'), 'the unapproved Good Moral is flagged');
        $this->assertSame(['appointments' => 1, 'students' => 1, 'not_ready' => 1], $data['tomorrow']);
        $this->assertSame(3, $data['week']['received']);
    }

    private function createStudent(string $number, string $firstName, string $lastName): Student
    {
        DB::table('departments')->insertOrIgnore([
            'id' => 1,
            'department_code' => 'ICS',
            'department_name' => 'Institute of Computer Studies',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = $this->userWithRole(Role::STUDENT);
        $profile = UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'gender' => 'Prefer not to say',
            'nationality' => 'Filipino',
            'email' => strtolower("{$firstName}.{$lastName}.{$user->id}@example.test"),
        ]);
        $course = Course::query()->firstOrCreate(
            ['course_code' => 'BSIT'],
            [
                'department_id' => 1,
                'course_name' => 'Information Technology',
                'years' => 4,
                'status' => 'active',
            ],
        );
        $curriculum = Curriculum::query()->firstOrCreate(
            ['curriculum_code' => 'BSIT-2026'],
            [
                'course_id' => $course->id,
                'curriculum_name' => 'BSIT Curriculum',
                'effective_year' => 2026,
                'status' => 'active',
            ],
        );

        return Student::query()->create([
            'user_id' => $user->id,
            'user_profile_id' => $profile->id,
            'course_id' => $course->id,
            'curriculum_id' => $curriculum->id,
            'student_number' => $number,
            'admission_date' => '2026-08-01',
            'year_level' => 1,
            'student_status' => 'regular',
        ]);
    }

    private function createRegistrar(): RegistrarStaff
    {
        $user = $this->userWithRole(Role::REGISTRAR_STAFF);
        $profile = UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => 'Registrar',
            'last_name' => 'Staff',
            'gender' => 'Prefer not to say',
            'nationality' => 'Filipino',
            'email' => "registrar{$user->id}@example.test",
        ]);

        return RegistrarStaff::query()->create([
            'user_id' => $user->id,
            'user_profile_id' => $profile->id,
            'employee_number' => "REG-{$user->id}",
            'position' => 'Registrar Staff',
            'employment_status' => 'regular',
            'status' => 'active',
        ]);
    }

    private function userWithRole(string $roleName): User
    {
        $role = Role::query()->firstOrCreate(
            ['role_name' => $roleName],
            ['description' => $roleName],
        );

        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }
}
