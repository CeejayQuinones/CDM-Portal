<?php

namespace Tests\Feature;

use App\Mail\GradeSheetReturnedMail;
use App\Models\Enrollment;
use App\Models\EnrollmentSubject;
use App\Models\GradeAssessment;
use App\Models\GradeAuditEvent;
use App\Models\GradeMidtermResult;
use App\Models\GradeMidtermSubmission;
use App\Models\GradePeriodSchedule;
use App\Models\GradeScore;
use App\Models\GradeSheet;
use App\Models\Professor;
use App\Models\Role;
use App\Models\SectionSubject;
use App\Models\User;
use App\Services\Grading\GradingMidtermService;
use App\Services\Grading\GradingScaleService;
use App\Services\Grading\GradingWorkflowService;
use App\Services\Push\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

/**
 * Midterm and Final grades are sent together in one submission (2026-12-10). A Midterm sent on its
 * own before that change can still be reviewed, returned and published by the Registrar.
 */
class GradingMidtermTest extends TestCase
{
    use RefreshDatabase;

    private array $f;

    private GradeSheet $sheet;

    private EnrollmentSubject $enrollmentSubject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = EnrollmentAcademicFixture::create('midterm');
        $assignment = SectionSubject::create(['section_id' => $this->f['section']->id, 'subject_id' => $this->f['subjects'][0]->id, 'professor_id' => $this->f['professor']->id]);
        $enrollment = Enrollment::create(['student_id' => $this->f['student']->id, 'section_id' => $this->f['section']->id, 'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id, 'enrollment_date' => today(), 'status' => 'enrolled']);
        $this->enrollmentSubject = EnrollmentSubject::create(['enrollment_id' => $enrollment->id, 'subject_id' => $this->f['subjects'][0]->id, 'section_subject_id' => $assignment->id, 'professor_id' => $this->f['professor']->id, 'subject_status' => 'enrolled']);
        $this->professor();
        $this->postJson('/api/grading/classes/'.$assignment->id.'/workspace')->assertOk();
        $this->sheet = GradeSheet::where('section_subject_id', $assignment->id)->firstOrFail();
        // Midterm window open now; Finals window open as well so finals work can continue.
        GradePeriodSchedule::create(['academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id, 'midterm_opens_at' => now()->subDays(3), 'midterm_deadline' => now()->addDays(3), 'finals_opens_at' => now()->subDay(), 'finals_deadline' => now()->addDays(10), 'created_by' => $this->f['registrar']->id, 'updated_by' => $this->f['registrar']->id]);
        Sanctum::actingAs($this->f['registrar']);
        $this->withHeader('X-CDM-Client', 'desktop')->putJson('/api/grading/scales', ['rows' => GradingScaleService::STANDARD])->assertOk();
        $this->flushHeaders();
        $this->scores('midterm', 80);
    }

    private function professor(): void
    {
        $this->flushHeaders();
        Sanctum::actingAs($this->f['professorUser']);
    }

    private function registrar(): void
    {
        Sanctum::actingAs($this->f['registrar']);
        $this->withHeader('X-CDM-Client', 'desktop')->postJson('/api/step-up/verify', ['password' => 'password'])->assertOk();
    }

    private function scores(string $period, int $score): void
    {
        $order = $period === 'midterm' ? 1 : 10;
        foreach (['Quiz', 'Activity', 'Recitation', 'Major Exam'] as $category) {
            $assessment = GradeAssessment::create(['grade_sheet_id' => $this->sheet->id, 'period' => $period, 'label' => $period.' '.$category, 'category' => $category, 'max_score' => 100, 'display_order' => $order++]);
            GradeScore::create(['grade_assessment_id' => $assessment->id, 'enrollment_subject_id' => $this->enrollmentSubject->id, 'score' => $score, 'updated_by' => $this->f['professorUser']->id]);
        }
    }

    /** A Midterm sent on its own before the change, as the old Midterm submit stored it. */
    private function legacyMidterm(): void
    {
        $sheet = $this->sheet->fresh();
        $computed = app(GradingWorkflowService::class)->compute($sheet, ['midterm']);
        $this->assertTrue($computed['ready']);
        $submission = GradeMidtermSubmission::create([
            'grade_sheet_id' => $sheet->id, 'attempt_number' => 1, 'submitted_by' => $this->f['professorUser']->id,
            'submitted_at' => now(), 'sheet_version' => $sheet->version,
            'configuration' => $computed['configuration'], 'checksum' => $computed['checksum'],
        ]);
        foreach ($computed['results'] as $result) {
            GradeMidtermResult::create($result + ['grade_midterm_submission_id' => $submission->id]);
        }
        $sheet->forceFill(['midterm_status' => 'submitted', 'midterm_submitted_at' => now(), 'midterm_submitted_by' => $this->f['professorUser']->id, 'version' => $sheet->version + 1])->save();
        $this->professor();
    }

    private function studentPending(): array
    {
        $this->flushHeaders();
        Sanctum::actingAs($this->f['user']);

        return $this->getJson('/api/grading/student/grades')->assertOk()->json('data.pending_subjects.0');
    }

    public function test_midterm_and_finals_are_sent_together_and_a_separate_midterm_is_refused(): void
    {
        $this->professor();
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/midterm/submit', ['version' => $this->sheet->fresh()->version])
            ->assertStatus(410)->assertJsonPath('message', 'Midterm and Final grades are now sent together. Use Submit to Registrar.');
        $this->assertNull($this->sheet->fresh()->midterm_status);
        $this->assertDatabaseCount('grade_midterm_submissions', 0);

        $this->scores('finals', 90);
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();
        $final = $this->sheet->fresh()->latestSubmission->students->first();
        $this->assertEquals(80.0, (float) $final->midterm_grade);
        $this->assertEquals(90.0, (float) $final->finals_grade);
        $this->assertEquals(86.0, (float) $final->final_grade); // 80 x 40% + 90 x 60%
        $this->assertSame('submitted', $this->sheet->fresh()->status);
        $this->assertNull($this->sheet->fresh()->midterm_status);
    }

    public function test_blank_midterm_scores_stop_the_combined_submission_with_one_short_summary(): void
    {
        $this->scores('finals', 90);
        foreach (['Quiz 2', 'Quiz 3'] as $order => $label) {
            GradeAssessment::create(['grade_sheet_id' => $this->sheet->id, 'period' => 'midterm', 'label' => $label, 'category' => 'Quiz', 'max_score' => 10, 'display_order' => 20 + $order]);
        }

        $this->professor();
        $message = $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])
            ->assertUnprocessable()->json('message');

        $this->assertSame('1 student has blank scores (2 scores in all). Enter every score before submitting.', $message);
        $this->assertSame('draft', $this->sheet->fresh()->status);
    }

    public function test_an_older_separate_midterm_no_longer_locks_the_midterm_scores(): void
    {
        $this->legacyMidterm();
        $this->assertSame('submitted', $this->sheet->fresh()->midterm_status);

        $midtermQuiz = GradeAssessment::where('grade_sheet_id', $this->sheet->id)->where('period', 'midterm')->where('category', 'Quiz')->firstOrFail();
        $this->putJson('/api/grading/sheets/'.$this->sheet->id.'/scores', ['assessment_id' => $midtermQuiz->id, 'scores' => [['enrollment_subject_id' => $this->enrollmentSubject->id, 'score' => 99, 'version' => GradeScore::where('grade_assessment_id', $midtermQuiz->id)->value('version')]]])
            ->assertOk();
        $this->putJson('/api/grading/sheets/'.$this->sheet->id.'/zero-policy', ['zero_score_policy' => 'normal', 'version' => $this->sheet->fresh()->version])->assertOk();
    }

    public function test_students_see_the_midterm_only_after_the_registrar_publishes_it(): void
    {
        $this->legacyMidterm();
        $this->assertNull($this->studentPending()['midterm']);

        $this->registrar();
        $this->postJson('/api/grading/midterms/'.$this->sheet->id.'/approve', ['version' => $this->sheet->fresh()->version])->assertOk()->assertJsonPath('data.midterm_status', 'approved');
        $this->assertNull($this->studentPending()['midterm']);

        $this->registrar();
        $this->getJson('/api/grading/midterms')->assertOk()->assertJsonPath('data.summary.approved', 1)
            ->assertJsonPath('data.sheets.0.results.0.student_number', $this->f['student']->student_number);
        $this->postJson('/api/grading/midterms/'.$this->sheet->id.'/publish', ['version' => $this->sheet->fresh()->version])->assertOk()->assertJsonPath('data.midterm_status', 'published');

        $this->assertSame(['grade' => '80.00', 'grade_point' => '2.75'], array_intersect_key($this->studentPending()['midterm'], ['grade' => 1, 'grade_point' => 1]));
        $this->assertTrue(GradeAuditEvent::where('action', 'grade_sheet.midterm_published')->exists());
    }

    public function test_after_an_older_midterm_is_returned_the_professor_resubmits_both_together(): void
    {
        $this->legacyMidterm();
        $this->registrar();
        $this->postJson('/api/grading/midterms/'.$this->sheet->id.'/return', ['version' => $this->sheet->fresh()->version])->assertUnprocessable();
        $this->postJson('/api/grading/midterms/'.$this->sheet->id.'/return', ['version' => $this->sheet->fresh()->version, 'reason' => 'Recheck the major exam.'])
            ->assertOk()->assertJsonPath('data.midterm_status', 'returned')->assertJsonPath('data.midterm_return_reason', 'Recheck the major exam.');

        GradeScore::whereIn('grade_assessment_id', GradeAssessment::where('grade_sheet_id', $this->sheet->id)->where('period', 'midterm')->pluck('id'))->update(['score' => 90]);
        $this->scores('finals', 90);
        $this->professor();
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();
        $this->assertEquals(90.0, (float) $this->sheet->fresh()->latestSubmission->students->first()->midterm_grade);
        // The old separate Midterm stays only as history.
        $this->assertSame(1, $this->sheet->fresh()->latestMidtermSubmission->attempt_number);
    }

    public function test_returned_grades_tell_the_professor_that_midterm_and_final_grades_came_back(): void
    {
        $this->scores('finals', 90);
        $this->professor();
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();
        $this->registrar();
        $this->postJson('/api/grading/reviews/'.$this->sheet->id.'/return', ['version' => $this->sheet->fresh()->version, 'reason' => 'Recheck the finals exam.'])->assertOk();

        $notice = $this->f['professorUser']->notifications()->firstOrFail();
        $this->assertStringContainsString('returned your Midterm and Final grades', $notice->data['message']);
        $this->assertSame('returned', $this->sheet->fresh()->status);
    }

    public function test_a_returned_midterm_tells_the_professor_by_bell_phone_and_email(): void
    {
        Mail::fake();
        $this->f['professorUser']->profile->update(['email' => 'returned-midterm@example.test']);
        $push = $this->mock(PushNotificationService::class);
        $push->shouldReceive('toUser')->once()->withArgs(fn ($user, $title, $message, $data) => $user->is($this->f['professorUser'])
            && $title === 'Midterm grades returned' && str_contains($message, 'Recheck the major exam.') && $data === ['route' => 'grading']);

        $this->legacyMidterm();
        $this->registrar();
        $this->postJson('/api/grading/midterms/'.$this->sheet->id.'/return', ['version' => $this->sheet->fresh()->version, 'reason' => 'Recheck the major exam.'])->assertOk();

        $notice = $this->f['professorUser']->notifications()->firstOrFail();
        $this->assertSame('midterm_returned', $notice->data['event']);
        $this->assertSame('grading', $notice->data['module']);
        $this->assertSame($this->sheet->section_subject_id, $notice->data['reference_id']);
        $this->assertStringContainsString('Midterm grades', $notice->data['message']);
        Mail::assertSent(GradeSheetReturnedMail::class, fn (GradeSheetReturnedMail $mail) => $mail->hasTo('returned-midterm@example.test')
            && $mail->reason === 'Recheck the major exam.' && str_contains($mail->link, '/#/grading?class='.$this->sheet->section_subject_id));
    }

    public function test_grade_submission_lists_only_what_this_professor_sent_with_dates_and_reasons(): void
    {
        $this->professor();
        $this->withHeader('X-CDM-Client', 'web')->getJson('/api/grading/submissions')->assertOk()->assertJsonCount(0, 'data');

        $this->legacyMidterm();
        $this->registrar();
        $this->postJson('/api/grading/midterms/'.$this->sheet->id.'/return', ['version' => $this->sheet->fresh()->version, 'reason' => 'Recheck the major exam.'])->assertOk();

        $this->professor();
        $row = $this->withHeader('X-CDM-Client', 'web')->getJson('/api/grading/submissions')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame($this->sheet->id, $row['id']);
        $this->assertSame($this->sheet->section_subject_id, $row['class_id']);
        $this->assertSame('returned', $row['midterm']['status']);
        $this->assertNotNull($row['midterm']['submitted_at']);
        $this->assertSame('Recheck the major exam.', $row['midterm']['return_reason']);
        $this->assertNull($row['final']['submitted_at']);

        // Another professor sees none of it, and the Registrar cannot use this Professor list.
        $other = User::factory()->create(['role_id' => Role::where('role_name', Role::PROFESSOR)->value('id')]);
        $profile = $other->profile()->create(['first_name' => 'Other', 'last_name' => 'Professor', 'gender' => 'Prefer not to say']);
        Professor::create(['user_id' => $other->id, 'user_profile_id' => $profile->id, 'department_id' => $this->f['department']->id, 'employee_number' => 'OTHER-SUBMISSIONS', 'status' => 'active']);
        Sanctum::actingAs($other);
        $this->withHeader('X-CDM-Client', 'web')->getJson('/api/grading/submissions')->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($this->f['registrar']);
        $this->withHeader('X-CDM-Client', 'web')->getJson('/api/grading/submissions')->assertForbidden();
    }

    public function test_a_scheduled_midterm_release_is_published_when_due(): void
    {
        $this->legacyMidterm();
        $service = app(GradingMidtermService::class);
        $service->review($this->f['registrar'], $this->sheet->fresh(), 'approve', $this->sheet->fresh()->version);
        $service->publish($this->f['registrar'], $this->sheet->fresh(), $this->sheet->fresh()->version, now()->addDay());
        $this->assertSame('approved', $this->sheet->fresh()->midterm_status);
        $this->assertSame(0, $service->processDue());

        $this->travel(2)->days();
        $this->artisan('grading:release-due')->assertSuccessful();
        $this->assertSame('published', $this->sheet->fresh()->midterm_status);
    }

    public function test_the_final_grade_uses_the_published_midterm_and_closes_the_midterm_track(): void
    {
        $this->legacyMidterm();
        $service = app(GradingMidtermService::class);
        $service->review($this->f['registrar'], $this->sheet->fresh(), 'approve', $this->sheet->fresh()->version);
        $service->publish($this->f['registrar'], $this->sheet->fresh(), $this->sheet->fresh()->version);

        $this->scores('finals', 90);
        $this->professor();
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();

        $final = $this->sheet->fresh()->latestSubmission->students->first();
        $this->assertEquals(80.0, (float) $final->midterm_grade);
        $this->assertEquals(86.0, (float) $final->final_grade); // 80 x 40% + 90 x 60%
        $this->registrar();
        $this->postJson('/api/grading/midterms/'.$this->sheet->id.'/return', ['version' => $this->sheet->fresh()->version, 'reason' => 'Too late'])->assertStatus(409);
    }
}
