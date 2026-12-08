<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Admission\AdmissionApplicant;
use App\Models\Admission\AdmissionCycle;
use App\Models\Course;
use App\Models\DocumentType;
use App\Models\Enrollment;
use App\Models\Enrollment\EnrollmentApplication;
use App\Models\Enrollment\EnrollmentDocument;
use App\Models\Enrollment\EnrollmentPeriod;
use App\Models\Enrollment\EnrollmentWorkflowEvent;
use App\Models\EnrollmentSubject;
use App\Models\GradeSheet;
use App\Models\HistoricalGradeRecord;
use App\Models\Professor;
use App\Models\Role;
use App\Models\Section;
use App\Models\SectionSubject;
use App\Models\Semester;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentRecordAuditEvent;
use App\Models\User;
use App\Services\Admission\AdmissionCompletionService;
use App\Services\Enrollment\EnrollmentEligibilityService;
use App\Services\Enrollment\EnrollmentTeachingPlacementService;
use App\Services\Enrollment\EnrollmentWorkflowService;
use App\Services\Enrollment\StudentNumberAllocator;
use App\Services\Grading\GradingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

class EnrollmentAcademicTest extends TestCase
{
    use RefreshDatabase;

    private array $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = EnrollmentAcademicFixture::create('academic');
        Sanctum::actingAs($this->f['registrar']);
    }

    private function base(): string
    {
        return '/api/enrollment/academic';
    }

    private function action(string $action, array $extra = [])
    {
        $a = $this->f['application']->fresh();

        return $this->postJson($this->base().'/applications/'.$a->id.'/'.$action, ['version' => $a->version, 'confirmed' => true] + $extra);
    }

    private function schedule(array $extra = [])
    {
        return $this->postJson($this->base().'/schedules', array_replace(['section_id' => $this->f['section']->id, 'subject_id' => $this->f['subjects'][0]->id, 'professor_id' => $this->f['professor']->id, 'day' => 'Monday', 'start_time' => '09:00', 'end_time' => '10:00', 'room' => 'AC Room'], $extra));
    }

    private function prepare(): void
    {
        $this->schedule()->assertCreated();
        $this->schedule(['subject_id' => $this->f['subjects'][1]->id, 'start_time' => '10:00', 'end_time' => '11:00'])->assertCreated();
        $this->action('subjects', ['subject_ids' => []])->assertOk();
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
    }

    private function firstTimeApplication(int $caseIndex = 1)
    {
        $case = $this->f['cases'][$caseIndex];
        app(AdmissionCompletionService::class)->accept($this->f['registrar'], $case['applicant']->id, [
            'version' => $case['applicant']->version, 'result_id' => $case['result']->id,
            'result_version' => $case['result']->version, 'course_id' => $this->f['course']->id,
            'curriculum_id' => $this->f['curriculum']->id, 'confirmed' => true,
        ]);
        $workflow = app(EnrollmentWorkflowService::class);
        $application = $workflow->create($case['user']->fresh(), [
            'period_id' => $this->f['period']->id, 'classification' => 'regular',
        ]);
        foreach (['submit', 'review', 'approve'] as $action) {
            $application = $workflow->mutate(
                $action === 'submit' ? $case['user']->fresh() : $this->f['registrar'],
                $application->id,
                $action,
                ['version' => $application->version, 'notes' => 'First-time review.'],
            );
        }
        // First-time applicants become Students only after handing in their original documents.
        \Tests\Support\OriginalDocumentHandIn::complete($this->f['registrar'], $application->id);

        return [$case, $application];
    }

    private function prepareApplication(int $applicationId): void
    {
        $this->schedule()->assertCreated();
        $this->schedule(['subject_id' => $this->f['subjects'][1]->id, 'start_time' => '10:00', 'end_time' => '11:00'])->assertCreated();
        $application = EnrollmentApplication::findOrFail($applicationId);
        $this->postJson($this->base().'/applications/'.$application->id.'/subjects', [
            'version' => $application->version, 'subject_ids' => [],
        ])->assertOk();
        $application->refresh();
        $this->postJson($this->base().'/applications/'.$application->id.'/assign', [
            'version' => $application->version, 'section_id' => $this->f['section']->id,
        ])->assertOk();
    }

    public function test_students_can_petition_unoffered_curriculum_subjects_and_staff_can_review_without_creating_sections(): void
    {
        Sanctum::actingAs($this->f['user']);
        $this->getJson($this->base().'/petitions/mine')->assertOk()
            ->assertJsonPath('data.subjects.0.subject_code', 'AC1')
            ->assertJsonPath('data.petitions', []);

        $petitionId = $this->postJson($this->base().'/petitions/mine', [
            'subject_id' => $this->f['subjects'][0]->id,
            'reason' => 'Needed for my study plan.',
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->getJson($this->base().'/petitions/mine')->assertOk()
            ->assertJsonPath('data.petitions.0.offered_this_term', false)
            ->assertJsonPath('data.petitions.0.enrolled_this_term', false);
        $this->postJson($this->base().'/petitions/mine', ['subject_id' => $this->f['subjects'][0]->id])->assertStatus(409);
        $this->f['period']->update(['closes_at' => now()->subMinute()]);
        $this->postJson($this->base().'/petitions/mine', ['subject_id' => $this->f['subjects'][1]->id])->assertStatus(409);
        $this->getJson($this->base().'/petitions')->assertForbidden();

        Sanctum::actingAs($this->f['registrar']);
        $this->getJson($this->base().'/petitions')->assertOk()
            ->assertJsonPath('data.data.0.id', $petitionId)
            ->assertJsonPath('data.data.0.student.student_number', $this->f['student']->student_number)
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('filters.courses.0.id', $this->f['course']->id)
            ->assertJsonPath('filters.periods.0.id', $this->f['period']->id);
        $this->getJson($this->base().'/petitions?status=pending&search=AC1&course_id='.$this->f['course']->id.'&period_id='.$this->f['period']->id)
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson($this->base().'/petitions?search='.urlencode($this->f['student']->student_number))
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson($this->base().'/petitions?search='.urlencode('AC1 '.$this->f['student']->student_number))
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson($this->base().'/petitions?search='.urlencode($this->f['student']->userProfile->first_name))
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson($this->base().'/petitions?search=not-a-student-or-subject')
            ->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson($this->base().'/petitions?petition_type=retake')
            ->assertOk()->assertJsonPath('data.total', 0)
            ->assertJsonPath('counts.pending', 0);
        $this->getJson($this->base().'/petitions?status=declined&petition_type=opening')
            ->assertOk()->assertJsonPath('data.total', 0)
            ->assertJsonPath('counts.pending', 1);
        $this->getJson($this->base().'/petitions?per_page=5')
            ->assertOk()->assertJsonPath('data.per_page', 5);
        $this->getJson($this->base().'/petitions?per_page=26')->assertUnprocessable();
        $this->patchJson($this->base().'/petitions/'.$petitionId.'/review', [
            'decision' => 'endorsed', 'review_note' => 'Consider when staffing is available.',
        ])->assertOk()->assertJsonPath('data.status', 'endorsed');
        $this->assertTrue($this->f['user']->notifications()->get()->contains(fn ($notice) => $notice->data['event'] === 'petition_reviewed'));
        $this->patchJson($this->base().'/petitions/'.$petitionId.'/review', ['decision' => 'declined'])->assertStatus(409);
        $this->assertDatabaseCount('section_subjects', 0);

        $this->schedule()->assertCreated();
        $this->f['period']->update(['closes_at' => now()->addDay()]);
        Sanctum::actingAs($this->f['user']);
        $mine = $this->getJson($this->base().'/petitions/mine')->assertOk()
            ->assertJsonPath('data.petitions.0.status', 'endorsed')
            ->assertJsonPath('data.petitions.0.offered_this_term', true);
        $this->assertNotContains('AC1', collect($mine->json('data.subjects'))->pluck('subject_code')->all());
        $this->postJson($this->base().'/petitions/mine', ['subject_id' => $this->f['subjects'][0]->id])->assertStatus(409);
    }

    public function test_students_cannot_petition_a_subject_already_assigned_to_a_section_this_term(): void
    {
        $this->schedule()->assertCreated();

        Sanctum::actingAs($this->f['user']);
        $subjects = $this->getJson($this->base().'/petitions/mine')->assertOk()->json('data.subjects');
        $this->assertNotContains($this->f['subjects'][0]->id, collect($subjects)->pluck('id')->all());
        $this->assertSame($this->f['semester']->semester_name, $subjects[0]['semester']['semester_name']);
        $this->postJson($this->base().'/petitions/mine', [
            'subject_id' => $this->f['subjects'][0]->id,
        ])->assertStatus(409);
        $this->assertDatabaseCount('enrollment_subject_petitions', 0);
    }

    public function test_offered_failed_subject_is_shown_as_back_subject_but_does_not_allow_a_new_retake_petition(): void
    {
        $subject = $this->f['subjects'][0];
        $previous = AcademicYear::create(['school_year' => 'PRIOR-RETAKE', 'start_date' => '2024-01-01', 'end_date' => '2024-12-31', 'status' => 'completed']);
        HistoricalGradeRecord::create([
            'student_id' => $this->f['student']->id, 'academic_year_id' => $previous->id,
            'semester_id' => $this->f['semester']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'subject_id' => $subject->id, 'subject_code' => $subject->subject_code,
            'subject_name' => $subject->subject_name, 'credited_units' => 0,
            'final_grade' => '5.00', 'official_result' => 'Failed',
            'source_type' => 'manual', 'source_reference' => 'Official prior result',
            'verification_status' => 'verified', 'entered_by' => $this->f['registrar']->id,
            'verified_by' => $this->f['registrar']->id, 'verified_at' => now(),
        ]);
        $this->schedule()->assertCreated();

        Sanctum::actingAs($this->f['user']);
        $this->getJson($this->base().'/petitions/mine')->assertOk()
            ->assertJsonCount(0, 'data.retake_subjects')
            ->assertJsonPath('data.back_subjects.0.id', $subject->id)
            ->assertJsonPath('data.back_subjects.0.offered_this_term', true)
            ->assertJsonPath('data.back_subjects.0.currently_enrolled', false)
            ->assertJsonPath('data.back_subjects.0.failure_evidence.source', 'verified_historical');
        $this->postJson($this->base().'/petitions/mine', [
            'subject_id' => $subject->id, 'petition_type' => 'retake', 'reason' => 'I need to repeat this subject.',
        ])->assertConflict();
        $this->assertDatabaseCount('enrollment_subject_petitions', 0);
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_retake_requires_prior_official_failure_without_pass_or_current_enrollment(): void
    {
        $subject = $this->f['subjects'][0];
        $previous = AcademicYear::create(['school_year' => 'PRIOR-RETAKE-2', 'start_date' => '2024-01-01', 'end_date' => '2024-12-31', 'status' => 'completed']);

        Sanctum::actingAs($this->f['user']);
        $this->postJson($this->base().'/petitions/mine', [
            'subject_id' => $subject->id, 'petition_type' => 'retake',
        ])->assertUnprocessable();

        $previousEnrollment = Enrollment::create([
            'student_id' => $this->f['student']->id, 'section_id' => $this->f['section']->id,
            'academic_year_id' => $previous->id, 'semester_id' => $this->f['semester']->id,
            'enrollment_date' => '2024-06-01', 'status' => 'completed',
        ]);
        $result = EnrollmentSubject::create([
            'enrollment_id' => $previousEnrollment->id, 'subject_id' => $subject->id,
            'subject_status' => 'completed', 'remarks' => 'Failed', 'final_grade' => 5,
        ]);
        $this->getJson($this->base().'/petitions/mine')->assertOk()
            ->assertJsonPath('data.retake_subjects.0.failure_evidence.source', 'enrollment_result');
        $id = $this->postJson($this->base().'/petitions/mine', [
            'subject_id' => $subject->id, 'petition_type' => 'retake',
        ])->assertCreated()->json('data.id');

        $result->update(['remarks' => 'Passed']);
        Sanctum::actingAs($this->f['registrar']);
        $this->patchJson($this->base().'/petitions/'.$id.'/review', ['decision' => 'endorsed'])
            ->assertConflict();
        $this->patchJson($this->base().'/petitions/'.$id.'/review', ['decision' => 'declined'])
            ->assertOk();

        Sanctum::actingAs($this->f['user']);
        $this->getJson($this->base().'/petitions/mine')->assertOk()
            ->assertJsonCount(0, 'data.retake_subjects')
            ->assertJsonCount(0, 'data.back_subjects');
        $this->postJson($this->base().'/petitions/mine', [
            'subject_id' => $this->f['subjects'][1]->id, 'petition_type' => 'retake',
        ])->assertUnprocessable();
    }

    public function test_unverified_failure_and_current_term_load_cannot_support_retake_petition(): void
    {
        $subject = $this->f['subjects'][0];
        $previous = AcademicYear::create(['school_year' => 'PRIOR-RETAKE-3', 'start_date' => '2024-01-01', 'end_date' => '2024-12-31', 'status' => 'completed']);
        $record = HistoricalGradeRecord::create([
            'student_id' => $this->f['student']->id, 'academic_year_id' => $previous->id,
            'semester_id' => $this->f['semester']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'subject_id' => $subject->id, 'subject_code' => $subject->subject_code,
            'subject_name' => $subject->subject_name, 'credited_units' => 0,
            'final_grade' => '5.00', 'official_result' => 'Failed',
            'source_type' => 'manual', 'source_reference' => 'Pending verification',
            'verification_status' => 'pending', 'entered_by' => $this->f['registrar']->id,
        ]);
        $future = AcademicYear::create(['school_year' => 'FUTURE-RETAKE', 'start_date' => '2030-01-01', 'end_date' => '2030-12-31', 'status' => 'active']);
        $futureSubject = $this->f['subjects'][1];
        HistoricalGradeRecord::create([
            'student_id' => $this->f['student']->id, 'academic_year_id' => $future->id,
            'semester_id' => $this->f['semester']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'subject_id' => $futureSubject->id, 'subject_code' => $futureSubject->subject_code,
            'subject_name' => $futureSubject->subject_name, 'credited_units' => 0,
            'final_grade' => '5.00', 'official_result' => 'Failed',
            'source_type' => 'manual', 'source_reference' => 'Future-dated test result',
            'verification_status' => 'verified', 'entered_by' => $this->f['registrar']->id,
            'verified_by' => $this->f['registrar']->id, 'verified_at' => now(),
        ]);
        Sanctum::actingAs($this->f['user']);
        $this->getJson($this->base().'/petitions/mine')->assertOk()
            ->assertJsonCount(0, 'data.retake_subjects')
            ->assertJsonCount(0, 'data.back_subjects');
        $this->postJson($this->base().'/petitions/mine', [
            'subject_id' => $subject->id, 'petition_type' => 'retake',
        ])->assertUnprocessable();

        $record->update(['verification_status' => 'verified', 'verified_by' => $this->f['registrar']->id, 'verified_at' => now()]);
        $this->getJson($this->base().'/petitions/mine')->assertOk()
            ->assertJsonPath('data.retake_subjects.0.id', $subject->id)
            ->assertJsonCount(1, 'data.retake_subjects');
        $this->assertNotContains($subject->id, collect($this->getJson($this->base().'/petitions/mine')->json('data.subjects'))->pluck('id')->all());
        $this->postJson($this->base().'/petitions/mine', [
            'subject_id' => $subject->id, 'petition_type' => 'opening',
        ])->assertConflict();

        $current = Enrollment::create([
            'student_id' => $this->f['student']->id, 'section_id' => $this->f['section']->id,
            'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id,
            'enrollment_date' => now()->toDateString(), 'status' => 'enrolled',
        ]);
        EnrollmentSubject::create([
            'enrollment_id' => $current->id, 'subject_id' => $subject->id,
            'subject_status' => 'enrolled', 'remarks' => 'In Progress',
        ]);
        $this->getJson($this->base().'/petitions/mine')->assertOk()
            ->assertJsonCount(0, 'data.retake_subjects')
            ->assertJsonPath('data.back_subjects.0.currently_enrolled', true);
        $this->postJson($this->base().'/petitions/mine', [
            'subject_id' => $subject->id, 'petition_type' => 'retake',
        ])->assertUnprocessable();
    }

    public function test_student_catalog_exposes_only_verified_active_academic_data(): void
    {
        Course::create([
            'department_id' => $this->f['department']->id,
            'course_code' => 'EMPTY-CATALOG',
            'course_name' => 'Active Program Without Curriculum',
            'years' => 3,
            'status' => 'active',
        ]);
        Course::create([
            'department_id' => $this->f['department']->id,
            'course_code' => 'INACTIVE-CATALOG',
            'course_name' => 'Inactive Program',
            'years' => 4,
            'status' => 'inactive',
        ]);

        Sanctum::actingAs($this->f['user']);
        $response = $this->getJson($this->base().'/catalog')
            ->assertOk()
            ->assertJsonPath('data.academic_year.school_year', $this->f['year']->school_year)
            ->assertJsonPath('data.metadata.descriptions_available', false)
            ->assertJsonPath('data.metadata.capacity_available', false)
            ->assertJsonPath('data.metadata.study_mode_available', false);

        $programs = collect($response->json('data.programs'));
        $configured = $programs->firstWhere('id', $this->f['course']->id);
        $withoutCurriculum = $programs->firstWhere('code', 'EMPTY-CATALOG');

        $this->assertNotNull($configured);
        $this->assertSame($this->f['course']->course_name, $configured['title']);
        $this->assertSame($this->f['course']->years, $configured['duration_years']);
        $this->assertSame($this->f['curriculum']->curriculum_name, $configured['curricula'][0]['name']);
        $this->assertSame('Academic subject 1', $configured['curricula'][0]['subjects'][0]['name']);
        $this->assertSame([], $withoutCurriculum['curricula']);
        $this->assertFalse($programs->contains('code', 'INACTIVE-CATALOG'));
        $this->assertArrayNotHasKey('slots', $configured);
        $this->assertArrayNotHasKey('description', $configured);

        Sanctum::actingAs($this->f['registrar']);
        $this->getJson($this->base().'/catalog')->assertForbidden();
        Sanctum::actingAs($this->f['professorUser']);
        $this->getJson($this->base().'/catalog')->assertForbidden();
    }

    public function test_first_time_finalization_creates_identity_number_role_and_academic_records_atomically(): void
    {
        [$case, $application] = $this->firstTimeApplication();
        $token = $case['user']->createToken('guest-before-finalization');
        $studentCount = Student::count();

        $this->assertNull($application->student_id);
        $this->assertSame($case['user']->id, $application->owner_user_id);
        $this->assertSame($case['applicant']->id, $application->admission_applicant_id);
        $this->assertSame(Role::GUEST, $case['user']->fresh('role')->role->role_name);
        $this->getJson('/api/enrollment/applications?search='.$case['applicant']->applicant_number)
            ->assertOk()->assertJsonPath('data.applications.data.0.id', $application->id)
            ->assertJsonPath('data.applications.data.0.student', null)
            ->assertJsonPath('data.applications.data.0.owner.id', $case['user']->id);

        $this->prepareApplication($application->id);
        $application->refresh();
        $response = $this->postJson($this->base().'/applications/'.$application->id.'/finalize', [
            'version' => $application->version, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('data.status', 'enrolled');

        $application->refresh();
        $student = Student::findOrFail($application->student_id);
        $prefix = substr((string) $this->f['year']->start_date, 2, 2);
        $this->assertSame($studentCount + 1, Student::count());
        $this->assertSame($case['user']->id, $student->user_id);
        $this->assertSame($case['profile']->id, $student->user_profile_id);
        $this->assertSame($this->f['course']->id, $student->course_id);
        $this->assertSame($this->f['curriculum']->id, $student->curriculum_id);
        $this->assertMatchesRegularExpression('/^'.preg_quote($prefix, '/').'-\d{5}$/', $student->student_number);
        $this->assertSame(Role::STUDENT, $case['user']->fresh('role')->role->role_name);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertDatabaseHas('enrollments', ['id' => $application->enrollment_id, 'student_id' => $student->id]);
        $this->assertDatabaseCount('enrollment_subjects', 2);
        $this->assertDatabaseHas('admission_applicants', ['id' => $case['applicant']->id, 'status' => 'accepted', 'converted_student_id' => null]);
        $eligibility = app(EnrollmentEligibilityService::class)->status($case['user']->fresh());
        $this->assertTrue($eligibility['academic_ready']);
        $this->assertSame('term_enrollment_exists', $eligibility['reason']);

        $this->getJson('/api/students?search='.$student->student_number)->assertOk()
            ->assertJsonPath('data.0.id', $student->id)
            ->assertJsonPath('data.0.admission_record', 'Available')
            ->assertJsonPath('data.0.has_admission_record', true);
        $this->getJson('/api/students/'.$student->id)->assertOk()
            ->assertJsonPath('data.admission_record', 'Available')
            ->assertJsonPath('data.has_admission_record', true);
        $this->getJson('/api/students/'.$student->id.'/history')->assertOk()
            ->assertJsonPath('data.entry_classification', 'Freshman')
            ->assertJsonPath('data.admission_link_status', 'linked')
            ->assertJsonPath('data.admission.applicant_number', $case['applicant']->applicant_number)
            ->assertJsonPath('data.admission.status', 'accepted')
            ->assertJsonPath('data.admission.provenance', 'enrollment_finalization');

        $this->postJson($this->base().'/applications/'.$application->id.'/finalize', [
            'version' => $application->version - 1, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('data.enrollment_id', $response->json('data.enrollment_id'));
        $this->assertSame($studentCount + 1, Student::count());

        $unrelatedUser = User::factory()->create(['role_id' => Role::where('role_name', Role::STUDENT)->value('id')]);
        $unrelatedProfile = $unrelatedUser->profile()->create([
            'first_name' => 'Unrelated', 'last_name' => 'Student', 'gender' => 'Prefer not to say',
        ]);
        $unrelatedStudent = Student::create([
            'user_id' => $unrelatedUser->id, 'user_profile_id' => $unrelatedProfile->id,
            'course_id' => $this->f['course']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'student_number' => 'UNRELATED-ADMISSION', 'year_level' => 1,
            'admission_date' => now()->toDateString(), 'student_status' => 'regular',
        ]);
        $this->getJson('/api/students?search=UNRELATED-ADMISSION')->assertOk()
            ->assertJsonPath('data.0.admission_record', 'No linked Admission record')
            ->assertJsonPath('data.0.has_admission_record', false);
        $this->getJson('/api/students/'.$unrelatedStudent->id.'/history')->assertOk()
            ->assertJsonPath('data.admission', null);

        EnrollmentApplication::create([
            'student_id' => $student->id,
            'owner_user_id' => $student->user_id,
            'admission_applicant_id' => $case['applicant']->id,
            'period_id' => $this->f['period']->id,
            'academic_year_id' => $this->f['year']->id,
            'semester_id' => $this->f['semester']->id,
            'course_id' => $this->f['course']->id,
            'curriculum_id' => $this->f['curriculum']->id,
            'year_level' => 1,
            'classification' => 'regular',
            'status' => 'cancelled',
        ]);
        $this->getJson('/api/students/'.$student->id.'/history')->assertOk()
            ->assertJsonCount(2, 'data.applications')
            ->assertJsonPath('data.admission.applicant_number', $case['applicant']->applicant_number)
            ->assertJsonPath('data.admission.provenance', 'enrollment_finalization');
    }

    public function test_first_time_approval_attestation_verifies_uploaded_documents_when_student_identity_is_created(): void
    {
        Storage::fake('local');
        $supported = DocumentType::create([
            'document_name' => 'Form 137', 'status' => 'active',
            'processing_fee' => 0, 'processing_days' => 1, 'requires_appointment' => false,
        ]);
        $unsupported = DocumentType::create([
            'document_name' => 'Birth Certificate', 'status' => 'active',
            'processing_fee' => 0, 'processing_days' => 1, 'requires_appointment' => false,
        ]);
        $requirements = $this->f['period']->document_requirements;
        $requirements['regular'] = [$supported->id, $unsupported->id];
        $this->f['period']->update(['document_requirements' => $requirements]);

        $case = $this->f['cases'][1];
        app(AdmissionCompletionService::class)->accept($this->f['registrar'], $case['applicant']->id, [
            'version' => $case['applicant']->version, 'result_id' => $case['result']->id,
            'result_version' => $case['result']->version, 'course_id' => $this->f['course']->id,
            'curriculum_id' => $this->f['curriculum']->id, 'confirmed' => true,
        ]);
        $workflow = app(EnrollmentWorkflowService::class);
        $application = $workflow->create($case['user']->fresh(), [
            'period_id' => $this->f['period']->id, 'classification' => 'regular',
        ]);

        Sanctum::actingAs($case['user']);
        foreach ([$supported, $unsupported] as $type) {
            $this->post('/api/enrollment/applications/'.$application->id.'/documents', [
                'version' => $application->fresh()->version,
                'document_type_id' => $type->id,
                'file' => UploadedFile::fake()->create(strtolower(str_replace(' ', '-', $type->document_name)).'.pdf', 20, 'application/pdf'),
            ], ['Accept' => 'application/json'])->assertCreated();
        }
        $application = $workflow->mutate($case['user']->fresh(), $application->id, 'submit', [
            'version' => $application->fresh()->version, 'confirmed' => true,
        ]);
        foreach (['review', 'approve'] as $action) {
            $application = $workflow->mutate($this->f['registrar'], $application->id, $action, [
                'version' => $application->version, 'notes' => 'Enrollment evidence reviewed.',
                ...($action === 'approve' ? ['documents_reviewed' => true] : []),
            ]);
        }
        $this->assertDatabaseCount('student_documents', 0);
        $this->assertSame($this->f['registrar']->id, $application->documents_verified_by);
        $this->assertNotNull($application->documents_verified_at);
        // The originals of the same two documents are handed in and filed.
        \Tests\Support\OriginalDocumentHandIn::complete($this->f['registrar'], $application->id, [$supported->id, $unsupported->id]);

        Sanctum::actingAs($this->f['registrar']);
        $this->prepareApplication($application->id);
        $application->refresh();
        $this->postJson($this->base().'/applications/'.$application->id.'/finalize', [
            'version' => $application->version, 'confirmed' => true,
        ])->assertOk();

        $application->refresh();
        $supportedSource = EnrollmentDocument::where('application_id', $application->id)
            ->where('document_type_id', $supported->id)->firstOrFail();
        $unsupportedSource = EnrollmentDocument::where('application_id', $application->id)
            ->where('document_type_id', $unsupported->id)->firstOrFail();
        $this->assertNotNull($application->student_id);
        $this->assertNotNull($supportedSource->student_document_id);
        $this->assertNotNull($unsupportedSource->student_document_id);
        $this->assertDatabaseCount('student_documents', 2);
        $verified = StudentDocument::findOrFail($supportedSource->student_document_id);
        $this->assertSame($application->student_id, $verified->student_id);
        $this->assertSame($supportedSource->file_path, $verified->file_path);
        $this->assertSame('verified', $verified->verification_status);
        $this->assertSame($this->f['registrar']->id, $verified->verified_by_user_id);
        $this->assertDatabaseHas('student_document_submissions', [
            'student_document_id' => $verified->id, 'version' => 1, 'verification_status' => 'verified',
        ]);
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->assertSame(0, StudentRecordAuditEvent::where('action', 'enrollment_document_linked')->count());
        $this->assertSame(2, StudentRecordAuditEvent::where('action', 'enrollment_document_verified')->count());
        $this->getJson('/api/students/'.$application->student_id.'/documents')
            ->assertOk()
            ->assertJsonCount(1, 'data.documents')
            ->assertJsonPath('data.documents.0.verification_status', 'verified');
        $this->get('/api/enrollment/applications/'.$application->id.'/documents/'.$supportedSource->id)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->postJson($this->base().'/applications/'.$application->id.'/finalize', [
            'version' => $application->version - 1, 'confirmed' => true,
        ])->assertOk();
        $this->assertDatabaseCount('student_documents', 2);
        $this->assertSame(2, StudentRecordAuditEvent::where('action', 'enrollment_document_verified')->count());
        $this->assertSame($verified->id, $supportedSource->fresh()->student_document_id);
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_first_time_audit_failure_rolls_back_student_role_number_and_enrollment(): void
    {
        Storage::fake('local');
        [$case, $application] = $this->firstTimeApplication(2);
        $type = DocumentType::create([
            'document_name' => 'Good Moral Certificate', 'status' => 'active',
            'processing_fee' => 0, 'processing_days' => 1, 'requires_appointment' => false,
        ]);
        $path = 'enrollment/'.$application->id.'/good-moral.pdf';
        Storage::disk('local')->put($path, 'accepted evidence');
        $source = EnrollmentDocument::create([
            'application_id' => $application->id,
            'document_type_id' => $type->id,
            'file_path' => $path,
        ]);
        $token = $case['user']->createToken('guest-rollback');
        $studentCount = Student::count();
        $enrollmentCount = Enrollment::count();
        $documentCount = StudentDocument::count();
        $this->prepareApplication($application->id);
        $application->refresh();
        EnrollmentWorkflowEvent::creating(function ($event) {
            if ($event->action === 'enrollment.finalized') {
                throw new \RuntimeException('private first-time rollback test');
            }
        });

        $this->postJson($this->base().'/applications/'.$application->id.'/finalize', [
            'version' => $application->version, 'confirmed' => true,
        ])->assertStatus(500)->assertDontSee('private first-time rollback test');

        $this->assertSame($studentCount, Student::count());
        $this->assertSame($enrollmentCount, Enrollment::count());
        $this->assertSame($documentCount, StudentDocument::count());
        $this->assertNull($source->fresh()->student_document_id);
        $this->assertSame(0, StudentRecordAuditEvent::where('action', 'enrollment_document_linked')->count());
        Storage::disk('local')->assertExists($path);
        $this->assertSame(Role::GUEST, $case['user']->fresh('role')->role->role_name);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertNull($application->fresh()->student_id);
        $this->assertNull($application->fresh()->enrollment_id);
        $this->assertDatabaseHas('admission_applicants', ['id' => $case['applicant']->id, 'status' => 'accepted']);
    }

    public function test_student_number_sequence_uses_valid_maximum_resets_by_year_and_stops_at_limit(): void
    {
        $this->f['student']->update(['student_number' => '26-malformed']);
        $user = User::factory()->create(['role_id' => Role::where('role_name', Role::STUDENT)->value('id')]);
        $profile = $user->profile()->create(['first_name' => 'Number', 'last_name' => 'Fixture', 'gender' => 'Prefer not to say']);
        Student::create([
            'user_id' => $user->id, 'user_profile_id' => $profile->id,
            'course_id' => $this->f['course']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'student_number' => '26-00127', 'admission_date' => now()->toDateString(),
            'year_level' => 1, 'student_status' => 'regular',
        ]);
        $allocator = app(StudentNumberAllocator::class);

        $this->assertSame('26-00128', DB::transaction(fn () => $allocator->next(2026)));
        $this->assertSame('27-00001', DB::transaction(fn () => $allocator->next(2027)));
        DB::table('student_number_sequences')->insert([
            'year_prefix' => '28', 'last_number' => 99999, 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            DB::transaction(fn () => $allocator->next(2028));
            $this->fail('An exhausted sequence must not allocate a six-digit Student number.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public function test_returning_student_handoff_preserves_an_existing_verified_document(): void
    {
        Storage::fake('local');
        $type = DocumentType::create([
            'document_name' => 'Certificate of Enrollment', 'status' => 'active',
            'processing_fee' => 0, 'processing_days' => 1, 'requires_appointment' => false,
        ]);
        $verifiedPath = 'student-documents/'.$this->f['student']->id.'/verified-certificate.pdf';
        $enrollmentPath = 'enrollment/'.$this->f['application']->id.'/new-certificate.pdf';
        Storage::disk('local')->put($verifiedPath, 'verified historical evidence');
        Storage::disk('local')->put($enrollmentPath, 'new enrollment evidence');
        $existing = StudentDocument::create([
            'student_id' => $this->f['student']->id,
            'document_type_id' => $type->id,
            'file_path' => $verifiedPath,
            'availability_status' => 'available',
            'verification_status' => 'verified',
            'submitted_date' => now()->subYear(),
        ]);
        $source = EnrollmentDocument::create([
            'application_id' => $this->f['application']->id,
            'document_type_id' => $type->id,
            'file_path' => $enrollmentPath,
        ]);

        $this->prepare();
        $this->action('finalize')->assertOk();

        $this->assertDatabaseCount('student_documents', 1);
        $this->assertSame($verifiedPath, $existing->fresh()->file_path);
        $this->assertSame('verified', $existing->fresh()->verification_status);
        $this->assertNull($source->fresh()->student_document_id);
        Storage::disk('local')->assertExists($verifiedPath);
        Storage::disk('local')->assertExists($enrollmentPath);
    }

    public function test_first_time_document_is_owned_by_application_without_student_identity(): void
    {
        Storage::fake('local');
        $type = DocumentType::create([
            'document_name' => 'First-time evidence', 'status' => 'active',
            'processing_fee' => 0, 'processing_days' => 1, 'requires_appointment' => false,
        ]);
        $requirements = $this->f['period']->document_requirements;
        $requirements['regular'] = [$type->id];
        $this->f['period']->update(['document_requirements' => $requirements]);
        $case = $this->f['cases'][1];
        app(AdmissionCompletionService::class)->accept($this->f['registrar'], $case['applicant']->id, [
            'version' => $case['applicant']->version, 'result_id' => $case['result']->id,
            'result_version' => $case['result']->version, 'course_id' => $this->f['course']->id,
            'curriculum_id' => $this->f['curriculum']->id, 'confirmed' => true,
        ]);
        Sanctum::actingAs($case['user']);
        $application = app(EnrollmentWorkflowService::class)->create($case['user']->fresh(), [
            'period_id' => $this->f['period']->id, 'classification' => 'regular',
        ]);

        $this->postJson('/api/enrollment/applications/'.$application->id.'/submit', [
            'version' => $application->version, 'confirmed' => true,
        ])->assertUnprocessable();
        $this->post('/api/enrollment/applications/'.$application->id.'/documents', [
            'version' => $application->version, 'document_type_id' => $type->id,
            'file' => UploadedFile::fake()->create('evidence.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $application->refresh();
        $this->assertNull($application->student_id);
        $this->assertDatabaseHas('enrollment_documents', [
            'application_id' => $application->id, 'document_type_id' => $type->id,
            'student_document_id' => null,
        ]);
        $this->postJson('/api/enrollment/applications/'.$application->id.'/submit', [
            'version' => $application->version, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('data.status', 'submitted');
    }

    public function test_scheduling_subjects_match_section_year_and_missing_curriculum_is_empty(): void
    {
        $url = $this->base().'/schedules?section_id='.$this->f['section']->id;
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.subjects');
        $this->schedule(['subject_id' => $this->f['subjects'][2]->id])->assertUnprocessable();
        $this->f['section']->update(['year_level' => 4]);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.subjects');
        $this->f['section']->update(['year_level' => 1]);
        $this->f['curriculum']->update(['status' => 'inactive']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.subjects');
        $this->schedule()->assertUnprocessable();
    }

    public function test_regular_proposal_and_atomic_finalization_reuse_identity_and_are_idempotent(): void
    {
        $counts = [];
        foreach (['users', 'user_profiles', 'students', 'courses', 'curriculums', 'subjects', 'professors'] as $t) {
            $counts[$t] = DB::table($t)->count();
        }
        $this->getJson($this->base().'/applications/'.$this->f['application']->id)->assertOk()->assertJsonCount(2, 'data.load.standard_subject_ids');
        $this->prepare();
        $before = $this->f['application']->fresh()->version;
        $a = $this->action('finalize')->assertOk()->assertJsonPath('data.status', 'enrolled')->json('data');
        $this->postJson($this->base().'/applications/'.$a['id'].'/finalize', ['version' => $before, 'confirmed' => true])->assertOk()->assertJsonPath('data.enrollment_id', $a['enrollment_id']);
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('enrollment_subjects', 2);
        $this->assertSame(1, EnrollmentWorkflowEvent::where('action', 'enrollment.finalized')->count());
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        Sanctum::actingAs($this->f['user']);
        $this->getJson($this->base().'/records/'.$a['enrollment_id'])->assertOk()->assertJsonPath('data.total_units', 6)->assertJsonCount(2, 'data.subjects')->assertJsonPath('data.student_number', $this->f['student']->student_number);
        $notifications = $this->getJson($this->base().'/notifications')->assertOk()->assertJsonPath('data.total', 3)->json('data.data');
        $this->patchJson($this->base().'/notifications/'.$notifications[0]['id'].'/read')->assertOk();
        // The bell keeps read notices in its history; only the unread count and the Unread filter shrink.
        $this->getJson($this->base().'/notifications')->assertOk()->assertJsonPath('data.total', 3)->assertJsonPath('unread_count', 2);
        $this->getJson($this->base().'/notifications?filter=unread')->assertOk()->assertJsonPath('data.total', 2);
        $this->assertDatabaseMissing('notifications', ['id' => $notifications[0]['id'], 'read_at' => null]);
    }

    public function test_enrollment_finalizes_without_teaching_assignments_or_schedule_meetings(): void
    {
        $this->assertDatabaseCount('section_subjects', 0);
        $this->action('subjects', ['subject_ids' => []])->assertOk();
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();

        $this->getJson($this->base().'/applications/'.$this->f['application']->id)
            ->assertOk()
            ->assertJsonPath('data.load.candidates.0.schedule_status', 'pending')
            ->assertJsonPath('data.load.candidates.1.schedule_status', 'pending');

        $enrollmentId = $this->action('finalize')
            ->assertOk()
            ->assertJsonPath('data.status', 'enrolled')
            ->json('data.enrollment_id');

        $this->assertDatabaseCount('section_subjects', 0);
        $this->assertDatabaseCount('enrollment_subjects', 2);
        $this->assertSame(2, EnrollmentSubject::where('enrollment_id', $enrollmentId)->whereNull('professor_id')->count());

        Sanctum::actingAs($this->f['user']);
        $this->getJson($this->base().'/records/'.$enrollmentId)
            ->assertOk()
            ->assertJsonPath('data.subjects.0.schedule_status', 'pending')
            ->assertJsonPath('data.subjects.0.schedule', null)
            ->assertJsonPath('data.subjects.1.schedule_status', 'pending')
            ->assertJsonPath('data.total_units', 6);

        Sanctum::actingAs($this->f['professorUser']);
        $this->withHeader('X-CDM-Client', 'web')->getJson('/api/grading/classes')
            ->assertOk()
            ->assertJsonPath('data.total', 0);
    }

    public function test_admitted_guest_finalizes_two_subjects_with_pending_schedules(): void
    {
        [$case, $application] = $this->firstTimeApplication();
        $this->assertDatabaseCount('section_subjects', 0);

        $this->postJson($this->base().'/applications/'.$application->id.'/subjects', [
            'version' => $application->version, 'subject_ids' => [],
        ])->assertOk();
        $application->refresh();
        $this->postJson($this->base().'/applications/'.$application->id.'/assign', [
            'version' => $application->version, 'section_id' => $this->f['section']->id,
        ])->assertOk();
        $application->refresh();

        $this->getJson($this->base().'/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.load.candidates.0.schedule_status', 'pending')
            ->assertJsonPath('data.load.candidates.1.schedule_status', 'pending');

        $response = $this->postJson($this->base().'/applications/'.$application->id.'/finalize', [
            'version' => $application->version, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('data.status', 'enrolled');

        $student = Student::findOrFail($response->json('data.student_id'));
        $this->assertSame($case['user']->id, $student->user_id);
        $this->assertNotEmpty($student->student_number);
        $this->assertDatabaseHas('enrollments', [
            'id' => $response->json('data.enrollment_id'),
            'section_id' => $this->f['section']->id,
            'student_id' => $student->id,
        ]);
        $this->assertDatabaseCount('enrollment_subjects', 2);
        foreach (array_slice($this->f['subjects'], 0, 2) as $subject) {
            $this->assertDatabaseHas('enrollment_subjects', [
                'enrollment_id' => $response->json('data.enrollment_id'),
                'subject_id' => $subject->id,
            ]);
        }
        $this->assertDatabaseCount('section_subjects', 0);
    }

    public function test_ovrf_is_shared_authoritative_owned_and_available_without_schedules(): void
    {
        $this->assertDatabaseCount('section_subjects', 0);
        $this->action('subjects', ['subject_ids' => []])->assertOk();
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
        $enrollmentId = $this->action('finalize')->assertOk()->json('data.enrollment_id');
        $enrollmentCount = Enrollment::count();
        $subjectCount = EnrollmentSubject::count();

        Sanctum::actingAs($this->f['user']);
        $studentResponse = $this->withHeader('X-CDM-Client', 'web')
            ->get($this->base().'/records/'.$enrollmentId.'/ovrf?disposition=inline')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-OVRF-Validation-Status', 'physical-verification-required');
        $this->assertStringStartsWith('%PDF-', $studentResponse->getContent());
        $pdfStreams = static function (string $pdf): string {
            preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $matches);

            return implode("\n", array_map(static fn (string $stream): string => @gzuncompress($stream) ?: '', $matches[1]));
        };
        $this->assertStringContainsString('VIEWING PURPOSES ONLY', $pdfStreams($studentResponse->getContent()));
        $this->assertMatchesRegularExpression('/\/Subtype\s*\/Image\b/', $studentResponse->getContent());
        $this->assertSame(
            '9953b3e3301b462dadca2d1e670c0e180f9694cf89e0e21ccd91a83ce5ebd89f',
            hash_file('sha256', resource_path('images/cdm-logo.png')),
        );
        $studentDownload = $this->withHeader('X-CDM-Client', 'mobile')
            ->get($this->base().'/records/'.$enrollmentId.'/ovrf?disposition=attachment')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="OVRF-'.$this->f['student']->student_number.'-'.$this->f['year']->school_year.'.pdf"');
        $this->assertStringContainsString('VIEWING PURPOSES ONLY', $pdfStreams($studentDownload->getContent()));
        $this->getJson($this->base().'/records/'.$enrollmentId)
            ->assertOk()
            ->assertJsonPath('data.subjects.0.schedule_status', 'pending');

        $unrelated = User::factory()->create(['role_id' => Role::where('role_name', Role::STUDENT)->value('id')]);
        Sanctum::actingAs($unrelated);
        $this->get($this->base().'/records/'.$enrollmentId.'/ovrf')->assertNotFound();

        Sanctum::actingAs($this->f['cases'][1]['user']);
        $this->get($this->base().'/records/'.$enrollmentId.'/ovrf')->assertForbidden();

        Sanctum::actingAs($this->f['registrar']);
        $registrarResponse = $this->withHeader('X-CDM-Client', 'desktop')
            ->get($this->base().'/records/'.$enrollmentId.'/ovrf')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringNotContainsString('VIEWING PURPOSES ONLY', $pdfStreams($registrarResponse->getContent()));

        $enrollment = Enrollment::findOrFail($enrollmentId);
        $enrollment->update(['status' => 'pending']);
        Sanctum::actingAs($this->f['user']);
        $this->withHeader('X-CDM-Client', 'web')
            ->get($this->base().'/records/'.$enrollmentId.'/ovrf')
            ->assertConflict();
        $enrollment->update(['status' => 'enrolled']);

        $this->assertDatabaseCount('enrollments', $enrollmentCount);
        $this->assertDatabaseCount('enrollment_subjects', $subjectCount);
        $template = file_get_contents(resource_path('views/enrollment/ovrf-default.blade.php'));
        $this->assertStringContainsString('Student General Information', $template);
        $this->assertStringContainsString('Courses Enrolled', $template);
        $this->assertStringContainsString('Assessed Fees', $template);
        $this->assertStringContainsString('Payment Details', $template);
        $this->assertStringContainsString('Not yet assessed', $template);
        $this->assertStringContainsString('Provisional wording — Registrar review required', $template);
        $this->assertStringContainsString('In consideration of my admission to Colegio de Montalban', $template);
        $this->assertStringNotContainsString('₱0.00', $template);
        $this->assertStringNotContainsString('SAMPLE TEMPLATE', $template);
        $this->assertStringContainsString('Student signature over printed name', $template);
        $this->assertStringContainsString('Registrar signature over printed name', $template);
        $this->assertStringContainsString('Official school stamp / seal', $template);
        $this->assertStringContainsString('Generating, downloading, or printing this form does not constitute Registrar approval', $template);
        $this->assertStringContainsString('no verified fee assessment or payment record', file_get_contents(app_path('Services/Enrollment/EnrollmentOvrfService.php')));
        $this->assertFileExists(resource_path('images/cdm-logo.png'));
        $this->assertStringNotContainsString('CDM_Frontend', file_get_contents(app_path('Services/Enrollment/EnrollmentOvrfService.php')));
    }

    public function test_scheduling_after_enrollment_closes_updates_students_without_reenrollment(): void
    {
        $this->action('subjects', ['subject_ids' => []])->assertOk();
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
        $enrollmentId = $this->action('finalize')->assertOk()->json('data.enrollment_id');
        $enrollmentSubjectIds = EnrollmentSubject::where('enrollment_id', $enrollmentId)->orderBy('id')->pluck('id')->all();

        $this->f['period']->update(['opens_at' => now()->subDays(2), 'closes_at' => now()->subDay(), 'enabled' => false]);
        $this->f['section']->update(['status' => 'closed']);
        $studentNoticeCount = $this->f['user']->notifications()->count();

        $assignmentId = $this->schedule()
            ->assertCreated()
            ->assertJsonPath('data.meetings.0.day', 'Monday')
            ->json('data.id');
        $this->assertSame($studentNoticeCount, $this->f['user']->notifications()->count());

        $this->assertSame($enrollmentSubjectIds, EnrollmentSubject::where('enrollment_id', $enrollmentId)->orderBy('id')->pluck('id')->all());
        $this->assertDatabaseHas('enrollment_subjects', [
            'enrollment_id' => $enrollmentId,
            'subject_id' => $this->f['subjects'][0]->id,
            'professor_id' => $this->f['professor']->id,
        ]);

        Sanctum::actingAs($this->f['user']);
        $this->getJson($this->base().'/records/'.$enrollmentId)
            ->assertOk()
            ->assertJsonPath('data.subjects.0.schedule_status', 'pending')
            ->assertJsonPath('data.subjects.0.schedule', null)
            ->assertJsonPath('data.subjects.1.schedule_status', 'pending');

        Sanctum::actingAs($this->f['registrar']);
        $this->postJson($this->base().'/schedules/'.$assignmentId.'/publish', [
            'version' => SectionSubject::findOrFail($assignmentId)->version,
            'confirmed' => true,
        ])->assertOk()->assertJsonPath('data.publication_state', 'published');
        $this->assertSame($studentNoticeCount + 1, $this->f['user']->notifications()->count());
        $studentScheduleNotice = $this->f['user']->notifications()->get()->first(fn ($notice) => $notice->data['event'] === 'schedule_published');
        $professorScheduleNotice = $this->f['professorUser']->notifications()->get()->first(fn ($notice) => $notice->data['event'] === 'schedule_published');
        $this->assertNotNull($studentScheduleNotice);
        $this->assertNotNull($professorScheduleNotice);
        $this->assertStringContainsString($this->f['subjects'][0]->subject_code, $studentScheduleNotice->data['message']);
        $this->assertStringContainsString($this->f['section']->section_name, $professorScheduleNotice->data['message']);

        Sanctum::actingAs($this->f['user']);
        $this->getJson($this->base().'/records/'.$enrollmentId)
            ->assertOk()
            ->assertJsonPath('data.subjects.0.schedule_status', 'scheduled')
            ->assertJsonPath('data.subjects.0.schedule.id', $assignmentId)
            ->assertJsonPath('data.subjects.0.schedule.meetings.0.room', 'AC ROOM');

        Sanctum::actingAs($this->f['professorUser']);
        $this->withHeader('X-CDM-Client', 'web')->getJson($this->base().'/notifications')
            ->assertOk()
            ->assertJsonFragment(['event' => 'schedule_published']);
        $this->patchJson($this->base().'/notifications/'.$studentScheduleNotice->id.'/read')->assertNotFound();
        $this->patchJson($this->base().'/notifications/'.$professorScheduleNotice->id.'/read')->assertOk();
        $this->assertNotNull($professorScheduleNotice->fresh()->read_at);
        $this->withHeader('X-CDM-Client', 'web')->getJson('/api/grading/classes')
            ->assertOk()
            ->assertJsonPath('data.total', 1);
    }

    public function test_schedule_changes_keep_the_last_published_version_until_released(): void
    {
        $this->action('subjects', ['subject_ids' => []])->assertOk();
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
        $enrollmentId = $this->action('finalize')->assertOk()->json('data.enrollment_id');
        $assignmentId = $this->schedule()->assertCreated()->json('data.id');

        $publish = fn (int $version) => $this->postJson($this->base().'/schedules/'.$assignmentId.'/publish', [
            'version' => $version, 'confirmed' => true,
        ]);
        $publish(SectionSubject::findOrFail($assignmentId)->version)->assertOk();
        $this->getJson($this->base().'/schedules?section_id='.$this->f['section']->id)
            ->assertJsonPath('data.schedules.data.0.publication_state', 'published');

        $assignment = SectionSubject::findOrFail($assignmentId);
        $this->putJson($this->base().'/schedules/'.$assignmentId, [
            'version' => $assignment->version,
            'section_id' => $assignment->section_id,
            'subject_id' => $assignment->subject_id,
            'professor_id' => $assignment->professor_id,
            'day' => 'Tuesday', 'start_time' => '11:00', 'end_time' => '12:00', 'room' => 'New Room',
        ])->assertOk();
        $this->getJson($this->base().'/schedules?section_id='.$this->f['section']->id)
            ->assertJsonPath('data.schedules.data.0.publication_state', 'changes_pending');

        Sanctum::actingAs($this->f['user']);
        $this->getJson($this->base().'/records/'.$enrollmentId)
            ->assertJsonPath('data.subjects.0.schedule.meetings.0.day', 'Monday')
            ->assertJsonPath('data.subjects.0.schedule.meetings.0.room', 'AC ROOM');
        $publish(SectionSubject::findOrFail($assignmentId)->version)->assertForbidden();

        Sanctum::actingAs($this->f['registrar']);
        $publish($assignment->version)->assertConflict();
        $this->postJson($this->base().'/schedules/'.$assignmentId.'/publish', [
            'version' => SectionSubject::findOrFail($assignmentId)->version,
        ])->assertUnprocessable();
        $publish(SectionSubject::findOrFail($assignmentId)->version)->assertOk()
            ->assertJsonPath('data.publication_state', 'published');

        Sanctum::actingAs($this->f['user']);
        $this->getJson($this->base().'/records/'.$enrollmentId)
            ->assertJsonPath('data.subjects.0.schedule.meetings.0.day', 'Tuesday')
            ->assertJsonPath('data.subjects.0.schedule.meetings.0.room', 'NEW ROOM');
    }

    public function test_published_professor_reassignment_transfers_teaching_and_grading_only_on_publish(): void
    {
        $this->prepare();
        $enrollmentId = $this->action('finalize')->assertOk()->json('data.enrollment_id');
        $assignment = SectionSubject::query()->where('subject_id', $this->f['subjects'][0]->id)->firstOrFail();
        $this->postJson($this->base().'/schedules/'.$assignment->id.'/publish', [
            'version' => $assignment->version, 'confirmed' => true,
        ])->assertOk();
        $assignment->refresh();

        Sanctum::actingAs($this->f['professorUser']);
        $sheetId = $this->withHeader('X-CDM-Client', 'web')
            ->postJson('/api/grading/classes/'.$assignment->id.'/workspace')
            ->assertOk()->json('data.sheet.id');

        $replacementUser = User::factory()->create(['role_id' => Role::where('role_name', Role::PROFESSOR)->value('id')]);
        $replacementProfile = $replacementUser->profile()->create(['first_name' => 'Replacement', 'last_name' => 'Professor', 'gender' => 'Prefer not to say']);
        $replacement = Professor::create([
            'user_id' => $replacementUser->id, 'user_profile_id' => $replacementProfile->id,
            'department_id' => $this->f['department']->id, 'employee_number' => 'STAGED-P', 'status' => 'active',
        ]);

        Sanctum::actingAs($this->f['registrar']);
        $this->withHeader('X-CDM-Client', 'desktop')->putJson($this->base().'/schedules/'.$assignment->id, [
            'section_id' => $assignment->section_id,
            'subject_id' => $assignment->subject_id,
            'professor_id' => $replacement->id,
            'day' => $assignment->day,
            'start_time' => substr($assignment->start_time, 0, 5),
            'end_time' => substr($assignment->end_time, 0, 5),
            'room' => $assignment->room,
            'version' => $assignment->version,
        ])->assertOk()
            ->assertJsonPath('data.professor_id', $replacement->id)
            ->assertJsonPath('data.active_professor_id', $this->f['professor']->id)
            ->assertJsonPath('data.publication_state', 'changes_pending');
        $this->assertDatabaseHas('section_subjects', [
            'id' => $assignment->id, 'professor_id' => $this->f['professor']->id,
            'pending_professor_id' => $replacement->id,
        ]);
        $this->assertDatabaseHas('grade_sheets', ['id' => $sheetId, 'professor_id' => $this->f['professor']->id]);
        $this->assertDatabaseHas('enrollment_subjects', [
            'enrollment_id' => $enrollmentId, 'subject_id' => $assignment->subject_id,
            'professor_id' => $this->f['professor']->id,
        ]);
        $this->getJson($this->base().'/schedules?section_id='.$assignment->section_id)
            ->assertJsonPath('data.schedules.data.0.professor_id', $replacement->id)
            ->assertJsonPath('data.schedules.data.0.active_professor_id', $this->f['professor']->id);

        Sanctum::actingAs($this->f['user']);
        $this->withHeader('X-CDM-Client', 'web')->getJson($this->base().'/records/'.$enrollmentId)
            ->assertOk()->assertJsonPath('data.subjects.0.schedule.professor_id', $this->f['professor']->id);
        Sanctum::actingAs($this->f['professorUser']);
        $this->withHeader('X-CDM-Client', 'web')->postJson('/api/grading/classes/'.$assignment->id.'/workspace')->assertOk();
        $this->assertTrue(collect($this->withHeader('X-CDM-Client', 'web')
            ->getJson($this->base().'/professor/timetable')->assertOk()->json('data'))
            ->contains('id', $assignment->id));
        Sanctum::actingAs($replacementUser);
        $this->withHeader('X-CDM-Client', 'web')->postJson('/api/grading/classes/'.$assignment->id.'/workspace')->assertNotFound();
        $this->withHeader('X-CDM-Client', 'web')->getJson($this->base().'/professor/timetable')
            ->assertOk()->assertJsonCount(0, 'data');

        GradeSheet::findOrFail($sheetId)->update(['status' => 'submitted']);
        Sanctum::actingAs($this->f['registrar']);
        $pendingVersion = SectionSubject::findOrFail($assignment->id)->version;
        $this->withHeader('X-CDM-Client', 'desktop')->postJson($this->base().'/schedules/'.$assignment->id.'/publish', [
            'version' => $pendingVersion, 'confirmed' => true,
        ])->assertConflict();
        $this->assertDatabaseHas('section_subjects', ['id' => $assignment->id, 'professor_id' => $this->f['professor']->id]);

        GradeSheet::findOrFail($sheetId)->update(['status' => 'draft']);
        $this->withHeader('X-CDM-Client', 'desktop')->postJson($this->base().'/schedules/'.$assignment->id.'/publish', [
            'version' => $pendingVersion, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('data.publication_state', 'published');
        $this->assertDatabaseHas('section_subjects', [
            'id' => $assignment->id, 'professor_id' => $replacement->id, 'pending_professor_id' => null,
        ]);
        $this->assertDatabaseHas('grade_sheets', ['id' => $sheetId, 'professor_id' => $replacement->id]);
        $this->assertDatabaseHas('enrollment_subjects', [
            'enrollment_id' => $enrollmentId, 'subject_id' => $assignment->subject_id,
            'professor_id' => $replacement->id,
        ]);
        $this->assertTrue($this->f['professorUser']->notifications()->get()->contains(
            fn ($notice): bool => $notice->data['event'] === 'teaching_assignment_reassigned'
        ));

        Sanctum::actingAs($this->f['user']);
        $this->withHeader('X-CDM-Client', 'web')->getJson($this->base().'/records/'.$enrollmentId)
            ->assertOk()->assertJsonPath('data.subjects.0.schedule.professor_id', $replacement->id);
        Sanctum::actingAs($this->f['professorUser']);
        $this->withHeader('X-CDM-Client', 'web')->postJson('/api/grading/classes/'.$assignment->id.'/workspace')->assertNotFound();
        $this->assertFalse(collect($this->withHeader('X-CDM-Client', 'web')
            ->getJson($this->base().'/professor/timetable')->assertOk()->json('data'))
            ->contains('id', $assignment->id));
        Sanctum::actingAs($replacementUser);
        $this->withHeader('X-CDM-Client', 'web')->postJson('/api/grading/classes/'.$assignment->id.'/workspace')->assertOk();
        $this->assertTrue(collect($this->withHeader('X-CDM-Client', 'web')
            ->getJson($this->base().'/professor/timetable')->assertOk()->json('data'))
            ->contains('id', $assignment->id));
    }

    public function test_finalization_conflict_check_uses_published_meetings_until_draft_is_released(): void
    {
        $this->prepare();
        $assignments = SectionSubject::with('meetings')->orderBy('id')->get();
        $first = $assignments[0];
        $second = $assignments[1];
        $second->update(['published_snapshot' => [
            'professor_id' => $second->professor_id,
            'meetings' => [['day' => 'Monday', 'start_time' => '10:00:00', 'end_time' => '11:00:00', 'room' => 'AC ROOM']],
        ]]);
        $second->meetings()->update(['start_time' => '09:30:00', 'end_time' => '10:30:00']);
        $second->refresh()->load('meetings');

        $placements = app(EnrollmentTeachingPlacementService::class);
        $placements->assertNoTimetableConflict(collect([$first, $second]));

        $second->update(['published_snapshot' => null]);
        $this->expectException(HttpException::class);
        $placements->assertNoTimetableConflict(collect([$first, $second]));
    }

    public function test_legacy_meeting_with_a_blank_room_remains_schedule_pending(): void
    {
        $this->action('subjects', ['subject_ids' => []])->assertOk();
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
        $enrollmentId = $this->action('finalize')->assertOk()->json('data.enrollment_id');
        $assignment = SectionSubject::create([
            'section_id' => $this->f['section']->id,
            'subject_id' => $this->f['subjects'][0]->id,
            'professor_id' => $this->f['professor']->id,
            'day' => 'Monday',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'room' => '',
        ]);
        $assignment->meetings()->create([
            'day' => 'Monday',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'room' => '',
        ]);

        Sanctum::actingAs($this->f['user']);
        $this->getJson($this->base().'/records/'.$enrollmentId)
            ->assertOk()
            ->assertJsonPath('data.subjects.0.schedule_status', 'pending');
    }

    public function test_scheduling_is_independent_of_the_enrollment_period_window(): void
    {
        $this->f['period']->update(['opens_at' => now()->addDay(), 'closes_at' => now()->addDays(2), 'enabled' => true]);
        $this->schedule()->assertCreated();

        $this->f['period']->update(['opens_at' => now()->subDays(2), 'closes_at' => now()->subDay(), 'enabled' => false]);
        $this->schedule([
            'subject_id' => $this->f['subjects'][1]->id,
            'start_time' => '10:00',
            'end_time' => '11:00',
        ])->assertCreated();

        $this->assertDatabaseCount('section_subjects', 2);
        $this->assertDatabaseCount('section_subject_meetings', 2);
    }

    public function test_student_records_use_term_ranked_enrollment_and_reflect_section_changes(): void
    {
        $this->schedule()->assertCreated();
        $this->schedule(['subject_id' => $this->f['subjects'][1]->id, 'start_time' => '10:00', 'end_time' => '11:00'])->assertCreated();
        $this->action('subjects', ['subject_ids' => []])->assertOk();
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
        $this->getJson('/api/students?search='.$this->f['student']->student_number)->assertOk()
            ->assertJsonPath('data.0.current_section', $this->f['section']->section_name)
            ->assertJsonPath('data.0.current_enrollment.assignment_state', 'assigned_pending_finalization');

        $replacement = Section::create(['course_id' => $this->f['course']->id,
            'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id,
            'section_name' => 'CURRENT-B', 'year_level' => 1, 'capacity' => 40, 'status' => 'open']);
        $this->action('assign', ['section_id' => $replacement->id])->assertOk();
        $this->getJson('/api/students?search='.$this->f['student']->student_number)->assertOk()
            ->assertJsonPath('data.0.current_section', 'CURRENT-B')
            ->assertJsonPath('data.0.current_enrollment.assignment_state', 'assigned_pending_finalization');
        $this->schedule(['section_id' => $replacement->id, 'start_time' => '12:00', 'end_time' => '13:00'])->assertCreated();
        $this->schedule(['section_id' => $replacement->id, 'subject_id' => $this->f['subjects'][1]->id,
            'start_time' => '13:00', 'end_time' => '14:00'])->assertCreated();
        $currentId = $this->action('finalize')->assertOk()->json('data.enrollment_id');
        $previousYear = AcademicYear::create(['school_year' => '2024-2025', 'start_date' => '2024-06-01',
            'end_date' => '2025-05-31', 'status' => 'completed']);
        $historicalSection = Section::create(['course_id' => $this->f['course']->id,
            'academic_year_id' => $previousYear->id, 'semester_id' => $this->f['semester']->id,
            'section_name' => 'HISTORICAL-A', 'year_level' => 1, 'capacity' => 40, 'status' => 'closed']);
        Enrollment::create(['student_id' => $this->f['student']->id, 'section_id' => $historicalSection->id,
            'academic_year_id' => $previousYear->id, 'semester_id' => $this->f['semester']->id,
            'enrollment_date' => '2024-06-01', 'status' => 'completed']);

        $this->getJson('/api/students?search='.$this->f['student']->student_number)->assertOk()
            ->assertJsonPath('data.0.current_section', 'CURRENT-B')
            ->assertJsonPath('data.0.current_enrollment.id', $currentId)
            ->assertJsonPath('data.0.current_enrollment.assignment_state', 'official')
            ->assertJsonPath('data.0.current_enrollment.record_scope', 'current');
        $this->getJson('/api/students/'.$this->f['student']->id.'/history')->assertOk()
            ->assertJsonPath('data.overview.section', 'CURRENT-B')
            ->assertJsonPath('data.academic_history.1.section', 'HISTORICAL-A');

        $this->f['period']->update(['enabled' => false]);
        $this->f['year']->update(['status' => 'completed']);
        $this->f['semester']->update(['status' => 'inactive']);
        $this->getJson('/api/students?search='.$this->f['student']->student_number)->assertOk()
            ->assertJsonPath('data.0.current_section', 'CURRENT-B')
            ->assertJsonPath('data.0.current_enrollment.record_scope', 'latest');
    }

    public function test_continuing_student_without_admission_or_section_has_empty_section_state(): void
    {
        $user = User::factory()->create(['role_id' => Role::where('role_name', Role::STUDENT)->value('id')]);
        $profile = $user->profile()->create(['first_name' => 'Continuing', 'last_name' => 'Student', 'gender' => 'Prefer not to say']);
        $student = Student::create(['user_id' => $user->id, 'user_profile_id' => $profile->id,
            'course_id' => $this->f['course']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'student_number' => 'CONTINUING-NO-SECTION', 'year_level' => 2,
            'admission_date' => now()->subYear(), 'student_status' => 'regular']);

        $this->getJson('/api/students?search=CONTINUING-NO-SECTION')->assertOk()
            ->assertJsonPath('data.0.current_section', null)
            ->assertJsonPath('data.0.admission_record', 'No linked Admission record');
        $this->getJson('/api/students/'.$student->id.'/history')->assertOk()
            ->assertJsonPath('data.overview.section', null)
            ->assertJsonPath('data.overview.section_state', 'not_assigned')
            ->assertJsonPath('data.entry_classification', 'Continuing');
    }

    public function test_student_records_preserve_verified_legacy_admission_conversion(): void
    {
        $applicant = $this->f['cases'][0]['applicant']->fresh();

        $this->getJson('/api/students?search='.$this->f['student']->student_number)->assertOk()
            ->assertJsonPath('data.0.admission_record', 'Available');
        $this->getJson('/api/students/'.$this->f['student']->id.'/history')->assertOk()
            ->assertJsonPath('data.entry_classification', 'Freshman')
            ->assertJsonPath('data.admission.applicant_number', $applicant->applicant_number)
            ->assertJsonPath('data.admission.provenance', 'legacy_conversion')
            ->assertJsonPath('data.admission.converted_at', $applicant->converted_at->toISOString());
    }

    public function test_incomplete_or_rejected_enrollment_handoff_does_not_create_an_admission_link(): void
    {
        [$case, $application] = $this->firstTimeApplication(2);
        $student = Student::create([
            'user_id' => $case['user']->id, 'user_profile_id' => $case['profile']->id,
            'course_id' => $this->f['course']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'student_number' => 'INCOMPLETE-HANDOFF', 'year_level' => 1,
            'admission_date' => now()->toDateString(), 'student_status' => 'regular',
        ]);
        $application->update(['student_id' => $student->id]);

        foreach (['approved', 'rejected'] as $status) {
            $application->update(['status' => $status]);
            $this->getJson('/api/students?search=INCOMPLETE-HANDOFF')->assertOk()
                ->assertJsonPath('data.0.admission_record', 'No linked Admission record');
            $this->getJson('/api/students/'.$student->id.'/history')->assertOk()
                ->assertJsonPath('data.admission', null)
                ->assertJsonPath('data.entry_classification', 'Legacy / Existing Student');
        }
    }

    public function test_ambiguous_verified_admission_ownership_fails_closed(): void
    {
        [$case, $application] = $this->firstTimeApplication();
        $this->prepareApplication($application->id);
        $application->refresh();
        $this->postJson($this->base().'/applications/'.$application->id.'/finalize', [
            'version' => $application->version, 'confirmed' => true,
        ])->assertOk();
        $application->refresh();
        $student = Student::findOrFail($application->student_id);

        $otherYear = AcademicYear::create([
            'school_year' => 'AMBIGUOUS-ADMISSION', 'start_date' => now()->addYear()->startOfYear(),
            'end_date' => now()->addYear()->endOfYear(), 'status' => 'completed',
        ]);
        $otherSemester = Semester::create([
            'semester_name' => 'Ambiguous Admission', 'semester_order' => 2, 'status' => 'inactive',
        ]);
        $otherPeriod = EnrollmentPeriod::create([
            'academic_year_id' => $otherYear->id, 'semester_id' => $otherSemester->id,
            'opens_at' => now()->subDays(2), 'closes_at' => now()->subDay(), 'enabled' => false,
            'document_requirements' => ['regular' => []],
            'created_by' => $this->f['registrar']->id, 'updated_by' => $this->f['registrar']->id,
        ]);
        $otherCycle = AdmissionCycle::create([
            'code' => 'AMBIGUOUS-ADMISSION', 'name' => 'Ambiguous Admission',
            'academic_year_id' => $otherYear->id, 'status' => 'closed',
            'opens_at' => now()->subMonth(), 'closes_at' => now()->subWeeks(3),
            'confirmation_closes_at' => now()->subWeeks(2),
            'created_by_user_id' => $this->f['registrar']->id,
            'updated_by_user_id' => $this->f['registrar']->id,
        ]);
        $otherApplicant = new AdmissionApplicant;
        $otherApplicant->forceFill([
            'user_id' => $student->user_id, 'cycle_id' => $otherCycle->id,
            'status' => AdmissionApplicant::ACCEPTED, 'accepted_at' => now()->subWeeks(2),
            'accepted_course_id' => $this->f['course']->id,
            'accepted_curriculum_id' => $this->f['curriculum']->id,
        ])->save();
        $otherSection = Section::create([
            'course_id' => $this->f['course']->id, 'academic_year_id' => $otherYear->id,
            'semester_id' => $otherSemester->id, 'section_name' => 'AMBIGUOUS-A',
            'year_level' => 1, 'capacity' => 40, 'status' => 'closed',
        ]);
        $otherEnrollment = Enrollment::create([
            'student_id' => $student->id, 'section_id' => $otherSection->id,
            'academic_year_id' => $otherYear->id, 'semester_id' => $otherSemester->id,
            'enrollment_date' => now()->subWeeks(2)->toDateString(), 'status' => 'completed',
        ]);
        EnrollmentApplication::create([
            'student_id' => $student->id, 'owner_user_id' => $student->user_id,
            'admission_applicant_id' => $otherApplicant->id, 'period_id' => $otherPeriod->id,
            'academic_year_id' => $otherYear->id, 'semester_id' => $otherSemester->id,
            'course_id' => $this->f['course']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'year_level' => 1, 'classification' => 'regular', 'status' => 'enrolled',
            'section_id' => $otherSection->id, 'enrollment_id' => $otherEnrollment->id,
            'submitted_at' => now()->subWeeks(3), 'reviewed_at' => now()->subWeeks(2),
            'reviewed_by' => $this->f['registrar']->id, 'load_reviewed_at' => now()->subWeeks(2),
            'load_reviewed_by' => $this->f['registrar']->id, 'finalized_at' => now()->subWeeks(2),
        ]);

        $this->getJson('/api/students?search='.$student->student_number)->assertOk()
            ->assertJsonPath('data.0.admission_record', 'No linked Admission record');
        $this->getJson('/api/students/'.$student->id.'/history')->assertOk()
            ->assertJsonPath('data.admission', null)
            ->assertJsonPath('data.admission_link_status', 'ambiguous')
            ->assertJsonPath('data.entry_classification', 'Admission Linkage Review Required');
    }

    public function test_irregular_selection_duplicates_curriculum_and_staff_review(): void
    {
        $a = $this->f['application'];
        $a->update(['classification' => 'irregular']);
        Sanctum::actingAs($this->f['user']);
        $id = $this->f['subjects'][0]->id;
        $this->action('subjects', ['subject_ids' => [$id, $id]])->assertUnprocessable();
        $this->action('subjects', ['subject_ids' => [999999]])->assertUnprocessable();
        $this->action('subjects', ['subject_ids' => [$id]])->assertOk()->assertJsonPath('data.load_reviewed_at', null);
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertForbidden();
        $this->action('finalize')->assertForbidden();
        Sanctum::actingAs($this->f['registrar']);
        $this->action('subjects', ['subject_ids' => [$id]])->assertOk()->assertJsonPath('data.load_reviewed_by', $this->f['registrar']->id);
        $this->getJson($this->base().'/applications/'.$a->id)->assertJsonPath('data.total_units', 3);
    }

    public function test_cross_year_irregular_load_requires_a_real_teaching_assignment(): void
    {
        $this->f['application']->update(['classification' => 'irregular']);
        $subject = $this->f['subjects'][2];

        $this->action('subjects', ['subject_ids' => [$subject->id]])->assertUnprocessable()
            ->assertJsonPath('message', "Choose an active teaching section for {$subject->subject_code} before reviewing this cross-year load.");

        $this->assertDatabaseMissing('enrollments', ['student_id' => $this->f['student']->id, 'academic_year_id' => $this->f['year']->id]);
        $this->assertSame('approved', $this->f['application']->fresh()->status);
    }

    public function test_cross_year_irregular_subject_joins_its_teaching_section_roster_and_student_record(): void
    {
        $this->f['application']->update(['classification' => 'irregular']);
        $subject = $this->f['subjects'][2];
        $teachingSection = Section::create([
            'course_id' => $this->f['course']->id,
            'curriculum_id' => $this->f['curriculum']->id,
            'academic_year_id' => $this->f['year']->id,
            'semester_id' => $this->f['semester']->id,
            'section_name' => 'AC-YEAR-2', 'year_level' => 2, 'capacity' => 2, 'status' => 'open',
        ]);
        $assignmentId = $this->schedule(['section_id' => $teachingSection->id, 'subject_id' => $subject->id])
            ->assertCreated()->json('data.id');
        $this->getJson($this->base().'/applications/'.$this->f['application']->id)
            ->assertOk()->assertJsonPath("data.load.teaching_options.{$subject->id}.0.id", $assignmentId);

        $this->action('subjects', ['subject_ids' => [$subject->id], 'teaching_assignments' => [$subject->id => $assignmentId]])->assertOk();
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
        $this->action('finalize')->assertOk();

        $enrollment = Enrollment::where('student_id', $this->f['student']->id)->firstOrFail();
        $this->assertSame($this->f['section']->id, $enrollment->section_id);
        $this->assertDatabaseHas('enrollment_subjects', [
            'enrollment_id' => $enrollment->id, 'subject_id' => $subject->id,
            'section_subject_id' => $assignmentId, 'professor_id' => $this->f['professor']->id,
        ]);
        $this->getJson($this->base().'/records/'.$enrollment->id)
            ->assertOk()->assertJsonPath('data.subjects.0.teaching_section', 'AC-YEAR-2');
        $workspace = app(GradingService::class)->openWorkspace($this->f['professorUser'], SectionSubject::findOrFail($assignmentId));
        $this->assertSame($this->f['student']->student_number, $workspace['roster']->first()->student_number);
    }

    public function test_cross_year_irregular_load_cannot_overfill_its_teaching_section(): void
    {
        $this->f['application']->update(['classification' => 'irregular']);
        $subject = $this->f['subjects'][2];
        $teachingSection = Section::create([
            'course_id' => $this->f['course']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id,
            'section_name' => 'AC-FULL-2', 'year_level' => 2, 'capacity' => 1, 'status' => 'open',
        ]);
        $assignmentId = $this->schedule(['section_id' => $teachingSection->id, 'subject_id' => $subject->id])
            ->assertCreated()->json('data.id');
        $other = User::factory()->create(['role_id' => Role::where('role_name', Role::STUDENT)->value('id')]);
        $profile = $other->profile()->create(['first_name' => 'Already', 'last_name' => 'Enrolled', 'gender' => 'Prefer not to say']);
        $student = Student::create([
            'user_id' => $other->id, 'user_profile_id' => $profile->id,
            'course_id' => $this->f['course']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'student_number' => 'ACADEMIC-YEAR2-OCCUPIED', 'year_level' => 2,
            'admission_date' => now()->toDateString(), 'student_status' => 'regular',
        ]);
        Enrollment::create([
            'student_id' => $student->id, 'section_id' => $teachingSection->id,
            'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id,
            'enrollment_date' => now()->toDateString(), 'status' => 'enrolled',
        ]);

        $this->action('subjects', ['subject_ids' => [$subject->id], 'teaching_assignments' => [$subject->id => $assignmentId]])->assertOk();
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
        $this->action('finalize')->assertConflict()
            ->assertJsonPath('message', 'The teaching section AC-FULL-2 is full.');
        $this->assertDatabaseMissing('enrollments', ['student_id' => $this->f['student']->id, 'academic_year_id' => $this->f['year']->id]);
    }

    public function test_cross_year_irregular_load_rejects_overlapping_student_class_times(): void
    {
        $this->f['application']->update(['classification' => 'irregular']);
        $subject = $this->f['subjects'][2];
        $teachingSection = Section::create([
            'course_id' => $this->f['course']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id,
            'section_name' => 'AC-CONFLICT-2', 'year_level' => 2, 'capacity' => 2, 'status' => 'open',
        ]);
        $assignmentId = $this->schedule([
            'section_id' => $teachingSection->id, 'subject_id' => $subject->id,
            'start_time' => '10:00', 'end_time' => '11:00',
        ])->assertCreated()->json('data.id');
        $this->schedule()->assertCreated();
        SectionSubject::findOrFail($assignmentId)->meetings()->update(['start_time' => '09:00', 'end_time' => '10:00']);

        $this->action('subjects', [
            'subject_ids' => [$this->f['subjects'][0]->id, $subject->id],
            'teaching_assignments' => [$subject->id => $assignmentId],
        ])->assertOk();
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
        $this->action('finalize')->assertConflict()
            ->assertJsonPath('message', 'The selected teaching sections have overlapping class times. Choose a different section before finalizing.');
    }

    public function test_same_year_irregular_load_still_finalizes(): void
    {
        $this->f['application']->update(['classification' => 'irregular']);
        $subject = $this->f['subjects'][0];

        $this->action('subjects', ['subject_ids' => [$subject->id]])->assertOk();
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
        $this->action('finalize')->assertOk();

        $enrollment = Enrollment::where('student_id', $this->f['student']->id)->firstOrFail();
        $this->assertDatabaseHas('enrollment_subjects', [
            'enrollment_id' => $enrollment->id,
            'subject_id' => $subject->id,
            'subject_status' => 'enrolled',
        ]);
    }

    public function test_completed_subjects_and_missing_prerequisites_are_blocked(): void
    {
        $this->f['application']->update(['classification' => 'irregular']);
        $subject = $this->f['subjects'][1];
        $subject->update(['prerequisite_subject_id' => $this->f['subjects'][0]->id]);
        $this->action('subjects', ['subject_ids' => [$subject->id]])->assertUnprocessable();
        $previous = AcademicYear::create(['school_year' => 'PRIOR-ACADEMIC', 'start_date' => '2024-01-01', 'end_date' => '2024-12-31', 'status' => 'completed']);
        $e = Enrollment::create(['student_id' => $this->f['student']->id, 'section_id' => $this->f['section']->id, 'academic_year_id' => $previous->id, 'semester_id' => $this->f['semester']->id, 'enrollment_date' => '2024-06-01', 'status' => 'completed']);
        EnrollmentSubject::create(['enrollment_id' => $e->id, 'subject_id' => $this->f['subjects'][0]->id, 'subject_status' => 'completed', 'remarks' => 'Passed']);
        $this->action('subjects', ['subject_ids' => [$subject->id]])->assertOk();
        $this->action('subjects', ['subject_ids' => [$this->f['subjects'][0]->id]])->assertUnprocessable();
    }

    public function test_transferee_returnee_loads_require_staff_and_preserve_classification(): void
    {
        foreach (['transferee', 'returnee'] as $classification) {
            $this->f['application']->update(['classification' => $classification]);
            Sanctum::actingAs($this->f['user']);
            $this->action('subjects', ['subject_ids' => [$this->f['subjects'][0]->id]])->assertForbidden();
            Sanctum::actingAs($this->f['registrar']);
            $this->action('subjects', ['subject_ids' => [$this->f['subjects'][0]->id]])->assertOk()->assertJsonPath('data.classification', $classification);
        }
    }

    public function test_unapproved_stale_and_ineligible_finalizations_fail(): void
    {
        $this->f['application']->update(['status' => 'submitted']);
        $this->action('finalize')->assertConflict();
        $this->f['application']->update(['status' => 'approved']);
        $this->prepare();
        $this->postJson($this->base().'/applications/'.$this->f['application']->id.'/finalize', ['version' => 1, 'confirmed' => true])->assertConflict();
        $this->f['student']->update(['student_status' => 'leave_of_absence']);
        $this->action('finalize')->assertUnprocessable();
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_capacity_reservations_and_stale_assignments_are_enforced(): void
    {
        $this->f['section']->update(['capacity' => 1]);
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
        $user = User::factory()->create(['role_id' => Role::where('role_name', Role::STUDENT)->value('id')]);
        $profile = $user->profile()->create(['first_name' => 'Second', 'last_name' => 'Student', 'gender' => 'Prefer not to say']);
        $s = Student::create(['user_id' => $user->id, 'user_profile_id' => $profile->id, 'course_id' => $this->f['course']->id, 'curriculum_id' => $this->f['curriculum']->id, 'student_number' => 'ACADEMIC-SECOND', 'year_level' => 1, 'admission_date' => now()->toDateString(), 'student_status' => 'regular']);
        $a = $this->f['application']->replicate();
        $a->student_id = $s->id;
        $a->owner_user_id = $user->id;
        $a->section_id = null;
        $a->save();
        $this->postJson($this->base().'/applications/'.$a->id.'/assign', ['version' => $a->version, 'section_id' => $this->f['section']->id])->assertConflict();
        $this->getJson($this->base().'/sections')->assertJsonPath('data.data.0.reserved_count', 1);
    }

    public function test_finalization_audit_failure_rolls_back_all_records_and_notifications(): void
    {
        $this->prepare();
        $notices = DB::table('notifications')->count();
        EnrollmentWorkflowEvent::creating(function ($event) {
            if ($event->action === 'enrollment.finalized') {
                throw new \RuntimeException('private test failure');
            }
        });
        $this->action('finalize')->assertStatus(500)->assertDontSee('private test failure');
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseCount('enrollment_subjects', 0);
        $this->assertDatabaseCount('notifications', $notices);
        $this->assertNull($this->f['application']->fresh()->enrollment_id);
    }

    public function test_existing_term_enrollment_is_not_overwritten(): void
    {
        $this->prepare();
        Enrollment::create(['student_id' => $this->f['student']->id, 'section_id' => $this->f['section']->id, 'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id, 'enrollment_date' => now()->toDateString(), 'status' => 'cancelled']);
        $this->action('finalize')->assertConflict();
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('enrollment_subjects', 0);
    }

    public function test_schedule_conflicts_for_section_professor_room_and_adjacent_classes(): void
    {
        $this->schedule()->assertCreated();
        $this->schedule(['subject_id' => $this->f['subjects'][1]->id, 'start_time' => '09:30', 'end_time' => '10:30', 'room' => 'Different'])->assertConflict();
        $other = $this->f['section']->replicate();
        $other->section_name = 'OTHER';
        $other->save();
        $this->schedule(['section_id' => $other->id, 'room' => 'Different'])->assertConflict();
        $pu = User::factory()->create(['role_id' => Role::where('role_name', Role::PROFESSOR)->value('id')]);
        $pp = $pu->profile()->create(['first_name' => 'Other', 'last_name' => 'Professor', 'gender' => 'Prefer not to say']);
        $p = Professor::create(['user_id' => $pu->id, 'user_profile_id' => $pp->id, 'department_id' => $this->f['department']->id, 'employee_number' => 'OTHER-P', 'status' => 'active']);
        $this->schedule(['section_id' => $other->id, 'professor_id' => $p->id, 'room' => ' ac room '])->assertConflict();
        $this->schedule(['subject_id' => $this->f['subjects'][1]->id, 'start_time' => '10:00', 'end_time' => '11:00'])->assertCreated();
        $this->schedule(['subject_id' => $this->f['subjects'][2]->id, 'start_time' => '11:00', 'end_time' => '10:00'])->assertUnprocessable();
        $this->schedule(['day' => 'Invalid'])->assertUnprocessable();
    }

    public function test_schedule_availability_is_read_only_structured_and_uses_the_save_conflict_rules(): void
    {
        $this->assertDatabaseMissing('enrollments', ['section_id' => $this->f['section']->id]);
        $this->schedule()->assertCreated();
        $existing = SectionSubject::with('meetings')->firstOrFail();
        $assignmentCount = SectionSubject::count();
        $meetingCount = DB::table('section_subject_meetings')->count();

        $otherSection = $this->f['section']->replicate();
        $otherSection->section_name = 'LIVE-CHECK';
        $otherSection->save();
        $otherUser = User::factory()->create(['role_id' => Role::where('role_name', Role::PROFESSOR)->value('id')]);
        $otherProfile = $otherUser->profile()->create(['first_name' => 'Available', 'last_name' => 'Professor', 'gender' => 'Prefer not to say']);
        $otherProfessor = Professor::create(['user_id' => $otherUser->id, 'user_profile_id' => $otherProfile->id, 'department_id' => $this->f['department']->id, 'employee_number' => 'LIVE-P', 'status' => 'active']);
        $base = [
            'section_id' => $this->f['section']->id,
            'subject_id' => $this->f['subjects'][1]->id,
            'professor_id' => $otherProfessor->id,
            'room' => 'Different Room',
            'meetings' => [
                ['day' => 'Monday', 'start_time' => '09:30', 'end_time' => '10:30'],
                ['day' => 'Tuesday', 'start_time' => '09:30', 'end_time' => '10:30'],
            ],
        ];

        $this->postJson($this->base().'/schedules/availability', $base)
            ->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('data.meetings.0.available', false)
            ->assertJsonPath('data.meetings.0.conflicts.0.type', 'section')
            ->assertJsonPath('data.meetings.0.conflicts.0.existing.subject.code', $this->f['subjects'][0]->subject_code)
            ->assertJsonPath('data.meetings.1.available', true);

        $this->postJson($this->base().'/schedules/availability', array_replace($base, [
            'section_id' => $otherSection->id,
            'professor_id' => $this->f['professor']->id,
            'room' => ' ac room ',
            'meetings' => [['day' => 'Monday', 'start_time' => '09:30', 'end_time' => '10:30']],
        ]))->assertOk()
            ->assertJsonPath('data.meetings.0.conflicts.0.type', 'professor')
            ->assertJsonPath('data.meetings.0.conflicts.1.type', 'room')
            ->assertJsonPath('data.meetings.0.conflicts.0.existing.section.name', $this->f['section']->section_name);

        $this->postJson($this->base().'/schedules/availability', array_replace($base, [
            'meetings' => [['day' => 'Monday', 'start_time' => '10:00', 'end_time' => '11:00']],
        ]))->assertOk()->assertJsonPath('data.available', true);

        $this->postJson($this->base().'/schedules/availability', array_replace($base, [
            'meetings' => [
                ['day' => 'Wednesday', 'start_time' => '11:00', 'end_time' => '12:00'],
                ['day' => 'Wednesday', 'start_time' => '11:30', 'end_time' => '12:30'],
            ],
        ]))->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('data.meetings.0.conflicts.0.type', 'batch')
            ->assertJsonPath('data.meetings.1.conflicts.0.type', 'batch');

        $this->postJson($this->base().'/schedules/availability', [
            'schedule_id' => $existing->id,
            'section_id' => $existing->section_id,
            'subject_id' => $existing->subject_id,
            'professor_id' => $existing->professor_id,
            'room' => $existing->room,
            'meetings' => $existing->meetings->map(fn ($meeting) => [
                'day' => $meeting->day,
                'start_time' => substr($meeting->start_time, 0, 5),
                'end_time' => substr($meeting->end_time, 0, 5),
            ])->all(),
        ])->assertOk()->assertJsonPath('data.available', true);

        $this->assertSame($assignmentCount, SectionSubject::count());
        $this->assertSame($meetingCount, DB::table('section_subject_meetings')->count());

        Sanctum::actingAs($this->f['user']);
        $this->withHeader('X-CDM-Client', 'desktop')->postJson($this->base().'/schedules/availability', $base)->assertForbidden();
    }

    public function test_post_completes_an_existing_unscheduled_teaching_assignment(): void
    {
        $assignment = SectionSubject::create([
            'section_id' => $this->f['section']->id,
            'subject_id' => $this->f['subjects'][0]->id,
            'professor_id' => $this->f['professor']->id,
        ]);

        $payload = [
            'assignment_id' => $assignment->id,
            'section_id' => $this->f['section']->id,
            'subject_id' => $this->f['subjects'][0]->id,
            'professor_id' => $this->f['professor']->id,
            'day' => 'Tuesday',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'room' => 'Room 101',
        ];

        $this->postJson($this->base().'/schedules', $payload)
            ->assertCreated()
            ->assertJsonPath('data.id', $assignment->id)
            ->assertJsonPath('data.day', 'Tuesday')
            ->assertJsonPath('data.room', 'ROOM 101');

        $this->assertDatabaseCount('section_subjects', 1);
        $this->assertDatabaseHas('section_subjects', [
            'id' => $assignment->id,
            'professor_id' => $this->f['professor']->id,
            'day' => 'Tuesday',
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'room' => 'ROOM 101',
            'version' => 2,
        ]);

        $this->postJson($this->base().'/schedules', $payload)
            ->assertConflict()
            ->assertJsonPath('message', 'This subject already has a schedule. Reload before continuing.');
        $this->assertDatabaseCount('section_subjects', 1);
    }

    public function test_add_schedule_without_assignment_id_configures_pending_subject_instead_of_duplicating_it(): void
    {
        $assignment = SectionSubject::create([
            'section_id' => $this->f['section']->id,
            'subject_id' => $this->f['subjects'][0]->id,
            'professor_id' => $this->f['professor']->id,
        ]);

        $this->schedule(['day' => 'Wednesday', 'room' => 'Room 225'])
            ->assertCreated()
            ->assertJsonPath('data.id', $assignment->id)
            ->assertJsonPath('data.day', 'Wednesday');

        $this->assertDatabaseCount('section_subjects', 1);
        $this->schedule(['day' => 'Thursday', 'room' => 'Room 226'])
            ->assertConflict()
            ->assertJsonPath('message', 'This subject already has a schedule. Use Edit instead.');
    }

    public function test_general_schedule_lists_assignments_across_sections_and_filters_academic_context(): void
    {
        $this->schedule()->assertCreated();
        SectionSubject::create([
            'section_id' => $this->f['section']->id,
            'subject_id' => $this->f['subjects'][1]->id,
            'professor_id' => $this->f['professor']->id,
        ]);
        $otherSection = $this->f['section']->replicate();
        $otherSection->section_name = 'GENERAL-2B';
        $otherSection->save();
        SectionSubject::create([
            'section_id' => $otherSection->id,
            'subject_id' => $this->f['subjects'][0]->id,
            'professor_id' => $this->f['professor']->id,
        ]);

        $url = $this->base().'/schedules/overview';
        $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.data.0.section.section_name', 'GENERAL-2B')
            ->assertJsonPath('data.data.0.section.course.course_code', $this->f['course']->course_code);
        $this->getJson($url.'?course_id='.$this->f['course']->id.'&academic_year_id='.$this->f['section']->academic_year_id.'&year_level=1')
            ->assertOk()
            ->assertJsonPath('data.total', 3);
        $this->getJson($url.'?year_level=2')->assertOk()->assertJsonPath('data.total', 0);

        Sanctum::actingAs($this->f['user']);
        $this->getJson($url)->assertForbidden();
    }

    public function test_schedule_versions_edits_deletion_and_referenced_protection(): void
    {
        $this->prepare();
        $s = SectionSubject::first();
        $payload = $s->only(['section_id', 'subject_id', 'professor_id', 'day', 'room', 'version']);
        $payload += ['start_time' => '08:00', 'end_time' => '09:00'];
        $this->putJson($this->base().'/schedules/'.$s->id, $payload)->assertOk();
        $this->putJson($this->base().'/schedules/'.$s->id, $payload)->assertConflict();
        $this->action('finalize')->assertOk();
        $this->deleteJson($this->base().'/schedules/'.$s->id, ['version' => $s->fresh()->version, 'confirmed' => true])->assertConflict();
    }

    public function test_staff_reassignment_transfers_draft_grading_and_all_professor_scopes(): void
    {
        $this->prepare();
        $this->action('finalize')->assertOk();
        $assignment = SectionSubject::query()->where('subject_id', $this->f['subjects'][0]->id)->firstOrFail();

        Sanctum::actingAs($this->f['professorUser']);
        $sheet = $this->withHeader('X-CDM-Client', 'web')->postJson('/api/grading/classes/'.$assignment->id.'/workspace')
            ->assertOk()
            ->json('data.sheet');

        $otherUser = User::factory()->create(['role_id' => Role::where('role_name', Role::PROFESSOR)->value('id')]);
        $otherProfile = $otherUser->profile()->create(['first_name' => 'Replacement', 'last_name' => 'Professor', 'gender' => 'Prefer not to say']);
        $other = Professor::create(['user_id' => $otherUser->id, 'user_profile_id' => $otherProfile->id, 'department_id' => $this->f['department']->id, 'employee_number' => 'REASSIGN-P', 'status' => 'active']);
        $payload = [
            'section_id' => $assignment->section_id,
            'subject_id' => $assignment->subject_id,
            'professor_id' => $other->id,
            'day' => $assignment->day,
            'start_time' => substr($assignment->start_time, 0, 5),
            'end_time' => substr($assignment->end_time, 0, 5),
            'room' => $assignment->room,
            'version' => $assignment->version,
        ];

        Sanctum::actingAs($this->f['registrar']);
        $this->withHeader('X-CDM-Client', 'web')->putJson($this->base().'/schedules/'.$assignment->id, $payload)->assertForbidden();
        $this->withHeader('X-CDM-Client', 'desktop')->putJson($this->base().'/schedules/'.$assignment->id, $payload)
            ->assertOk()
            ->assertJsonPath('data.professor_id', $other->id);
        $this->assertDatabaseHas('grade_sheets', ['id' => $sheet['id'], 'professor_id' => $other->id, 'status' => 'draft']);
        $this->assertDatabaseHas('enrollment_subjects', ['subject_id' => $assignment->subject_id, 'professor_id' => $other->id]);

        $secondAssignment = SectionSubject::query()->where('subject_id', $this->f['subjects'][1]->id)->firstOrFail();
        $this->withHeader('X-CDM-Client', 'desktop')->putJson($this->base().'/schedules/'.$secondAssignment->id, [
            'section_id' => $secondAssignment->section_id,
            'subject_id' => $secondAssignment->subject_id,
            'professor_id' => $other->id,
            'day' => $secondAssignment->day,
            'start_time' => substr($secondAssignment->start_time, 0, 5),
            'end_time' => substr($secondAssignment->end_time, 0, 5),
            'room' => $secondAssignment->room,
            'version' => $secondAssignment->version,
        ])->assertOk()->assertJsonPath('data.professor_id', $other->id);

        $this->f['section']->update(['adviser_id' => $this->f['professor']->id]);
        Sanctum::actingAs($this->f['professorUser']);
        $this->withHeader('X-CDM-Client', 'web')->getJson('/api/grading/classes')->assertOk()->assertJsonPath('data.total', 0);
        $this->withHeader('X-CDM-Client', 'web')->postJson('/api/grading/classes/'.$assignment->id.'/workspace')->assertNotFound();
        $this->withHeader('X-CDM-Client', 'web')->getJson($this->base().'/professor/sections/'.$this->f['section']->id)->assertNotFound();
        $this->withHeader('X-CDM-Client', 'web')->putJson($this->base().'/schedules/'.$assignment->id, $payload)->assertForbidden();

        Sanctum::actingAs($otherUser);
        $this->withHeader('X-CDM-Client', 'web')->getJson('/api/grading/classes')->assertOk()->assertJsonPath('data.total', 2);
        $this->withHeader('X-CDM-Client', 'web')->postJson('/api/grading/classes/'.$assignment->id.'/workspace')->assertOk();
        $this->withHeader('X-CDM-Client', 'web')->getJson($this->base().'/professor/sections/'.$this->f['section']->id)->assertOk();

        Sanctum::actingAs($this->f['user']);
        $this->withHeader('X-CDM-Client', 'web')->putJson($this->base().'/schedules/'.$assignment->id, $payload)->assertForbidden();

        $guest = User::factory()->create(['role_id' => Role::firstOrCreate(['role_name' => Role::GUEST])->id]);
        Sanctum::actingAs($guest);
        $this->withHeader('X-CDM-Client', 'web')->putJson($this->base().'/schedules/'.$assignment->id, $payload)->assertForbidden();

        $admin = User::factory()->create(['role_id' => Role::firstOrCreate(['role_name' => Role::ADMIN])->id]);
        $current = $assignment->fresh();
        Sanctum::actingAs($admin);
        $this->withHeader('X-CDM-Client', 'desktop')->putJson($this->base().'/schedules/'.$assignment->id, array_replace($payload, [
            'professor_id' => $this->f['professor']->id,
            'version' => $current->version,
        ]))->assertOk()->assertJsonPath('data.professor_id', $this->f['professor']->id);

        GradeSheet::findOrFail($sheet['id'])->update(['status' => 'published']);
        $current = $assignment->fresh();
        Sanctum::actingAs($this->f['registrar']);
        $this->withHeader('X-CDM-Client', 'desktop')->putJson($this->base().'/schedules/'.$assignment->id, array_replace($payload, [
            'version' => $current->version,
        ]))->assertConflict()->assertJsonPath('message', 'A submitted, approved, or published grade sheet prevents Professor reassignment.');
        $this->assertDatabaseHas('section_subjects', ['id' => $assignment->id, 'professor_id' => $this->f['professor']->id]);
        $this->assertDatabaseHas('grade_sheets', ['id' => $sheet['id'], 'professor_id' => $this->f['professor']->id, 'status' => 'published']);
    }

    public function test_both_staff_can_manage_sections_and_invalid_year_or_capacity_fails(): void
    {
        foreach ([Role::ADMIN, Role::REGISTRAR_STAFF] as $i => $role) {
            $u = User::factory()->create(['role_id' => Role::firstOrCreate(['role_name' => $role])->id]);
            Sanctum::actingAs($u);
            $payload = ['course_id' => $this->f['course']->id, 'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id, 'section_name' => 'NEW-'.$i, 'year_level' => 1, 'capacity' => 20, 'status' => 'open'];
            $s = $this->postJson($this->base().'/sections', $payload)->assertCreated()->json('data');
            $this->putJson($this->base().'/sections/'.$s['id'], $payload + ['version' => 1])->assertOk();
            $this->postJson($this->base().'/sections', array_replace($payload, ['year_level' => 20]))->assertUnprocessable();
        }
        $this->action('assign', ['section_id' => $this->f['section']->id])->assertOk();
        $s = $this->f['section']->fresh();
        $this->putJson($this->base().'/sections/'.$s->id, array_replace($s->toArray(), ['capacity' => 0]))->assertUnprocessable();
    }

    public function test_ownership_professor_rosters_staff_equality_and_cor_boundaries(): void
    {
        $this->prepare();
        $a = $this->action('finalize')->assertOk()->json('data');
        foreach ([Role::ADMIN, Role::REGISTRAR_STAFF] as $role) {
            $u = User::factory()->create(['role_id' => Role::firstOrCreate(['role_name' => $role])->id]);
            Sanctum::actingAs($u);
            $this->getJson($this->base().'/records?search='.urlencode($this->f['student']->student_number).'&sort=name&classification=regular')->assertOk()->assertJsonPath('data.total', 1);
            $this->getJson($this->base().'/records/'.$a['enrollment_id'])->assertOk();
        }
        foreach ([Role::GUEST, Role::STUDENT, Role::PROFESSOR] as $role) {
            $u = User::factory()->create(['role_id' => Role::where('role_name', $role)->value('id')]);
            Sanctum::actingAs($u);
            $this->getJson($this->base().'/sections')->assertForbidden();
            $this->getJson($this->base().'/records/'.$a['enrollment_id'])->assertStatus($role === Role::STUDENT ? 404 : 403);
        }
        Sanctum::actingAs($this->f['professorUser']);
        $this->getJson($this->base().'/professor')->assertOk()->assertJsonPath('data.total', 1);
        $this->withHeader('X-CDM-Client', 'mobile')->getJson($this->base().'/professor')
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->withHeader('X-CDM-Client', 'web')->getJson($this->base().'/professor/sections/'.$this->f['section']->id)->assertOk()->assertJsonPath('data.total', 1);
        foreach (['regular', 'irregular', 'transferee', 'returnee'] as $classification) {
            $this->f['application']->update(['classification' => $classification]);
            $this->getJson($this->base().'/professor/sections/'.$this->f['section']->id.'?classification='.$classification)
                ->assertOk()->assertJsonPath('data.total', 1)
                ->assertJsonPath('data.data.0.application.classification', $classification);
        }
        $this->getJson($this->base().'/professor/sections/'.$this->f['section']->id.'?classification=regular')
            ->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson($this->base().'/professor/sections/'.$this->f['section']->id.'?search='.urlencode($this->f['student']->student_number))
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson($this->base().'/professor/sections/'.$this->f['section']->id.'?search=unknown-student')
            ->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson($this->base().'/professor/sections/'.$this->f['section']->id.'?classification=invalid')
            ->assertUnprocessable();
        $this->f['application']->update(['classification' => 'regular']);

        $unrelatedUser = User::factory()->create(['role_id' => Role::where('role_name', Role::STUDENT)->value('id')]);
        $unrelatedProfile = $unrelatedUser->profile()->create(['first_name' => 'Unrelated', 'last_name' => 'Student', 'gender' => 'Prefer not to say']);
        $unrelatedStudent = Student::create([
            'user_id' => $unrelatedUser->id,
            'user_profile_id' => $unrelatedProfile->id,
            'course_id' => $this->f['course']->id,
            'curriculum_id' => $this->f['curriculum']->id,
            'student_number' => 'UNRELATED-SUBJECT',
            'year_level' => 1,
            'admission_date' => now()->toDateString(),
            'student_status' => 'regular',
        ]);
        $unrelatedEnrollment = Enrollment::create([
            'student_id' => $unrelatedStudent->id,
            'section_id' => $this->f['section']->id,
            'academic_year_id' => $this->f['year']->id,
            'semester_id' => $this->f['semester']->id,
            'enrollment_date' => now()->toDateString(),
            'status' => 'enrolled',
        ]);
        EnrollmentSubject::create([
            'enrollment_id' => $unrelatedEnrollment->id,
            'subject_id' => $this->f['subjects'][2]->id,
            'subject_status' => 'enrolled',
        ]);
        $this->getJson($this->base().'/professor/sections/'.$this->f['section']->id)
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonMissing(['student_number' => 'UNRELATED-SUBJECT']);
        EnrollmentSubject::create([
            'enrollment_id' => $unrelatedEnrollment->id,
            'subject_id' => $this->f['subjects'][0]->id,
            'subject_status' => 'enrolled',
        ]);
        $unrelatedStudent->update(['student_status' => 'graduated']);
        $this->getJson($this->base().'/professor/sections/'.$this->f['section']->id.'?classification=other')
            ->assertOk()->assertJsonPath('data.total', 1);

        $other = $this->f['section']->replicate();
        $other->section_name = 'UNASSIGNED';
        $other->save();
        $this->getJson($this->base().'/professor/sections/'.$other->id)->assertNotFound();
        $staff = $this->f['registrar'];
        $staff->update(['status' => 'inactive']);
        Sanctum::actingAs($staff);
        $this->getJson($this->base().'/sections')->assertForbidden();
    }

    public function test_professor_timetable_contains_all_own_sections_and_no_other_professors_assignments(): void
    {
        $secondSection = $this->f['section']->replicate();
        $secondSection->section_name = 'SECOND-YEAR';
        $secondSection->year_level = 2;
        $secondSection->save();
        $own = SectionSubject::create([
            'section_id' => $secondSection->id,
            'subject_id' => $this->f['subjects'][0]->id,
            'professor_id' => $this->f['professor']->id,
            'day' => 'Tuesday', 'start_time' => '09:00:00', 'end_time' => '10:00:00', 'room' => '201',
        ]);
        $own->meetings()->create(['day' => 'Tuesday', 'start_time' => '09:00:00', 'end_time' => '10:00:00', 'room' => '201']);
        $otherUser = User::factory()->create(['role_id' => Role::where('role_name', Role::PROFESSOR)->value('id')]);
        $otherProfile = $otherUser->profile()->create(['first_name' => 'Other', 'last_name' => 'Professor', 'gender' => 'Prefer not to say']);
        $other = Professor::create(['user_id' => $otherUser->id, 'user_profile_id' => $otherProfile->id, 'department_id' => $this->f['department']->id, 'employee_number' => 'OTHER-TIMETABLE', 'status' => 'active']);
        $hidden = SectionSubject::create([
            'section_id' => $this->f['section']->id,
            'subject_id' => $this->f['subjects'][1]->id,
            'professor_id' => $other->id,
            'day' => 'Wednesday', 'start_time' => '10:00:00', 'end_time' => '11:00:00', 'room' => '202',
        ]);

        Sanctum::actingAs($this->f['professorUser']);
        $this->withHeader('X-CDM-Client', 'web')->getJson($this->base().'/professor/timetable')
            ->assertOk()
            ->assertJsonPath('data.0.id', $own->id)
            ->assertJsonPath('data.0.section.year_level', 2)
            ->assertJsonPath('data.0.meetings', [])
            ->assertJsonPath('data.0.schedule_status', 'pending')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.professor_id', $this->f['professor']->id);

        Sanctum::actingAs($this->f['registrar']);
        $this->withHeader('X-CDM-Client', 'desktop')->postJson($this->base().'/schedules/'.$own->id.'/publish', [
            'version' => $own->version, 'confirmed' => true,
        ])->assertOk();
        Sanctum::actingAs($this->f['professorUser']);
        $this->withHeader('X-CDM-Client', 'web')->getJson($this->base().'/professor/timetable')
            ->assertOk()
            ->assertJsonPath('data.0.meetings.0.day', 'Tuesday')
            ->assertJsonPath('data.0.schedule_status', 'scheduled');
    }
}
