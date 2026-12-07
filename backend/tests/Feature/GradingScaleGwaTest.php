<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\EnrollmentSubject;
use App\Models\GradeAssessment;
use App\Models\GradeAuditEvent;
use App\Models\GradePeriodSchedule;
use App\Models\GradeScore;
use App\Models\GradeSheet;
use App\Models\GradingScale;
use App\Models\SectionSubject;
use App\Services\Grading\GradingScaleService;
use App\Services\Grading\StudentGradeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

/** Complete grading scale, whole-number lookup, zero scores and GWA (grading improvements 2026-12-07). */
class GradingScaleGwaTest extends TestCase
{
    use RefreshDatabase;

    private array $f;

    private GradeSheet $sheet;

    private EnrollmentSubject $enrollmentSubject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = EnrollmentAcademicFixture::create('scale-gwa');
        $assignment = SectionSubject::create(['section_id' => $this->f['section']->id, 'subject_id' => $this->f['subjects'][0]->id, 'professor_id' => $this->f['professor']->id]);
        $enrollment = Enrollment::create(['student_id' => $this->f['student']->id, 'section_id' => $this->f['section']->id, 'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id, 'enrollment_date' => today(), 'status' => 'enrolled']);
        $this->enrollmentSubject = EnrollmentSubject::create(['enrollment_id' => $enrollment->id, 'subject_id' => $this->f['subjects'][0]->id, 'section_subject_id' => $assignment->id, 'professor_id' => $this->f['professor']->id, 'subject_status' => 'enrolled']);
        Sanctum::actingAs($this->f['professorUser']);
        $this->postJson('/api/grading/classes/'.$assignment->id.'/workspace')->assertOk();
        $this->sheet = GradeSheet::where('section_subject_id', $assignment->id)->firstOrFail();
        GradePeriodSchedule::create(['academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id, 'midterm_opens_at' => now()->subDays(10), 'midterm_deadline' => now()->subDays(6), 'finals_opens_at' => now()->subDay(), 'finals_deadline' => now()->addDays(5), 'created_by' => $this->f['registrar']->id, 'updated_by' => $this->f['registrar']->id]);
    }

    private function scores(array $byPeriod): void
    {
        $order = 1;
        foreach ($byPeriod as $period => $score) {
            foreach (['Quiz', 'Activity', 'Recitation', 'Major Exam'] as $category) {
                $assessment = GradeAssessment::create(['grade_sheet_id' => $this->sheet->id, 'period' => $period, 'label' => $period.' '.$category, 'category' => $category, 'max_score' => 100, 'display_order' => $order++]);
                GradeScore::create(['grade_assessment_id' => $assessment->id, 'enrollment_subject_id' => $this->enrollmentSubject->id, 'score' => is_array($score) ? $score[$category] : $score, 'updated_by' => $this->f['professorUser']->id]);
            }
        }
    }

    private function registrar(): static
    {
        Sanctum::actingAs($this->f['registrar']);

        return $this->withHeader('X-CDM-Client', 'desktop');
    }

    private function loadStandardScale(): void
    {
        $this->registrar()->putJson('/api/grading/scales', ['rows' => GradingScaleService::STANDARD])->assertOk()->assertJsonCount(11, 'data');
    }

    public function test_registrar_loads_the_standard_scale_and_old_rows_are_kept_inactive(): void
    {
        GradingScale::create(['min_percentage' => 50, 'max_percentage' => 100, 'grade_point' => 3, 'remark' => 'PASSED', 'is_active' => true]);
        $this->registrar()->getJson('/api/grading/scales/options')->assertOk()
            ->assertJsonPath('data.complete', false)->assertJsonPath('data.gaps', ['0-49'])->assertJsonCount(11, 'data.standard');

        $this->loadStandardScale();

        $this->assertSame(11, GradingScale::where('is_active', true)->count());
        $this->assertSame(1, GradingScale::where('is_active', false)->count());
        $this->registrar()->getJson('/api/grading/scales/options')->assertOk()->assertJsonPath('data.complete', true)->assertJsonPath('data.gaps', []);
        $this->assertTrue(GradeAuditEvent::where('action', 'grading_scale.replaced')->exists());
    }

    public function test_an_incomplete_overlapping_or_invalid_scale_is_rejected_and_nothing_changes(): void
    {
        $this->loadStandardScale();
        $rows = GradingScaleService::STANDARD;
        array_pop($rows); // 0-69 missing
        $rows[0]['min_percentage'] = 96; // overlaps 96-97
        $rows[1]['grade_point'] = '1.10';

        $errors = $this->registrar()->putJson('/api/grading/scales', ['rows' => $rows])->assertUnprocessable()->json('errors.rows');
        $this->assertContains('Row 2: grade point must be one of 1.00, 1.25, 1.50, 1.75, 2.00, 2.25, 2.50, 2.75, 3.00, 4.00, 5.00.', $errors);
        $this->registrar()->putJson('/api/grading/scales', ['rows' => array_map(fn ($row) => [...$row, 'grade_point' => $row['grade_point'] === '1.10' ? '1.25' : $row['grade_point']], $rows)])
            ->assertUnprocessable()->assertJsonPath('errors.rows', ['Ranges overlap at 96, 97.', 'These grades are not covered by any range: 0-69.']);
        $this->registrar()->putJson('/api/grading/scales', ['rows' => [['min_percentage' => 0, 'max_percentage' => 99.5, 'grade_point' => '5.00', 'remark' => 'FAILED']]])
            ->assertUnprocessable()->assertJsonPath('errors.rows.0', 'Row 1: minimum and maximum must be whole numbers.');

        $this->assertSame(11, GradingScale::where('is_active', true)->count());
        Sanctum::actingAs($this->f['professorUser']);
        $this->withHeader('X-CDM-Client', 'desktop')->putJson('/api/grading/scales', ['rows' => GradingScaleService::STANDARD])->assertForbidden();
    }

    public function test_final_grades_are_rounded_to_a_whole_number_before_the_scale_lookup(): void
    {
        $this->loadStandardScale();
        $scales = app(GradingScaleService::class);

        $this->assertSame(['grade_point' => 3.0, 'remarks' => 'PASSED'], $scales->resolve(74.50));
        $this->assertSame(['grade_point' => 4.0, 'remarks' => 'FAILED'], $scales->resolve(74.49));
        $this->assertSame(['grade_point' => 1.75, 'remarks' => 'PASSED'], $scales->resolve(92.50 - 0.01));
        $this->assertSame(['grade_point' => 1.5, 'remarks' => 'PASSED'], $scales->resolve(92.50));
    }

    public function test_a_zero_score_is_a_real_score_and_the_sheet_can_be_submitted(): void
    {
        $this->loadStandardScale();
        $this->scores(['midterm' => 80, 'finals' => ['Quiz' => 0, 'Activity' => 90, 'Recitation' => 90, 'Major Exam' => 90]]);
        $this->flushHeaders();
        Sanctum::actingAs($this->f['professorUser']);

        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();

        $result = $this->sheet->fresh()->latestSubmission->students->first();
        $this->assertLessThan(86, (float) $result->final_grade);
        $this->assertNotNull($result->grade_point);
    }

    public function test_students_get_term_and_cumulative_gwa_from_published_grades(): void
    {
        $this->loadStandardScale();
        $this->scores(['midterm' => 80, 'finals' => 90]); // 80 x 40% + 90 x 60% = 86 -> 2.25 PASSED
        $this->flushHeaders();
        Sanctum::actingAs($this->f['professorUser']);
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();
        $this->sheet->forceFill(['status' => 'published', 'published_at' => now(), 'published_by' => $this->f['registrar']->id, 'version' => $this->sheet->fresh()->version + 2])->save();

        Sanctum::actingAs($this->f['user']);
        $report = $this->getJson('/api/grading/student/grades')->assertOk();
        $this->assertEquals(2.25, (float) $report->json('data.grades.0.grade_point'));
        $report

            ->assertJsonPath('data.summary.gwa.available', true)->assertJsonPath('data.summary.gwa.value', '2.25')
            ->assertJsonPath('data.summary.cumulative_gwa.value', '2.25')
            ->assertJsonPath('data.summary.gwa.message', 'Based on 1 subjects.');
    }

    public function test_registrar_lists_and_exports_every_students_grades_from_sheets_and_previous_records(): void
    {
        $this->loadStandardScale();
        $this->scores(['midterm' => 80, 'finals' => 90]);
        $this->flushHeaders();
        Sanctum::actingAs($this->f['professorUser']);
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();
        $this->sheet->forceFill(['status' => 'published', 'published_at' => now(), 'published_by' => $this->f['registrar']->id, 'version' => $this->sheet->fresh()->version + 2])->save();
        \App\Models\HistoricalGradeRecord::create([
            'student_id' => $this->f['student']->id, 'curriculum_id' => $this->f['student']->curriculum_id, 'subject_id' => $this->f['subjects'][1]->id, 'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id,
            'subject_code' => 'OLD101', 'subject_name' => 'Earlier Subject', 'credited_units' => 3, 'final_grade' => '5.00',
            'official_result' => 'Failed', 'source_type' => 'manual', 'source_reference' => 'Form 137 page 2',
            'verification_status' => 'verified', 'entered_by' => $this->f['registrar']->id, 'verified_by' => $this->f['registrar']->id, 'verified_at' => now(),
        ]);
        $this->flushHeaders();
        $number = $this->f['student']->student_number;

        $list = $this->registrar()->getJson('/api/grading/staff/grades')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.students', 1);
        $this->assertEqualsCanonicalizing(['cdm', 'previous'], array_column($list->json('data'), 'source'));
        $cdm = collect($list->json('data'))->firstWhere('source', 'cdm');
        $this->assertSame([$number, 'Passed'], [$cdm['student_number'], $cdm['result']]);
        $this->assertEquals(2.25, (float) $cdm['grade_point']);

        $this->registrar()->getJson('/api/grading/staff/grades?result=failed')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.subject_code', 'OLD101')->assertJsonPath('data.0.reference', 'manual · Form 137 page 2');
        $this->registrar()->getJson('/api/grading/staff/grades?source=cdm')->assertOk()->assertJsonPath('meta.total', 1);
        $this->registrar()->getJson('/api/grading/staff/grades?search=no-such-student')->assertOk()->assertJsonPath('meta.total', 0);
        $this->registrar()->getJson('/api/grading/staff/grades?result=excellent')->assertUnprocessable();

        $csv = $this->registrar()->get('/api/grading/staff/grades/export?format=csv')->assertOk()->getContent();
        $this->assertStringContainsString('"Student Number","Student Name",Program', $csv);
        $this->assertStringContainsString($number, $csv);
        $this->assertStringContainsString('Previous record (manual · Form 137 page 2)', $csv);
        $this->assertDatabaseHas('grade_audit_events', ['action' => 'grade_report.exported']);

        $this->flushHeaders();
        Sanctum::actingAs($this->f['professorUser']);
        $this->getJson('/api/grading/staff/grades')->assertForbidden();
    }

    public function test_students_see_when_unpublished_subjects_are_scheduled_for_release(): void
    {
        $this->loadStandardScale();
        $this->scores(['midterm' => 80, 'finals' => 90]);
        $this->flushHeaders();
        Sanctum::actingAs($this->f['professorUser']);
        $this->postJson('/api/grading/sheets/'.$this->sheet->id.'/submit', ['version' => $this->sheet->fresh()->version])->assertOk();

        Sanctum::actingAs($this->f['user']);
        $this->getJson('/api/grading/student/grades')->assertOk()
            ->assertJsonPath('data.pending_subjects.0.subject_code', $this->f['subjects'][0]->subject_code)
            ->assertJsonPath('data.pending_subjects.0.release', 'not_released')
            ->assertJsonPath('data.pending_subjects.0.release_at', null);

        $this->sheet->forceFill(['status' => 'approved'])->save();
        $releaseAt = now()->addDays(3)->startOfMinute();
        app(\App\Services\Grading\GradingWorkflowService::class)->createRelease($this->f['registrar'], [
            'academic_year_id' => $this->f['year']->id, 'semester_id' => $this->f['semester']->id,
            'release_at' => $releaseAt, 'grade_sheet_ids' => [$this->sheet->id],
        ]);
        $pending = $this->getJson('/api/grading/student/grades')->assertOk()->json('data.pending_subjects.0');
        $this->assertSame('scheduled', $pending['release']);
        $this->assertTrue($releaseAt->equalTo(\Illuminate\Support\Carbon::parse($pending['release_at'])));

        $this->sheet->forceFill(['status' => 'published', 'published_at' => now(), 'published_by' => $this->f['registrar']->id])->save();
        $this->getJson('/api/grading/student/grades')->assertOk()->assertJsonPath('data.pending_subjects', []);
    }

    public function test_gwa_weights_grade_points_by_units_and_excludes_subjects_without_a_grade_point(): void
    {
        $this->loadStandardScale();
        $gwa = app(StudentGradeService::class)->gwa(collect([
            ['grade_point' => '1.25', 'units' => 3],
            ['grade_point' => '2.50', 'units' => 2],
            ['grade_point' => '5.00', 'units' => 1],
            ['grade_point' => null, 'units' => 3],
        ]));

        // (1.25x3 + 2.50x2 + 5.00x1) / 6 = 13.75 / 6 = 2.2916.. -> 2.29
        $this->assertSame(['available' => true, 'value' => '2.29', 'units' => 6, 'subjects' => 3, 'excluded_subjects' => 1,
            'message' => 'Based on 3 subjects; 1 without a grade point are not included.'], $gwa);
    }
}
