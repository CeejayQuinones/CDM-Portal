<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\EnrollmentSubject;
use App\Models\Student;
use App\Models\StudentRecordAuditEvent;
use App\Services\StudentRecords\AcademicStandingService;
use App\Services\StudentRecords\HistoricalGradeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

/** Regular/Irregular follows back subjects; staff-set statuses are never switched back. */
class AcademicStandingTest extends TestCase
{
    use RefreshDatabase;

    private array $f;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = EnrollmentAcademicFixture::create('standing');
        $this->student = $this->f['student']->fresh();
        $this->student->forceFill(['student_status' => 'regular', 'status_source' => null])->save();
    }

    private function officialResult(int $subjectIndex, string $remark, string $year = '2024-2025'): void
    {
        $academicYear = AcademicYear::firstOrCreate(['school_year' => $year], [
            'start_date' => substr($year, 0, 4).'-06-01', 'end_date' => substr($year, 5, 4).'-05-31', 'status' => 'completed',
        ]);
        $enrollment = Enrollment::firstOrCreate([
            'student_id' => $this->student->id, 'academic_year_id' => $academicYear->id, 'semester_id' => $this->f['semester']->id,
        ], ['section_id' => $this->f['section']->id, 'enrollment_date' => $academicYear->start_date, 'status' => 'completed']);
        EnrollmentSubject::create([
            'enrollment_id' => $enrollment->id, 'subject_id' => $this->f['subjects'][$subjectIndex]->id,
            'subject_status' => 'completed', 'remarks' => $remark, 'final_grade' => $remark === 'Failed' ? 5 : 2,
        ]);
    }

    private function applyRule(): ?array
    {
        return DB::transaction(fn () => app(AcademicStandingService::class)->refresh($this->student->id, $this->f['registrar'], 'test'));
    }

    public function test_back_subjects_switch_regular_to_irregular_and_back_when_all_are_passed(): void
    {
        $this->officialResult(0, 'Failed');
        $this->officialResult(1, 'Failed');
        $this->assertSame(['from' => 'regular', 'to' => 'irregular'], $this->applyRule());
        $this->assertNull($this->applyRule(), 'No change while back subjects remain.');

        $this->officialResult(0, 'Passed', '2025-2026');
        $this->assertNull($this->applyRule(), 'One back subject is still outstanding.');
        $this->assertSame('irregular', $this->student->fresh()->student_status);

        $this->officialResult(1, 'Passed', '2025-2026');
        $this->assertSame(['from' => 'irregular', 'to' => 'regular'], $this->applyRule());
        $this->assertSame(['regular', null], [$this->student->fresh()->student_status, $this->student->fresh()->status_source]);
        $this->assertSame(2, StudentRecordAuditEvent::where('student_id', $this->student->id)->where('action', 'student_status_auto_changed')->count());
    }

    public function test_staff_set_irregular_and_closed_records_are_never_switched_automatically(): void
    {
        // Irregular set by staff (e.g. a transferee) stays Irregular even with no back subjects.
        $this->student->forceFill(['student_status' => 'irregular', 'status_source' => null])->save();
        $this->assertNull($this->applyRule());

        foreach (['graduated', 'dropped', 'leave_of_absence', 'transferred'] as $status) {
            $this->student->forceFill(['student_status' => $status])->save();
            $this->officialResult(2, 'Failed');
            $this->assertNull($this->applyRule());
            $this->assertSame($status, $this->student->fresh()->student_status);
            EnrollmentSubject::where('subject_id', $this->f['subjects'][2]->id)->delete();
        }
    }

    public function test_a_staff_edit_takes_over_and_stops_the_automatic_switch_back(): void
    {
        $this->officialResult(0, 'Failed');
        $this->applyRule();
        Sanctum::actingAs($this->f['registrar']);
        $profile = $this->student->userProfile;
        $this->withHeader('X-CDM-Client', 'desktop')->postJson('/api/step-up/verify', ['password' => 'password'])->assertOk();
        $this->withHeader('X-CDM-Client', 'desktop')->patchJson('/api/students/'.$this->student->id, [
            'student_status' => 'regular', 'first_name' => $profile->first_name, 'last_name' => $profile->last_name,
        ])->assertOk();
        $this->assertSame(['regular', null], [$this->student->fresh()->student_status, $this->student->fresh()->status_source]);

        // Staff now set Irregular themselves: passing later does not switch it back.
        $this->student->forceFill(['student_status' => 'irregular', 'status_source' => null])->save();
        $this->officialResult(0, 'Passed', '2025-2026');
        $this->assertNull($this->applyRule());
        $this->assertSame('irregular', $this->student->fresh()->student_status);
    }

    public function test_verified_historical_grades_count_and_corrections_reapply_the_rule(): void
    {
        $year = AcademicYear::create(['school_year' => '2023-2024', 'start_date' => '2023-06-01', 'end_date' => '2024-05-31', 'status' => 'completed']);
        $input = [
            'student_number' => $this->student->student_number, 'academic_year' => $year->school_year,
            'semester' => $this->f['semester']->semester_name, 'subject_code' => $this->f['subjects'][0]->subject_code,
            'final_grade' => '5.00', 'official_result' => 'Failed', 'credited_units' => 0, 'source_reference' => 'TOR page 2',
        ];
        $service = app(HistoricalGradeService::class);
        $record = $service->create($input, $this->f['registrar'], 'manual');
        $this->assertSame(['irregular', 'back_subjects'], [$this->student->fresh()->student_status, $this->student->fresh()->status_source]);

        // The record was entered wrongly: correcting it to Passed returns the Student to Regular.
        $service->correct($record, ['official_result' => 'Passed', 'final_grade' => '2.00', 'credited_units' => 3, 'reason' => 'Grade was misread from the TOR.'] + $input, $this->f['registrar']);
        $this->assertSame(['regular', null], [$this->student->fresh()->student_status, $this->student->fresh()->status_source]);
        $this->assertSame(['historical_grade_recorded', 'historical_grade_corrected'], StudentRecordAuditEvent::where('student_id', $this->student->id)
            ->where('action', 'student_status_auto_changed')->orderBy('id')->get()->map(fn ($event) => $event->metadata['trigger'])->all());
    }

    public function test_sync_command_previews_by_default_and_applies_with_a_staff_actor(): void
    {
        $this->officialResult(0, 'Failed');
        $this->artisan('students:sync-academic-standing')
            ->expectsOutputToContain($this->student->student_number.'  Regular -> Irregular')
            ->expectsOutputToContain('Preview only (nothing saved): 1 Regular -> Irregular')->assertSuccessful();
        $this->assertSame('regular', $this->student->fresh()->student_status);

        $this->artisan('students:sync-academic-standing --apply')->assertFailed();
        $this->artisan('students:sync-academic-standing --apply --actor='.$this->f['registrar']->username)
            ->expectsOutputToContain('Applied: 1 Regular -> Irregular')->assertSuccessful();
        $this->assertSame('irregular', $this->student->fresh()->student_status);
        $this->assertSame(0, $this->f['user']->notifications()->count(), 'Notices are sent only with --notify.');
    }
}
