<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Enrollment\EnrollmentWorkflowEvent;
use App\Models\Section;
use App\Models\Semester;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

/** Withdraw, send again, reopen, audit, staff badge, export, and the opening-petition class path. */
class EnrollmentPetitionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/enrollment/academic/petitions';

    private array $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = EnrollmentAcademicFixture::create('petition-life');
    }

    private function actions(int $petitionId): array
    {
        return EnrollmentWorkflowEvent::where('subject_type', 'petition')->where('subject_id', $petitionId)
            ->orderBy('id')->pluck('action')->all();
    }

    public function test_student_can_withdraw_and_send_again_and_every_step_is_audited(): void
    {
        $subject = $this->f['subjects'][0];
        Sanctum::actingAs($this->f['user']);
        $id = $this->postJson(self::BASE.'/mine', ['subject_id' => $subject->id, 'reason' => 'First try.'])
            ->assertCreated()->assertJsonPath('data.resubmissions', 0)->json('data.id');
        $this->postJson(self::BASE.'/mine', ['subject_id' => $subject->id])->assertConflict();

        // Another student cannot touch it.
        $other = User::factory()->create(['role_id' => $this->f['user']->role_id]);
        $profile = $other->profile()->create(['first_name' => 'Other', 'last_name' => 'Student', 'gender' => 'Prefer not to say']);
        Student::whereKey($this->f['student']->id)->first()->replicate(['student_number', 'user_id', 'user_profile_id'])
            ->fill(['student_number' => 'OTHER-'.$other->id, 'user_id' => $other->id, 'user_profile_id' => $profile->id])->save();
        Sanctum::actingAs($other);
        $this->patchJson(self::BASE.'/mine/'.$id.'/withdraw')->assertNotFound();

        Sanctum::actingAs($this->f['user']);
        $this->patchJson(self::BASE.'/mine/'.$id.'/withdraw')->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->patchJson(self::BASE.'/mine/'.$id.'/withdraw')->assertConflict();
        // A withdrawn subject can be requested again.
        $this->assertContains($subject->id, collect($this->getJson(self::BASE.'/mine')->json('data.subjects'))->pluck('id')->all());

        Sanctum::actingAs($this->f['registrar']);
        $this->patchJson(self::BASE.'/'.$id.'/review', ['decision' => 'endorsed'])->assertConflict();
        $this->patchJson(self::BASE.'/'.$id.'/reopen', ['reason' => 'Staff cannot reopen this.'])->assertConflict();

        Sanctum::actingAs($this->f['user']);
        $again = $this->postJson(self::BASE.'/mine', ['subject_id' => $subject->id, 'reason' => 'Second try.'])->assertCreated();
        $this->assertSame($id, $again->json('data.id'));
        $again->assertJsonPath('data.status', 'pending')->assertJsonPath('data.resubmissions', 1)->assertJsonPath('data.reason', 'Second try.');

        Sanctum::actingAs($this->f['registrar']);
        $this->patchJson(self::BASE.'/'.$id.'/review', ['decision' => 'declined', 'review_note' => 'No professor available.'])->assertOk();

        Sanctum::actingAs($this->f['user']);
        $this->postJson(self::BASE.'/mine', ['subject_id' => $subject->id])->assertCreated()
            ->assertJsonPath('data.resubmissions', 2)->assertJsonPath('data.review_note', null)->assertJsonPath('data.reviewed_at', null);

        $this->assertSame([
            'enrollment.petition_filed', 'enrollment.petition_withdrawn', 'enrollment.petition_resubmitted',
            'enrollment.petition_declined', 'enrollment.petition_resubmitted',
        ], $this->actions($id));
        $declined = EnrollmentWorkflowEvent::where('subject_id', $id)->where('action', 'enrollment.petition_declined')->first();
        $this->assertSame(['status' => 'declined', 'previous_status' => 'pending', 'petition_type' => 'opening', 'subject_id' => $subject->id], $declined->metadata);
        $this->assertSame($this->f['registrar']->id, $declined->actor_user_id);

        // Staff see the activity on the queue, and the pending badge counts it.
        Sanctum::actingAs($this->f['registrar']);
        $row = $this->getJson(self::BASE.'?status=pending')->assertOk()->json('data.data.0');
        $this->assertSame(['Submitted', 'Withdrawn by student', 'Sent again', 'Declined', 'Sent again'], collect($row['activity'])->pluck('label')->all());
        $this->assertSame(2, $row['resubmissions']);
        $this->getJson(self::BASE.'/summary')->assertOk()->assertJsonPath('data.pending', 1);
        $this->getJson(self::BASE.'?status=withdrawn')->assertOk()->assertJsonPath('data.total', 0)->assertJsonPath('counts.pending', 1);
    }

    public function test_staff_can_reopen_a_decision_with_a_reason(): void
    {
        Sanctum::actingAs($this->f['user']);
        $id = $this->postJson(self::BASE.'/mine', ['subject_id' => $this->f['subjects'][0]->id])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->f['registrar']);
        $this->patchJson(self::BASE.'/'.$id.'/reopen', ['reason' => 'Already pending.'])->assertConflict();
        $this->patchJson(self::BASE.'/'.$id.'/review', ['decision' => 'declined'])->assertOk();
        $this->patchJson(self::BASE.'/'.$id.'/reopen', ['reason' => 'short'])->assertUnprocessable();
        $this->patchJson(self::BASE.'/'.$id.'/reopen', ['reason' => 'Declined by mistake.'])->assertOk()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.reviewed_by', null)
            ->assertJsonPath('data.review_note', 'Reopened for review: Declined by mistake.');
        $this->assertTrue($this->f['user']->notifications()->get()->contains(fn ($notice) => $notice->data['event'] === 'petition_reopened'));
        $this->assertSame(['enrollment.petition_filed', 'enrollment.petition_declined', 'enrollment.petition_reopened'], $this->actions($id));

        Sanctum::actingAs($this->f['user']);
        $this->patchJson(self::BASE.'/'.$id.'/reopen', ['reason' => 'Students cannot reopen.'])->assertForbidden();
        $this->getJson(self::BASE.'/summary')->assertForbidden();
        $this->getJson(self::BASE.'/export?format=csv')->assertForbidden();
    }

    public function test_endorsed_opening_petition_is_added_to_a_class_and_reopen_waits_for_the_drop(): void
    {
        $subject = $this->f['subjects'][0];
        // A subject from another curriculum semester: only an endorsed petition lets this term's Section teach it.
        $subject->update(['semester_id' => Semester::create(['semester_name' => 'Other semester', 'semester_order' => 2, 'status' => 'active'])->id]);
        $section = Section::create([
            'course_id' => $this->f['course']->id, 'curriculum_id' => $this->f['curriculum']->id,
            'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id,
            'section_name' => 'OPEN-1A', 'year_level' => 1, 'capacity' => 5, 'status' => 'open',
        ]);
        $schedule = fn () => $this->postJson('/api/enrollment/academic/schedules', [
            'section_id' => $section->id, 'subject_id' => $subject->id, 'professor_id' => $this->f['professor']->id,
            'day' => 'Tuesday', 'start_time' => '13:00', 'end_time' => '14:00', 'room' => 'Opened Room',
        ]);

        Sanctum::actingAs($this->f['user']);
        $id = $this->postJson(self::BASE.'/mine', ['subject_id' => $subject->id, 'petition_type' => 'opening'])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->f['registrar']);
        $schedule()->assertUnprocessable();
        $this->patchJson(self::BASE.'/'.$id.'/review', ['decision' => 'endorsed'])->assertOk();
        $this->getJson('/api/enrollment/academic/schedules?section_id='.$section->id)->assertOk()
            ->assertJsonPath('data.subjects.0.id', $subject->id)
            ->assertJsonPath('data.subjects.0.opening_petitions', 1)
            ->assertJsonPath('data.subjects.0.retake_petitions', 0);
        $assignmentId = $schedule()->assertCreated()->json('data.id');
        $this->postJson('/api/enrollment/academic/schedules/'.$assignmentId.'/publish', ['version' => 1, 'confirmed' => true])->assertOk();

        $groups = $this->getJson('/api/enrollment/academic/back-subjects?petition_type=opening')->assertOk();
        $groups->assertJsonPath('data.data.0.subject_code', $subject->subject_code)
            ->assertJsonPath('data.data.0.opening_count', 1)->assertJsonPath('data.data.0.retake_count', 0);
        $this->getJson('/api/enrollment/academic/back-subjects?petition_type=retake')->assertOk()->assertJsonPath('data.total', 0);

        $current = Enrollment::create([
            'student_id' => $this->f['student']->id, 'section_id' => $this->f['section']->id,
            'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id,
            'enrollment_date' => now()->toDateString(), 'status' => 'enrolled',
        ]);
        $amend = fn (string $action) => $this->postJson('/api/enrollment/academic/back-subjects/petitions/'.$id.'/amend', [
            'action' => $action, 'assignment_id' => $action === 'add' ? $assignmentId : null,
            'reason' => 'Endorsed opening with a published class.', 'confirmed' => true,
        ]);
        $rowId = $amend('add')->assertOk()->json('data.id');
        $this->assertDatabaseHas('enrollment_subjects', ['id' => $rowId, 'enrollment_id' => $current->id, 'subject_status' => 'enrolled']);

        // An opened subject is a regular class, not a back subject.
        Sanctum::actingAs($this->f['user']);
        $this->getJson('/api/enrollment/academic/records/'.$current->id)->assertOk()->assertJsonPath('data.subjects.0.back_subject', false);
        $mine = collect($this->getJson(self::BASE.'/mine')->assertOk()->json('data.petitions'))->firstWhere('id', $id);
        $this->assertTrue($mine['enrolled_this_term']);
        $this->assertSame('OPEN-1A', $mine['current_class']['section']);
        $this->assertTrue($this->f['user']->notifications()->get()->contains(fn ($notice) => str_contains($notice->data['message'], 'requested subject '.$subject->subject_code)));

        Sanctum::actingAs($this->f['registrar']);
        $this->getJson(self::BASE.'?status=endorsed')->assertOk()->assertJsonPath('data.data.0.added_class.section', 'OPEN-1A');
        $this->patchJson(self::BASE.'/'.$id.'/reopen', ['reason' => 'Endorsed by mistake.'])->assertConflict();
        $amend('drop')->assertOk();
        $this->patchJson(self::BASE.'/'.$id.'/reopen', ['reason' => 'Endorsed by mistake.'])->assertOk()->assertJsonPath('data.status', 'pending');
    }

    public function test_staff_can_export_petitions_with_their_activity(): void
    {
        Sanctum::actingAs($this->f['user']);
        $id = $this->postJson(self::BASE.'/mine', ['subject_id' => $this->f['subjects'][0]->id, 'reason' => '=HYPERLINK("x")'])->assertCreated()->json('data.id');
        Sanctum::actingAs($this->f['registrar']);
        $this->patchJson(self::BASE.'/'.$id.'/review', ['decision' => 'endorsed', 'review_note' => 'Approved for staffing.'])->assertOk();

        $this->getJson(self::BASE.'/export')->assertUnprocessable();
        $response = $this->get(self::BASE.'/export?format=csv&status=endorsed');
        $response->assertOk();
        $this->assertStringContainsString('subject-petitions-', $response->headers->get('Content-Disposition'));
        $csv = $response->getContent();
        $code = sprintf('PET-%06d', $id);
        $this->assertStringContainsString($code, $csv);
        $this->assertStringContainsString('Petition Activity', $csv);
        $this->assertStringContainsString('Approved for staffing.', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        // One petition row plus two activity rows (submitted, endorsed).
        $this->assertSame(3, substr_count($csv, $code));
        foreach (['pdf', 'xlsx'] as $format) {
            $this->get(self::BASE.'/export?format='.$format)->assertOk();
        }
        $this->assertSame(0, substr_count($this->get(self::BASE.'/export?format=csv&status=declined')->getContent(), $code));
    }
}
