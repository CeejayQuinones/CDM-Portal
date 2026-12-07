<?php

namespace App\Services\StudentRecords;

use App\Models\Student;
use App\Models\User;
use App\Notifications\EnrollmentNotice;
use App\Services\Enrollment\RetakePetitionEligibility;
use Illuminate\Support\Facades\DB;

/**
 * Keeps Regular/Irregular in step with back subjects.
 *
 * A Regular Student with an outstanding back subject (an official failed result, not passed
 * since) becomes Irregular. When the last back subject is passed, the Student returns to
 * Regular, but only if the portal made them Irregular: a status set by admission, enrollment
 * or Registrar staff (a transferee, for example) is never switched back automatically.
 * Graduated, transferred, dropped and leave-of-absence records are never touched.
 */
class AcademicStandingService
{
    public const SOURCE_BACK_SUBJECTS = 'back_subjects';

    public function __construct(
        private readonly RetakePetitionEligibility $eligibility,
        private readonly StudentRecordAuditWriter $audit,
    ) {}

    /**
     * Applies the rule to one Student inside the caller's transaction.
     *
     * @return array{from: string, to: string}|null the change made, or null when none
     */
    public function refresh(int $studentId, User $actor, string $trigger, bool $notify = true): ?array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Academic standing changes must run inside the triggering transaction.');
        }
        $student = Student::with('user')->whereKey($studentId)->lockForUpdate()->first();
        $change = $student ? $this->evaluate($student) : null;
        if (! $change) {
            return null;
        }

        $student->forceFill([
            'student_status' => $change['to'],
            'status_source' => $change['to'] === 'irregular' ? self::SOURCE_BACK_SUBJECTS : null,
        ])->save();
        $this->audit->record($actor, $student->id, 'student_status_auto_changed', [
            'changed_fields' => ['student_status'],
            'from' => $change['from'], 'to' => $change['to'],
            'reason' => self::SOURCE_BACK_SUBJECTS, 'trigger' => $trigger,
            'back_subject_ids' => $change['back_subject_ids'],
        ]);
        if ($notify) {
            $student->user?->notify(new EnrollmentNotice('academic_standing_changed', $change['to'] === 'irregular'
                ? 'Your student status is now Irregular because you have a back subject to retake. Open Enrollment → Petitions to request a retake.'
                : 'You passed all your back subjects. Your student status is Regular again.', $student->id));
        }

        return ['from' => $change['from'], 'to' => $change['to']];
    }

    /**
     * What the rule would change for a Student, without saving anything.
     *
     * @return array{from: string, to: string, back_subject_ids: list<int>}|null
     */
    public function evaluate(Student $student): ?array
    {
        $status = $student->student_status;
        if (! in_array($status, ['regular', 'irregular'], true)) {
            return null;
        }
        $backSubjects = $this->eligibility->outstandingBackSubjectIds($student);
        if ($backSubjects !== [] && $status === 'regular') {
            return ['from' => 'regular', 'to' => 'irregular', 'back_subject_ids' => $backSubjects];
        }
        if ($backSubjects === [] && $status === 'irregular' && $student->status_source === self::SOURCE_BACK_SUBJECTS) {
            return ['from' => 'irregular', 'to' => 'regular', 'back_subject_ids' => []];
        }

        return null;
    }
}
