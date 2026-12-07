<?php

namespace App\Services\Enrollment;

use App\Models\Enrollment\EnrollmentPeriod;
use App\Models\Enrollment\EnrollmentSubjectPetition as Petition;
use App\Models\EnrollmentSubject;
use App\Models\HistoricalGradeRecord;
use App\Models\SectionSubject;
use App\Models\Student;
use App\Models\Subject;
use Illuminate\Support\Collection;

/**
 * Decides which subjects a Student may petition in an enrollment term.
 *
 * Only official results count as evidence: completed enrollment subjects and
 * Registrar-verified historical grades. Nothing here enrolls a Student,
 * reserves a seat, or creates a Section.
 */
class RetakePetitionEligibility
{
    /** Enrollment statuses whose subject results are official. */
    private const COUNTED_ENROLLMENT_STATUSES = ['enrolled', 'completed'];

    /** Re-checks the failure recorded on a retake petition before staff endorse it. */
    public function recordedFailureStillValid(Petition $petition): bool
    {
        $period = $petition->period;
        $student = $petition->student;
        if (! $period || ! $student || ! $petition->failure_source_id) {
            return false;
        }

        return match ($petition->failure_source_type) {
            Petition::SOURCE_VERIFIED_HISTORICAL => $this->verifiedHistory($student, 'Failed')
                ->whereKey($petition->failure_source_id)
                ->where('subject_id', $petition->subject_id)
                ->where(fn ($term) => $this->priorTerm($term, $period))
                ->exists(),
            Petition::SOURCE_ENROLLMENT_RESULT => $this->completedResults($student, 'Failed', $period)
                ->whereKey($petition->failure_source_id)
                ->where('subject_id', $petition->subject_id)
                ->exists(),
            default => false,
        };
    }

    /** Failed subjects a Student can still request a retake for (not already in this term's load). */
    public function options(Student $student, EnrollmentPeriod $period): Collection
    {
        return $this->backSubjects($student, $period)
            ->reject(fn (Subject $subject) => $subject->currently_enrolled)
            ->values();
    }

    /**
     * Officially failed curriculum subjects with no later passing result,
     * including those already in the current load. Each subject carries
     * `failure_evidence` (source + id) and `currently_enrolled`.
     */
    public function backSubjects(Student $student, EnrollmentPeriod $period): Collection
    {
        if (! $student->curriculum_id) {
            return collect();
        }

        $evidence = [];
        foreach ($this->completedResults($student, 'Failed', $period)->get(['id', 'subject_id']) as $row) {
            $evidence[$row->subject_id] = ['source' => Petition::SOURCE_ENROLLMENT_RESULT, 'id' => $row->id];
        }
        $failedHistory = $this->verifiedHistory($student, 'Failed')
            ->where(fn ($term) => $this->priorTerm($term, $period))
            ->get(['id', 'subject_id']);
        foreach ($failedHistory as $row) {
            $evidence[$row->subject_id] ??= ['source' => Petition::SOURCE_VERIFIED_HISTORICAL, 'id' => $row->id];
        }
        if ($evidence === []) {
            return collect();
        }

        // A passing result in any term, earlier or later, clears the back subject.
        $passed = $this->completedResults($student, 'Passed')->pluck('subject_id')
            ->merge($this->verifiedHistory($student, 'Passed')->pluck('subject_id'))
            ->unique()->all();
        $currentLoad = $this->currentLoadSubjectIds($student, $period);

        return Subject::with('semester:id,semester_name')
            ->where('curriculum_id', $student->curriculum_id)->where('status', 'active')
            ->whereIn('id', array_keys($evidence))->whereNotIn('id', $passed)
            ->orderBy('subject_code')
            ->get(['id', 'semester_id', 'subject_code', 'subject_name', 'year_level', 'units'])
            ->each(function (Subject $subject) use ($evidence, $currentLoad): void {
                $subject->setAttribute('failure_evidence', $evidence[$subject->id]);
                $subject->setAttribute('currently_enrolled', in_array($subject->id, $currentLoad, true));
            });
    }

