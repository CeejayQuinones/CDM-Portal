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
use App\Services\Grading\GradingScaleService;
use App\Services\Grading\GradingWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

/** The per-sheet setting for a score of 0: failed (default), INC, or a normal score. */
class GradingZeroPolicyTest extends TestCase
{
    use RefreshDatabase;

    private array $f;

    private GradeSheet $sheet;

    private EnrollmentSubject $enrollmentSubject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = EnrollmentAcademicFixture::create('zero');
        $assignment = SectionSubject::create(['section_id' => $this->f['section']->id, 'subject_id' => $this->f['subjects'][0]->id, 'professor_id' => $this->f['professor']->id]);
        $enrollment = Enrollment::create(['student_id' => $this->f['student']->id, 'section_id' => $this->f['section']->id, 'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id, 'enrollment_date' => today(), 'status' => 'enrolled']);
        $this->enrollmentSubject = EnrollmentSubject::create(['enrollment_id' => $enrollment->id, 'subject_id' => $this->f['subjects'][0]->id, 'section_subject_id' => $assignment->id, 'professor_id' => $this->f['professor']->id, 'subject_status' => 'enrolled']);
        Sanctum::actingAs($this->f['professorUser']);
        $this->postJson('/api/grading/classes/'.$assignment->id.'/workspace')->assertOk();
        $this->sheet = GradeSheet::where('section_subject_id', $assignment->id)->firstOrFail();
        GradePeriodSchedule::create(['academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id, 'midterm_opens_at' => now()->subDays(3), 'midterm_deadline' => now()->addDays(3), 'finals_opens_at' => now()->subDay(), 'finals_deadline' => now()->addDays(10), 'created_by' => $this->f['registrar']->id, 'updated_by' => $this->f['registrar']->id]);
        Sanctum::actingAs($this->f['registrar']);
        $this->withHeader('X-CDM-Client', 'desktop')->putJson('/api/grading/scales', ['rows' => GradingScaleService::STANDARD])->assertOk();
        $this->flushHeaders();
        Sanctum::actingAs($this->f['professorUser']);
        // Midterm: 0 in Quiz, 100 elsewhere. Finals: 90 everywhere.
        $order = 1;
        foreach (['midterm' => ['Quiz' => 0, 'Activity' => 100, 'Recitation' => 100, 'Major Exam' => 100], 'finals' => 90] as $period => $scores) {
            foreach (['Quiz', 'Activity', 'Recitation', 'Major Exam'] as $category) {
                $assessment = GradeAssessment::create(['grade_sheet_id' => $this->sheet->id, 'period' => $period, 'label' => $period.' '.$category, 'category' => $category, 'max_score' => 100, 'display_order' => $order++]);
                GradeScore::create(['grade_assessment_id' => $assessment->id, 'enrollment_subject_id' => $this->enrollmentSubject->id, 'score' => is_array($scores) ? $scores[$category] : $scores, 'updated_by' => $this->f['professorUser']->id]);
            }
        }
    }

    private function setPolicy(string $policy): void
    {
        $this->putJson('/api/grading/sheets/'.$this->sheet->id.'/zero-policy', ['zero_score_policy' => $policy, 'version' => $this->sheet->fresh()->version])
            ->assertOk()->assertJsonPath('data.zero_score_policy', $policy);
    }

    public function test_by_default_a_zero_fails_the_midterm_and_the_final_grade_but_the_number_is_still_shown(): void
    {
        $this->assertSame('failed', $this->sheet->fresh()->zero_score_policy);

        $midterm = app(GradingWorkflowService::class)->compute($this->sheet->fresh(), ['midterm']);
        $this->assertTrue($midterm['ready']);
        $this->assertSame(['grade_point' => 5.0, 'remarks' => 'FAILED'], array_intersect_key($midterm['results'][0], ['grade_point' => 1, 'remarks' => 1]));
        $this->assertGreaterThan(0, $midterm['results'][0]['midterm_grade']);

        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();
        $final = $this->sheet->fresh()->latestSubmission;
        $this->assertSame('failed', $final->configuration['zero_score_policy']);
        $result = $final->students->first();
        $this->assertEquals(5.0, (float) $result->grade_point);
        $this->assertSame('FAILED', $result->remarks);
        $this->assertGreaterThan(75, (float) $result->final_grade); // would have passed without the 0 rule
    }

    public function test_midterm_and_finals_go_in_one_submission_that_records_the_failed_remark(): void
    {
        // A separate Midterm submission is no longer accepted.
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/midterm/submit', ['version' => $this->sheet->fresh()->version])
            ->assertStatus(410)->assertJsonPath('message', 'Midterm and Final grades are now sent together. Use Submit to Registrar.');
        $this->assertNull($this->sheet->fresh()->midterm_status);

        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();
        $result = $this->sheet->fresh()->latestSubmission->students->first();
        $this->assertGreaterThan(0, (float) $result->midterm_grade);
        $this->assertGreaterThan(0, (float) $result->finals_grade);
        $this->assertEquals(5.0, (float) $result->grade_point);
        $this->assertSame('FAILED', $result->remarks);
    }

    public function test_inc_setting_blocks_submission_until_the_zero_is_changed(): void
    {
        $this->setPolicy('inc');
        $computed = app(GradingWorkflowService::class)->compute($this->sheet->fresh());
        $this->assertFalse($computed['ready']);
        $this->assertContains($this->f['student']->student_number.' has 0 for midterm Quiz (INC). Complete this score before submission.', $computed['errors']);
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertUnprocessable();
    }

    public function test_normal_setting_treats_zero_as_an_ordinary_score(): void
    {
        $this->setPolicy('normal');
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();
        $result = $this->sheet->fresh()->latestSubmission->students->first();
        // Midterm 85 (Quiz 0 with the default 15% weight), Finals 90: 85 x 40% + 90 x 60% = 88 -> 2.00 PASSED.
        $this->assertEquals(88.0, (float) $result->final_grade);
        $this->assertSame('PASSED', $result->remarks);
        $this->assertTrue(GradeAuditEvent::where('action', 'grade_zero_policy.updated')->exists());
    }

    public function test_the_setting_is_validated_versioned_and_locked_once_the_grades_are_submitted(): void
    {
        $this->putJson('/api/grading/sheets/'.$this->sheet->id.'/zero-policy', ['zero_score_policy' => 'ignore', 'version' => $this->sheet->fresh()->version])->assertUnprocessable();
        $this->putJson('/api/grading/sheets/'.$this->sheet->id.'/zero-policy', ['zero_score_policy' => 'normal', 'version' => 999])->assertStatus(409);
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();
        $this->putJson('/api/grading/sheets/'.$this->sheet->id.'/zero-policy', ['zero_score_policy' => 'normal', 'version' => $this->sheet->fresh()->version])
            ->assertStatus(409)->assertJsonPath('message', 'This grade sheet is locked for review or publication.');
    }
}
