<?php

namespace App\Services\Enrollment;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Identifies back subjects (retakes added through a Registrar-reviewed petition amendment)
 * so schedules and rosters can label them. Read-only; one query per list, never per row.
 */
class BackSubjectRegistry
{
    private const ACTIVE = ['enrolled', 'completed'];

    /** @return array<int, int> teaching assignment id => students taking it as a back subject */
    public function retakeCounts(iterable $assignmentIds): array
    {
        $ids = collect($assignmentIds)->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return $this->retakeRows()
            ->whereIn('es.section_subject_id', $ids)
            ->groupBy('es.section_subject_id')
            ->selectRaw('es.section_subject_id as assignment_id, COUNT(DISTINCT es.id) as retakes')
            ->pluck('retakes', 'assignment_id')
            ->map(fn ($count): int => (int) $count)->all();
    }

    /** @return array<int, true> enrollment subject ids that are back subjects */
    public function retakeSubjectRows(iterable $enrollmentSubjectIds): array
    {
        $ids = collect($enrollmentSubjectIds)->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return $this->retakeRows()->whereIn('es.id', $ids)->distinct()->pluck('es.id')
            ->mapWithKeys(fn ($id): array => [(int) $id => true])->all();
    }

    /** @return array<int, true> enrollment ids with a back subject on any of the given assignments */
    public function retakeEnrollments(iterable $enrollmentIds, iterable $assignmentIds): array
    {
        $enrollments = collect($enrollmentIds)->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        $assignments = collect($assignmentIds)->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        if ($enrollments->isEmpty() || $assignments->isEmpty()) {
            return [];
        }

        return $this->retakeRows()->whereIn('es.enrollment_id', $enrollments)->whereIn('es.section_subject_id', $assignments)
            ->distinct()->pluck('es.enrollment_id')->mapWithKeys(fn ($id): array => [(int) $id => true])->all();
    }

    /** Adds retake_count to schedule arrays keyed by their teaching assignment id. */
    public function annotate(Collection $schedules): Collection
    {
        $counts = $this->retakeCounts($schedules->pluck('id'));

        return $schedules->map(fn (array $schedule): array => $schedule + ['retake_count' => $counts[(int) $schedule['id']] ?? 0]);
    }

    private function retakeRows()
    {
        // The latest amendment decides: a back subject that was dropped and is no longer active is excluded by status.
        return DB::table('enrollment_subjects as es')
            ->join('enrollment_subject_amendments as amendment', function ($join): void {
                $join->on('amendment.enrollment_subject_id', '=', 'es.id')->where('amendment.action', '=', 'add');
            })
            // Only retakes are back subjects; an opened subject added the same way is a regular class.
            ->join('enrollment_subject_petitions as petition', function ($join): void {
                $join->on('petition.id', '=', 'amendment.petition_id')->where('petition.petition_type', '=', 'retake');
            })
            ->whereIn('es.subject_status', self::ACTIVE);
    }
}
