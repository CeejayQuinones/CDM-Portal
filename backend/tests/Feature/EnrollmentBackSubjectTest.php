<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\EnrollmentSubject;
use App\Models\Grade;
use App\Models\GradingPeriod;
use App\Models\Section;
use App\Models\Semester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

class EnrollmentBackSubjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_registrar_can_group_retakes_publish_an_offering_and_audit_an_add_drop_amendment(): void
    {
        $f = EnrollmentAcademicFixture::create('back-subject');
        $subject = $f['subjects'][0];
        $otherSemester = Semester::create(['semester_name' => 'Earlier curriculum semester', 'semester_order' => 2, 'status' => 'active']);
        $subject->update(['semester_id' => $otherSemester->id]);
        // The failed result belongs to a prior term; the class is opened in the current term.
        $priorYear = AcademicYear::create([
            'school_year' => '2024-2025', 'start_date' => '2024-06-01', 'end_date' => '2025-05-31', 'status' => 'completed',
        ]);
        $prior = Enrollment::create([
            'student_id' => $f['student']->id, 'section_id' => $f['section']->id,
            'academic_year_id' => $priorYear->id, 'semester_id' => $f['semester']->id,
            'enrollment_date' => '2024-06-01', 'status' => 'completed',
        ]);
        EnrollmentSubject::create([
            'enrollment_id' => $prior->id, 'subject_id' => $subject->id,
            'subject_status' => 'completed', 'remarks' => 'Failed', 'final_grade' => 5,
        ]);

        Sanctum::actingAs($f['user']);
        $petitionId = $this->postJson('/api/enrollment/academic/petitions/mine', [
            'subject_id' => $subject->id, 'petition_type' => 'retake',
        ])->assertCreated()->json('data.id');
        $this->getJson('/api/enrollment/academic/back-subjects')->assertForbidden();

        Sanctum::actingAs($f['registrar']);
        $this->patchJson('/api/enrollment/academic/petitions/'.$petitionId.'/review', ['decision' => 'endorsed'])->assertOk();
        $this->getJson('/api/enrollment/academic/back-subjects')->assertOk()
            ->assertJsonPath('data.data.0.subject_code', $subject->subject_code)
            ->assertJsonPath('data.data.0.endorsed_count', 1);
        $scope = [
            'period_id' => $f['period']->id, 'subject_id' => $subject->id,
            'course_id' => $f['course']->id, 'curriculum_id' => $f['curriculum']->id,
        ];
        $this->getJson('/api/enrollment/academic/back-subjects/group?'.http_build_query($scope))->assertOk()
            ->assertJsonPath('data.petitions.data.0.enrollment_state', 'approved_application');

        $section = Section::create([
            'course_id' => $f['course']->id, 'curriculum_id' => $f['curriculum']->id,
            'academic_year_id' => $f['year']->id, 'semester_id' => $f['semester']->id,
            'section_name' => 'BACK-1A', 'year_level' => 1, 'capacity' => 2, 'status' => 'open',
        ]);
        Section::create([
            'course_id' => $f['course']->id, 'curriculum_id' => $f['curriculum']->id,
            'academic_year_id' => $f['year']->id, 'semester_id' => $f['semester']->id,
            'section_name' => 'BACK-2A', 'year_level' => 2, 'capacity' => 2, 'status' => 'open',
        ]);
        // The workbench asks the server for sections that can teach this subject, not one unfiltered page.
        $sectionNames = $this->getJson('/api/enrollment/academic/sections?'.http_build_query([
            'course_id' => $f['course']->id, 'curriculum_id' => $f['curriculum']->id, 'year_level' => 1,
            'academic_year_id' => $f['year']->id, 'semester_id' => $f['semester']->id, 'status' => 'open', 'search' => 'BACK',
        ]))->assertOk()->json('data.data.*.section_name');
        $this->assertSame(['BACK-1A'], $sectionNames);
        $this->getJson('/api/enrollment/academic/schedules?section_id='.$section->id)->assertOk()
            ->assertJsonPath('data.subjects.0.id', $subject->id);
        $assignmentId = $this->postJson('/api/enrollment/academic/schedules', [
            'section_id' => $section->id, 'subject_id' => $subject->id,
            'professor_id' => $f['professor']->id, 'day' => 'Monday',
            'start_time' => '09:00', 'end_time' => '10:00', 'room' => 'Back Subject Room',
        ])->assertCreated()->json('data.id');
        $current = Enrollment::create([
            'student_id' => $f['student']->id, 'section_id' => $f['section']->id,
            'academic_year_id' => $f['year']->id, 'semester_id' => $f['semester']->id,
            'enrollment_date' => now()->toDateString(), 'status' => 'enrolled',
        ]);
        $amendUrl = '/api/enrollment/academic/back-subjects/petitions/'.$petitionId.'/amend';
        $payload = ['action' => 'add', 'assignment_id' => $assignmentId, 'reason' => 'Verified failed result and available class.', 'confirmed' => true];
        $this->postJson($amendUrl, $payload)->assertConflict();
        $this->postJson('/api/enrollment/academic/schedules/'.$assignmentId.'/publish', [
            'version' => 1, 'confirmed' => true,
        ])->assertOk();
        $this->getJson('/api/enrollment/academic/back-subjects/group?'.http_build_query($scope))->assertOk()
            ->assertJsonPath('data.offerings.0.publication_state', 'published');
        $rowId = $this->postJson($amendUrl, $payload)->assertOk()->json('data.id');
        $this->assertDatabaseHas('enrollment_subjects', [
            'id' => $rowId, 'enrollment_id' => $current->id, 'section_subject_id' => $assignmentId,
            'professor_id' => $f['professor']->id, 'subject_status' => 'enrolled',
        ]);
        $this->assertDatabaseHas('enrollment_subject_amendments', [
            'enrollment_subject_id' => $rowId, 'petition_id' => $petitionId,
            'action' => 'add', 'reviewed_by' => $f['registrar']->id,
        ]);
        Sanctum::actingAs($f['professorUser']);
        $this->withHeader('X-CDM-Client', 'web')->getJson('/api/enrollment/academic/professor/sections/'.$section->id)
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.is_retake', true);
        // Every view of this class says it carries a back subject.
        $professorSections = $this->getJson('/api/enrollment/academic/professor')->assertOk()->json('data.data');
        $backClass = collect($professorSections)->firstWhere('id', $section->id);
        $this->assertSame(1, collect($backClass['schedules'])->firstWhere('id', $assignmentId)['retake_count']);
        $this->assertSame(1, collect($this->getJson('/api/enrollment/academic/professor/timetable')->assertOk()->json('data'))
            ->firstWhere('id', $assignmentId)['retake_count']);
        Sanctum::actingAs($f['student']->user);
        $this->getJson('/api/enrollment/academic/records/'.$current->id)->assertOk()
            ->assertJsonPath('data.subjects.0.back_subject', true);
        // The Student's petition page shows the failed result, the review outcome and the class they are in.
        $workspace = $this->getJson('/api/enrollment/academic/petitions/mine')->assertOk()->json('data');
        $back = collect($workspace['back_subjects'])->firstWhere('id', $subject->id);
        $this->assertSame('5.00', $back['failed_result']['grade']);
        $this->assertStringStartsWith('2024-2025', $back['failed_result']['term']);
        $this->assertSame('endorsed', $back['petition']['status']);
        $this->assertTrue($back['currently_enrolled']);
        $this->assertSame('BACK-1A', $back['current_class']['section']);
        $this->assertSame([['day' => 'Monday', 'start_time' => '09:00', 'end_time' => '10:00', 'room' => 'BACK SUBJECT ROOM']], $back['current_class']['meetings']);
        $this->assertSame('BACK-1A', collect($workspace['petitions'])->firstWhere('id', $petitionId)['current_class']['section']);
        $this->assertSame($f['student']->student_number, $workspace['student']['student_number']);
        // The bell lists every notification; reading them all keeps the history but clears the badge.
        $bell = $this->getJson('/api/enrollment/academic/notifications')->assertOk();
        $this->assertGreaterThanOrEqual(1, $bell->json('unread_count'));
        $this->assertContains('back_subject_add', collect($bell->json('data.data'))->pluck('data.event')->all());
        $this->patchJson('/api/enrollment/academic/notifications/read-all')->assertOk();
        $after = $this->getJson('/api/enrollment/academic/notifications')->assertOk()->assertJsonPath('unread_count', 0);
        $this->assertSame($bell->json('data.total'), $after->json('data.total'));
        $this->getJson('/api/enrollment/academic/notifications?filter=unread')->assertOk()->assertJsonPath('data.total', 0);
        // The notice opens the term in My Schedule, where the back subject is listed.
        $this->assertContains('/enrollment/schedule?record='.$current->id,
            collect($this->getJson('/api/portal-notices')->assertOk()->json('data.notices'))->pluck('link')->all());
        Sanctum::actingAs($f['registrar']);
        $this->withHeader('X-CDM-Client', 'desktop');
        $this->getJson('/api/enrollment/academic/schedules?section_id='.$section->id)->assertOk()
            ->assertJsonPath('data.schedules.data.0.retake_count', 1)
            ->assertJsonPath('data.subjects.0.retake_petitions', 1);
        $this->getJson('/api/enrollment/academic/back-subjects/group?'.http_build_query($scope))->assertOk()
            ->assertJsonPath('data.offerings.0.retake_count', 1);
        $this->assertSame(1, DB::table('enrollment_workflow_events')->where('action', 'enrollment.back_subject_added')->count());
        $this->getJson('/api/enrollment/academic/back-subjects/group?'.http_build_query($scope))->assertOk()
            ->assertJsonPath('data.petitions.data.0.can_drop', true);
        $this->postJson($amendUrl, $payload)->assertConflict();
        $gradingPeriod = GradingPeriod::create(['period_name' => 'Back subject midterm', 'period_order' => 1, 'status' => 'active']);
        $grade = Grade::create([
            'enrollment_subject_id' => $rowId, 'grading_period_id' => $gradingPeriod->id,
            'professor_id' => $f['professor']->id, 'remarks' => 'In Progress', 'status' => 'draft',
        ]);
        $this->postJson($amendUrl, ['action' => 'drop', 'reason' => 'Student requested a reviewed withdrawal.', 'confirmed' => true])->assertConflict();
        $grade->delete();
        $this->postJson($amendUrl, ['action' => 'drop', 'reason' => 'Student requested a reviewed withdrawal.', 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('enrollment_subjects', ['id' => $rowId, 'subject_status' => 'dropped', 'remarks' => 'Dropped']);
        $this->assertDatabaseHas('enrollment_subject_amendments', ['enrollment_subject_id' => $rowId, 'action' => 'drop']);
        $this->getJson('/api/enrollment/academic/records/'.$current->id)->assertOk()
            ->assertJsonPath('data.subjects', [])->assertJsonPath('data.total_units', 0);
        Sanctum::actingAs($f['professorUser']);
        $this->withHeader('X-CDM-Client', 'web')->getJson('/api/enrollment/academic/professor/sections/'.$section->id)
            ->assertOk()->assertJsonPath('data.total', 0);
    }
}
