<?php

namespace App\Services\Grading;

use App\Models\GradeMidtermResult;
use App\Models\GradeSheet;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The former separate Midterm track. Midterm and Final grades are now sent together through the
 * final grade-sheet submission, so a new Midterm submission is refused. Review, publish and the
 * list stay only so Midterms submitted before the change can still be closed or released.
 */
class GradingMidtermService
{
    public function __construct(
        private readonly GradingService $grading,
        private readonly GradeSheetReturnNotifier $returnNotifier,
    ) {}

    /** A separate Midterm submission is no longer accepted: the professor sends Midterm and Finals together. */
    public function submit(User $actor, GradeSheet $sheet, int $version): never
    {
        $this->grading->professor($actor);
        abort(410, 'Midterm and Final grades are now sent together. Use Submit to Registrar.');
    }

    public function review(User $actor, GradeSheet $sheet, string $action, int $version, ?string $reason = null): GradeSheet
    {
        $reviewed = DB::transaction(function () use ($actor, $sheet, $action, $version, $reason): GradeSheet {
            $locked = GradeSheet::lockForUpdate()->findOrFail($sheet->id);
            abort_unless($locked->version === $version, 409, 'This grade sheet changed. Reload before reviewing.');
            abort_unless(in_array($locked->status, ['draft', 'returned'], true), 409, 'The final grades were already submitted; review those instead.');
            $old = $locked->midterm_status;
            if ($action === 'approve') {
                abort_unless($old === 'submitted', 409, 'Only a submitted Midterm can be approved.');
                $locked->forceFill(['midterm_status' => 'approved', 'midterm_reviewed_at' => now(), 'midterm_reviewed_by' => $actor->id]);
            } else {
                abort_unless(in_array($old, ['submitted', 'approved'], true), 409, 'Only a submitted or approved, unpublished Midterm can be returned.');
                abort_unless(trim((string) $reason) !== '', 422, 'A return reason is required.');
                $locked->forceFill(['midterm_status' => 'returned', 'midterm_reviewed_at' => now(), 'midterm_reviewed_by' => $actor->id,
                    'midterm_return_reason' => trim((string) $reason), 'midterm_release_at' => null]);
            }
            $locked->forceFill(['version' => $locked->version + 1])->save();
            $this->grading->audit($actor, 'grade_sheet.midterm_'.($action === 'approve' ? 'approved' : 'returned'), $locked, null,
                ['old_status' => $old, 'new_status' => $locked->midterm_status, 'reason' => $reason, 'version' => $locked->version]);

            return $locked->fresh(['latestMidtermSubmission.results']);
        });
        // The Professor hears about a returned Midterm in the bell, on their phone and by email (after the commit).
        if ($action !== 'approve') {
            $this->returnNotifier->returned($reviewed, 'midterm', (string) $reason);
        }

        return $reviewed;
    }

    /** Publish an approved Midterm now, or schedule it for a later date and time. */
    public function publish(User $actor, GradeSheet $sheet, int $version, ?Carbon $releaseAt = null): GradeSheet
    {
        return DB::transaction(function () use ($actor, $sheet, $version, $releaseAt): GradeSheet {
            $locked = GradeSheet::lockForUpdate()->findOrFail($sheet->id);
            abort_unless($locked->version === $version, 409, 'This grade sheet changed. Reload before publishing.');
            abort_unless($locked->midterm_status === 'approved', 409, 'Only an approved Midterm can be published.');
            if ($releaseAt && $releaseAt->isFuture()) {
                $locked->forceFill(['midterm_release_at' => $releaseAt, 'version' => $locked->version + 1])->save();
                $this->grading->audit($actor, 'grade_sheet.midterm_release_scheduled', $locked, null, ['release_at' => $releaseAt->toIso8601String(), 'version' => $locked->version]);

                return $locked->fresh();
            }
            $this->markPublished($locked, $actor);

            return $locked->fresh();
        });
    }

    /** Publish approved Midterms whose scheduled time has come (run by grading:release-due). */
    public function processDue(): int
    {
        $count = 0;
        GradeSheet::where('midterm_status', 'approved')->whereNotNull('midterm_release_at')->where('midterm_release_at', '<=', now())
            ->orderBy('id')->pluck('id')->each(function (int $id) use (&$count): void {
                DB::transaction(function () use ($id, &$count): void {
                    $locked = GradeSheet::lockForUpdate()->find($id);
                    if ($locked?->midterm_status !== 'approved' || ! $locked->midterm_release_at?->lessThanOrEqualTo(now())) {
                        return;
                    }
                    $this->markPublished($locked, User::findOrFail($locked->midterm_reviewed_by));
                    $count++;
                });
            });

        return $count;
    }

    /** Registrar list: Midterms waiting for review, approved (maybe scheduled) and recently published. */
    public function list(array $filters = []): array
    {
        $sheets = GradeSheet::query()
            ->whereIn('midterm_status', ['submitted', 'approved', 'published'])
            ->whereIn('status', ['draft', 'returned'])
            ->when($filters['midterm_status'] ?? null, fn ($query, $status) => $query->where('midterm_status', $status))
            ->with(['sectionSubject.subject', 'sectionSubject.section.course', 'sectionSubject.section.academicYear', 'sectionSubject.section.semester', 'professor.user.profile', 'latestMidtermSubmission.results'])
            ->orderByRaw("CASE midterm_status WHEN 'submitted' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END")
            ->latest('midterm_submitted_at')->limit(200)->get();

        return [
            'summary' => [
                'submitted' => $sheets->where('midterm_status', 'submitted')->count(),
                'approved' => $sheets->where('midterm_status', 'approved')->count(),
                'published' => $sheets->where('midterm_status', 'published')->count(),
            ],
            'sheets' => $sheets->map(fn (GradeSheet $sheet): array => [
                'id' => $sheet->id,
                'version' => $sheet->version,
                'midterm_status' => $sheet->midterm_status,
                'midterm_submitted_at' => $sheet->midterm_submitted_at?->toIso8601String(),
                'midterm_release_at' => $sheet->midterm_release_at?->toIso8601String(),
                'midterm_published_at' => $sheet->midterm_published_at?->toIso8601String(),
                'subject_code' => $sheet->sectionSubject?->subject?->subject_code,
                'subject_name' => $sheet->sectionSubject?->subject?->subject_name,
                'section' => $sheet->sectionSubject?->section?->section_name,
                'course' => $sheet->sectionSubject?->section?->course?->course_code,
                'term' => trim(($sheet->sectionSubject?->section?->academicYear?->school_year ?? '').' '.($sheet->sectionSubject?->section?->semester?->semester_name ?? '')),
                'professor' => trim(($sheet->professor?->user?->profile?->first_name ?? '').' '.($sheet->professor?->user?->profile?->last_name ?? '')),
                'results' => $sheet->latestMidtermSubmission?->results->map(fn (GradeMidtermResult $result): array => $result->only(['student_number', 'student_name', 'midterm_grade', 'grade_point', 'remarks']))->values() ?? [],
            ])->values(),
        ];
    }

    private function markPublished(GradeSheet $locked, User $actor): void
    {
        $locked->forceFill(['midterm_status' => 'published', 'midterm_published_at' => now(), 'midterm_published_by' => $actor->id,
            'midterm_release_at' => null, 'version' => $locked->version + 1])->save();
        $this->grading->audit($actor, 'grade_sheet.midterm_published', $locked, null, ['version' => $locked->version]);
    }
}