    /**
     * Curriculum subjects the Student failed officially (a portal result or a verified historical
     * grade, in any term) and has not passed since. Drives automatic Regular/Irregular standing.
     *
     * @return list<int>
     */
    public function outstandingBackSubjectIds(Student $student): array
    {
        if (! $student->curriculum_id) {
            return [];
        }
        $failed = $this->completedResults($student, 'Failed')->pluck('subject_id')
            ->merge($this->verifiedHistory($student, 'Failed')->pluck('subject_id'))
            ->map(fn ($id): int => (int) $id)->unique();
        if ($failed->isEmpty()) {
            return [];
        }
        $passed = $this->completedResults($student, 'Passed')->pluck('subject_id')
            ->merge($this->verifiedHistory($student, 'Passed')->pluck('subject_id'))
            ->map(fn ($id): int => (int) $id)->unique()->all();

        return Subject::where('curriculum_id', $student->curriculum_id)
            ->whereIn('id', $failed->diff($passed)->values())
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** Whether the Student has an official passing result for the subject in any term. */
    public function hasPassed(Student $student, int $subjectId): bool
    {
        return $this->completedResults($student, 'Passed')->where('subject_id', $subjectId)->exists()
            || $this->verifiedHistory($student, 'Passed')->where('subject_id', $subjectId)->exists();
    }

    /** Subject ids in the Student's load (not dropped) for the period's term. */
    public function currentLoadSubjectIds(Student $student, EnrollmentPeriod $period): array
    {
        return EnrollmentSubject::where('subject_status', '!=', 'dropped')
            ->whereHas('enrollment', fn ($query) => $query->where('student_id', $student->id)
                ->whereIn('status', self::COUNTED_ENROLLMENT_STATUSES)
                ->where('academic_year_id', $period->academic_year_id)
                ->where('semester_id', $period->semester_id))
            ->pluck('subject_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** Subject ids that already have a Section for the Student's course in the period's term. */
    public function offeredSubjectIds(Student $student, EnrollmentPeriod $period): array
    {
        return SectionSubject::whereHas('section', fn ($query) => $query
            ->where('course_id', $student->course_id)
            ->where('academic_year_id', $period->academic_year_id)
            ->where('semester_id', $period->semester_id))
            ->pluck('subject_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** Completed enrollment subjects with the given remark; limited to prior terms when a period is given. */
    private function completedResults(Student $student, string $remark, ?EnrollmentPeriod $before = null)
    {
        return EnrollmentSubject::where('subject_status', 'completed')->where('remarks', $remark)
            ->whereHas('enrollment', function ($query) use ($student, $before): void {
                $query->where('student_id', $student->id)->whereIn('status', self::COUNTED_ENROLLMENT_STATUSES);
                if ($before) {
                    $query->where(fn ($term) => $this->priorTerm($term, $before));
                }
            });
    }

    /** Registrar-verified historical grades in the Student's curriculum with the given result. */
    private function verifiedHistory(Student $student, string $result)
    {
        return HistoricalGradeRecord::where('student_id', $student->id)
            ->where('curriculum_id', $student->curriculum_id)
            ->where('verification_status', 'verified')->where('official_result', $result);
    }

    /** Restricts a query with academic_year_id/semester_id to terms before the period's term. */
    private function priorTerm($query, EnrollmentPeriod $period): void
    {
        $period->loadMissing(['academicYear', 'semester']);
        $start = $period->academicYear?->start_date?->toDateString();
        $order = $period->semester?->semester_order;
        if ($start === null || $order === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(fn ($term) => $term
            ->whereHas('academicYear', fn ($year) => $year->where('start_date', '<', $start))
            ->orWhere(fn ($sameYear) => $sameYear
                ->where('academic_year_id', $period->academic_year_id)
                ->whereHas('semester', fn ($semester) => $semester->where('semester_order', '<', $order))));
    }
}
