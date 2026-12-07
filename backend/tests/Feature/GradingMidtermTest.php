<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\EnrollmentSubject;
use App\Models\GradeAssessment;
use App\Models\GradeAuditEvent;
use App\Models\GradePeriodSchedule;
use App\Models\GradeScore;
use App\Models\GradeSheet;
use App\Models\SectionSubject;
use App\Services\Grading\GradingMidtermService;
use App\Services\Grading\GradingScaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

/** Midterm grade submission, review, publication and locking (grading improvements 2026-12-07). */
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

    private function submitMidterm(): void
    {
        $this->professor();
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/midterm/submit', ['version' => $this->sheet->fresh()->version])->assertOk()
            ->assertJsonPath('data.midterm_status', 'submitted');
    }

    private function studentPending(): array
    {
        $this->flushHeaders();
        Sanctum::actingAs($this->f['user']);

        return $this->getJson('/api/grading/student/grades')->assertOk()->json('data.pending_subjects.0');
    }

    public function test_professor_submits_midterm_before_finals_exist_and_its_scores_lock(): void
    {
        $this->submitMidterm();

        $result = $this->sheet->fresh()->latestMidtermSubmission->results->first();
        $this->assertEquals(80.0, (float) $result->midterm_grade);
        $this->assertEquals(2.75, (float) $result->grade_point); // 80 -> 2.75 on the standard scale
        $this->assertSame('draft', $this->sheet->fresh()->status);

        $midtermQuiz = GradeAssessment::where('grade_sheet_id', $this->sheet->id)->where('period', 'midterm')->where('category', 'Quiz')->firstOrFail();
        $this->putJson('/api/grading/sheets/'.$this->sheet->id.'/scores', ['assessment_id' => $midtermQuiz->id, 'scores' => [['enrollment_subject_id' => $this->enrollmentSubject->id, 'score' => 99]]])
            ->assertStatus(409)->assertJsonPath('message', 'The Midterm grades were submitted and are locked. Ask the Registrar to return the Midterm to change them.');
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/assessments', ['period' => 'midterm', 'category' => 'Quiz', 'label' => 'Late quiz', 'max_score' => 10, 'display_order' => 99])
            ->assertStatus(409);
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/midterm/submit', ['version' => $this->sheet->fresh()->version])->assertStatus(409);
    }

    public function test_students_see_the_midterm_only_after_the_registrar_publishes_it(): void
    {
        $this->submitMidterm();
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

    public function test_a_returned_midterm_unlocks_its_scores_and_can_be_resubmitted(): void
    {
        $this->submitMidterm();
        $this->registrar();
        $this->postJson('/api/grading/midterms/'.$this->sheet->id.'/return', ['version' => $this->sheet->fresh()->version])->assertUnprocessable();
        $this->postJson('/api/grading/midterms/'.$this->sheet->id.'/return', ['version' => $this->sheet->fresh()->version, 'reason' => 'Recheck the major exam.'])
            ->assertOk()->assertJsonPath('data.midterm_status', 'returned')->assertJsonPath('data.midterm_return_reason', 'Recheck the major exam.');

        GradeScore::whereIn('grade_assessment_id', GradeAssessment::where('grade_sheet_id', $this->sheet->id)->where('period', 'midterm')->pluck('id'))->update(['score' => 90]);
        $this->submitMidterm();
        $this->assertSame(2, $this->sheet->fresh()->latestMidtermSubmission->attempt_number);
        $this->assertEquals(90.0, (float) $this->sheet->fresh()->latestMidtermSubmission->results->first()->midterm_grade);
    }

    public function test_a_scheduled_midterm_release_is_published_when_due(): void
    {
        $this->submitMidterm();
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
        $this->submitMidterm();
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
