<?php

namespace Tests\Feature;

use App\Models\Cabinet;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\DocumentRequest;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentRecordAuditEvent;
use App\Models\StudentRecordLocation;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class StudentRecordReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_registrar_and_admin_can_access_paginated_filtered_reports(): void
    {
        $student = $this->student('26-10001', 'Ana', 'Reyes');
        $this->enroll($student, '2026-2027', 'First Semester', 'BSIT-1A');

        foreach ([Role::REGISTRAR_STAFF, Role::ADMIN] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson('/api/student-record-reports/options')
                ->assertOk()
                ->assertJsonPath('data.courses.0.course_code', 'BSIT');
            $this->getJson('/api/student-record-reports/master-list?academic_year_id=1&semester_id=1&search=Ana&per_page=10')
                ->assertOk()
                ->assertJsonPath('data.rows.0.student_number', '26-10001')
                ->assertJsonPath('data.rows.0.section', 'BSIT-1A')
                ->assertJsonPath('data.summary.total_students', 1)
                ->assertJsonPath('data.pagination.per_page', 10);
        }
    }

    public function test_non_staff_and_inactive_staff_are_denied(): void
    {
        foreach ([Role::GUEST, Role::STUDENT, Role::PROFESSOR] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson('/api/student-record-reports/master-list')->assertForbidden();
            $this->get('/api/student-record-reports/master-list/export/excel')->assertForbidden();
            $this->get('/api/student-record-reports/master-list/export/pdf')->assertForbidden();
        }

        Sanctum::actingAs($this->user(Role::REGISTRAR_STAFF, 'inactive'));
        $this->getJson('/api/student-record-reports/master-list')->assertForbidden();
    }

    public function test_historical_term_and_physical_status_use_authoritative_records(): void
    {
        $student = $this->student('26-10002', 'Ben', 'Santos');
        $this->enroll($student, '2025-2026', 'First Semester', 'BSIT-1A');
        $this->enroll($student, '2026-2027', 'Second Semester', 'BSIT-2B');
        $cabinet = Cabinet::query()->create(['cabinet_code' => 'A', 'rows' => 1, 'columns' => 1]);
        $slot = $cabinet->slots()->create(['slot_code' => 'A1', 'capacity' => 20]);
        StudentRecordLocation::query()->create(['student_id' => $student->id, 'cabinet_slot_id' => $slot->id, 'assigned_at' => now()]);
        $registrar = $this->user(Role::REGISTRAR_STAFF);
        StudentRecordAuditEvent::query()->create([
            'student_id' => $student->id,
            'actor_user_id' => $registrar->id,
            'action' => 'physical_record_location_changed',
            'metadata' => ['new_cabinet_slot_id' => $slot->id],
            'created_at' => now(),
        ]);
        Sanctum::actingAs($registrar);

        $this->getJson('/api/student-record-reports/master-list?academic_year_id=1&semester_id=1')
            ->assertOk()->assertJsonPath('data.rows.0.academic_year', '2025-2026')->assertJsonPath('data.rows.0.section', 'BSIT-1A');
        $this->getJson('/api/student-record-reports/physical-records?availability=available&cabinet_id='.$cabinet->id)
            ->assertOk()->assertJsonPath('data.rows.0.physical_record_status', 'Available')->assertJsonPath('data.rows.0.location', 'A1');
        $filters = http_build_query([
            'student_id' => $student->id,
            'staff_user_id' => $registrar->id,
            'action_type' => 'physical_record_location_changed',
            'date_from' => today()->toDateString(),
            'date_to' => today()->toDateString(),
        ]);
        $this->getJson('/api/student-record-reports/activity-summary?'.$filters)
            ->assertOk()->assertJsonPath('data.rows.0.action_type', 'physical_record_location_changed');
        $csv = $this->get('/api/student-record-reports/activity-summary/export?'.$filters)->assertOk()->streamedContent();
        $this->assertStringContainsString('physical_record_location_changed', $csv);
        $this->assertStringNotContainsString('new_cabinet_slot_id', $csv);
        $this->assertStringNotContainsString('metadata', strtolower($csv));
    }

    public function test_academic_report_exposes_only_published_counts_and_csv_respects_filters(): void
    {
        $student = $this->student('26-10003', 'Cara', 'Mendoza');
        $this->enroll($student, '2026-2027', 'First Semester', 'BSIT-1A');
        $this->student('26-10004', 'Different', 'Program');
        Sanctum::actingAs($this->user(Role::ADMIN));

        $response = $this->getJson('/api/student-record-reports/academic-summary?search=Cara');
        $response->assertOk()->assertJsonPath('data.pagination.total', 1)->assertJsonPath('data.rows.0.published_subject_count', 0);
        $this->assertArrayNotHasKey('final_grade', $response->json('data.rows.0'));
        $this->assertArrayNotHasKey('email', $response->json('data.rows.0'));

        $csv = $this->get('/api/student-record-reports/academic-summary/export?search=Cara')->assertOk();
        $content = $csv->streamedContent();
        $this->assertStringContainsString('26-10003', $content);
        $this->assertStringNotContainsString('26-10004', $content);
        $this->assertStringNotContainsString('password', strtolower($content));
        $this->assertStringNotContainsString('email', strtolower($content));
    }

    public function test_enrollment_status_filter_excludes_unenrolled_records_from_report_and_export(): void
    {
        $enrolled = $this->student('26-11001', 'Enrolled', 'Student');
        $this->enroll($enrolled, '2026-2027', 'First Semester', 'BSIT-1A');
        $pending = $this->student('26-11002', 'Pending', 'Student');
        $this->enroll($pending, '2025-2026', 'First Semester', 'BSIT-1B');
        DB::table('enrollments')->where('student_id', $pending->id)->update(['status' => 'pending']);
        $this->student('26-11003', 'Unenrolled', 'Student');
        Sanctum::actingAs($this->user(Role::REGISTRAR_STAFF));

        $this->getJson('/api/student-record-reports/master-list?enrollment_status=enrolled')
            ->assertOk()->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.rows.0.student_number', '26-11001')
            ->assertJsonPath('data.rows.0.enrollment_status', 'enrolled');
        $this->getJson('/api/student-record-reports/academic-summary?enrollment_status=pending')
            ->assertOk()->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.rows.0.student_number', '26-11002');
        $this->getJson('/api/student-record-reports/master-list?enrollment_status=invalid')->assertUnprocessable();
        $this->getJson('/api/student-record-reports/physical-records?enrollment_status=enrolled')->assertUnprocessable();

        $csv = $this->get('/api/student-record-reports/master-list/export?enrollment_status=enrolled')->assertOk()->streamedContent();
        $this->assertStringContainsString('26-11001', $csv);
        $this->assertStringNotContainsString('26-11002', $csv);
        $this->assertStringNotContainsString('26-11003', $csv);
    }

    public function test_students_without_an_enrollment_explain_why_in_report_and_export(): void
    {
        $this->enroll($this->student('26-12001', 'Current', 'Student'), '2026-2027', 'First Semester', 'BSIT-1A');
        $this->student('26-12002', 'Waiting', 'Student');
        $graduate = $this->student('26-12003', 'Alumni', 'Student');
        $graduate->update(['student_status' => 'graduated']);
        Sanctum::actingAs($this->user(Role::REGISTRAR_STAFF));

        $this->getJson('/api/student-record-reports/master-list')
            ->assertOk()
            ->assertJsonPath('data.rows.0.enrollment_status', 'enrolled')
            ->assertJsonPath('data.rows.0.enrollment_note', null)
            ->assertJsonPath('data.rows.1.enrollment_status', null)
            ->assertJsonPath('data.rows.1.enrollment_note', 'Not enrolled')
            ->assertJsonPath('data.rows.2.enrollment_note', 'Not enrolled (graduated)');

        $csv = $this->get('/api/student-record-reports/master-list/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('Not enrolled (graduated)', $csv);
    }

    public function test_empty_and_large_result_sets_remain_valid_and_paginated(): void
    {
        foreach (range(1, 12) as $index) {
            $this->student(sprintf('26-2%04d', $index), 'Student'.$index, 'Example');
        }
        Sanctum::actingAs($this->user(Role::REGISTRAR_STAFF));

        $this->getJson('/api/student-record-reports/master-list?per_page=10')
            ->assertOk()->assertJsonCount(10, 'data.rows')->assertJsonPath('data.pagination.total', 12)->assertJsonPath('data.pagination.last_page', 2);
        $this->getJson('/api/student-record-reports/master-list?search=Nobody')
            ->assertOk()->assertJsonPath('data.rows', [])->assertJsonPath('data.pagination.total', 0);
    }

    public function test_excel_and_pdf_exports_use_the_same_filters_and_safe_download_headers(): void
    {
        $this->student('26-30001', 'Exported', 'Student');
        $this->student('26-30002', 'Excluded', 'Student');
        Sanctum::actingAs($this->user(Role::REGISTRAR_STAFF));

        $excel = $this->get('/api/student-record-reports/master-list/export/excel?search=Exported')
            ->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = $excel->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        $this->assertSame('Student Number', $sheet->getCell('A1')->getValue());
        $this->assertSame('26-30001', $sheet->getCell('A2')->getValue());
        $this->assertNull($sheet->getCell('A3')->getValue());

        $pdf = $this->get('/api/student-record-reports/master-list/export/pdf?search=Exported')
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertStringContainsString('.pdf', $pdf->headers->get('content-disposition'));
    }

    public function test_document_request_summary_counts_outcomes_turnaround_and_months(): void
    {
        $ana = $this->student('26-40001', 'Ana', 'Reyes');
        $ben = $this->student('26-40002', 'Ben', 'Cruz');
        $tor = DocumentType::query()->create(['document_name' => 'Transcript of Records']);
        $good = DocumentType::query()->create(['document_name' => 'Good Moral']);
        $this->documentRequest($ana, $tor, 'completed', '2026-10-01 09:00:00', '2026-10-04 09:00:00');
        $this->documentRequest($ana, $good, 'completed', '2026-11-02 09:00:00', '2026-11-03 09:00:00');
        $this->documentRequest($ben, $tor, 'pending', '2026-11-10 09:00:00');
        $this->documentRequest($ben, $tor, 'rejected', '2026-11-11 09:00:00');
        Sanctum::actingAs($this->user(Role::REGISTRAR_STAFF));

        $this->getJson('/api/student-record-reports/options')->assertOk()->assertJsonPath('data.document_types.0.document_name', 'Good Moral');
        $this->getJson('/api/student-record-reports/document-requests')
            ->assertOk()
            ->assertJsonPath('data.title', 'Document Request Summary')
            ->assertJsonPath('data.summary.total_requests', 4)
            ->assertJsonPath('data.summary.completed', 2)
            ->assertJsonPath('data.summary.in_progress', 1)
            ->assertJsonPath('data.summary.not_completed', 1)
            ->assertJsonPath('data.summary.average_turnaround_days', 2)
            ->assertJsonPath('data.summary.by_month.0', ['month' => '2026-10', 'total' => 1, 'completed' => 1])
            ->assertJsonPath('data.summary.by_month.1', ['month' => '2026-11', 'total' => 3, 'completed' => 1])
            ->assertJsonPath('data.summary.by_document.0', ['document' => 'Transcript of Records', 'total' => 3])
            ->assertJsonPath('data.rows.0.student_number', '26-40002')
            ->assertJsonPath('data.rows.3.turnaround_days', 3);

        $this->getJson("/api/student-record-reports/document-requests?request_status=completed&document_type_id={$tor->id}&search=Ana")
            ->assertOk()->assertJsonPath('data.summary.total_requests', 1)->assertJsonPath('data.rows.0.document', 'Transcript of Records')
            ->assertJsonPath('data.applied_filters.document', 'Transcript of Records');
        $this->getJson('/api/student-record-reports/document-requests?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()->assertJsonPath('data.summary.total_requests', 3);
        $this->getJson('/api/student-record-reports/document-requests?request_status=lost')->assertUnprocessable();

        $csv = $this->get('/api/student-record-reports/document-requests/export?request_status=completed')->assertOk()->streamedContent();
        $this->assertStringContainsString('Requested,"Student Number","Student Name",Program,Document,Copies,Status,Appointment,Approved,Released,"Turnaround (days)"', $csv);
        // The header and the two completed requests.
        $this->assertSame(2, substr_count(trim($csv), "\n"));
        $this->get('/api/student-record-reports/document-requests/export/excel')->assertOk();
    }

    public function test_students_and_professors_cannot_see_document_request_reports(): void
    {
        foreach ([Role::STUDENT, Role::PROFESSOR, Role::GUEST] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson('/api/student-record-reports/document-requests')->assertForbidden();
        }
    }

    private function documentRequest(Student $student, DocumentType $type, string $status, string $requestedAt, ?string $completedAt = null): DocumentRequest
    {
        $request = DocumentRequest::query()->create([
            'student_id' => $student->id, 'document_type_id' => $type->id, 'quantity' => 1, 'purpose' => 'Employment',
            'status' => $status, 'request_date' => substr($requestedAt, 0, 10), 'completed_at' => $completedAt,
        ]);
        $request->forceFill(['created_at' => $requestedAt])->saveQuietly();

        return $request;
    }

    private function student(string $number, string $first, string $last): Student
    {
        DB::table('departments')->insertOrIgnore(['id' => 1, 'department_code' => 'ICS', 'department_name' => 'Computing', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->user(Role::STUDENT);
        $profile = UserProfile::query()->create(['user_id' => $user->id, 'first_name' => $first, 'last_name' => $last, 'gender' => 'Prefer not to say', 'nationality' => 'Filipino', 'email' => strtolower($first).'.student@example.test']);
        $course = Course::query()->firstOrCreate(['course_code' => 'BSIT'], ['department_id' => 1, 'course_name' => 'Information Technology', 'years' => 4, 'status' => 'active']);
        $curriculum = Curriculum::query()->firstOrCreate(['curriculum_code' => 'BSIT-2026'], ['course_id' => $course->id, 'curriculum_name' => 'BSIT 2026', 'effective_year' => 2026, 'status' => 'active']);

        return Student::query()->create(['user_id' => $user->id, 'user_profile_id' => $profile->id, 'course_id' => $course->id, 'curriculum_id' => $curriculum->id, 'student_number' => $number, 'admission_date' => '2026-08-01', 'year_level' => 1, 'student_status' => 'regular']);
    }

    private function enroll(Student $student, string $year, string $semester, string $section): void
    {
        $yearId = DB::table('academic_years')->insertGetId(['school_year' => $year, 'start_date' => str_starts_with($year, '2025') ? '2025-08-01' : '2026-08-01', 'end_date' => str_starts_with($year, '2025') ? '2026-05-31' : '2027-05-31', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $semesterId = DB::table('semesters')->insertGetId(['semester_name' => $semester.' '.$year, 'semester_order' => str_contains($semester, 'Second') ? 2 : 1, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $sectionId = DB::table('sections')->insertGetId(['course_id' => $student->course_id, 'academic_year_id' => $yearId, 'semester_id' => $semesterId, 'section_name' => $section, 'year_level' => str_contains($section, '-2') ? 2 : 1, 'capacity' => 40, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('enrollments')->insert(['student_id' => $student->id, 'section_id' => $sectionId, 'academic_year_id' => $yearId, 'semester_id' => $semesterId, 'enrollment_date' => now()->toDateString(), 'status' => 'enrolled', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function user(string $role, string $status = 'active'): User
    {
        $model = Role::query()->firstOrCreate(['role_name' => $role], ['description' => $role]);

        return User::factory()->create(['role_id' => $model->id, 'status' => $status]);
    }
}
