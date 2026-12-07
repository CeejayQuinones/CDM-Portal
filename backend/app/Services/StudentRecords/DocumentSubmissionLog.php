<?php

namespace App\Services\StudentRecords;

use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * One time-ordered log of the documents students hand in, for the Registrar:
 * every version kept in Student Records, plus enrollment uploads still waiting
 * for the Registrar's document review. File paths and storage details are never
 * part of the log.
 *
 * The UNION carries only the columns used to filter, sort and count. Reviewer names and review
 * remarks (a TEXT column, which forces MariaDB to build the temporary table on disk) are loaded
 * afterwards for just the rows being shown or exported.
 */
class DocumentSubmissionLog
{
    /** Kept out of the log for the same reason the Student Documents page leaves it out. */
    public const EXCLUDED_TYPES = ['Birth Certificate'];

    public const STATES = ['pending', 'verified', 'rejected', 'replaced'];

    public const SOURCES = ['student', 'enrollment', 'registrar', 'imported'];

    /** @param array{state?: ?string, source?: ?string, document_type_id?: ?int, from?: ?string, to?: ?string, search?: ?string, sort?: ?string} $filters */
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        // Count each source separately: MariaDB can merge a single filtered branch into the count, but
        // it always copies a whole UNION into a temporary table first. Only the shown page uses the UNION.
        $page = Paginator::resolveCurrentPage();
        $total = array_sum(array_map(fn (Builder $branch): int => $branch->count(), $this->branches($filters)));
        $rows = $total > 0 ? $this->filtered($filters, $page * $perPage)->forPage($page, $perPage)->get() : collect();

        return new LengthAwarePaginator(
            $this->withDetails($rows)->map(fn (object $row): array => $this->present($row)),
            $total, $perPage, $page, ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
        );
    }

    /** Every entry matching the filters, newest first unless sorted otherwise, for exports. */
    public function rows(array $filters): LazyCollection
    {
        return $this->filtered($filters)->lazy(1000)->chunk(1000)
            ->flatMap(fn ($chunk) => $this->withDetails(collect($chunk)->values())->map(fn (object $row): array => $this->present($row)));
    }

    /** @param ?int $upTo when only the first rows are needed, each source is sorted and cut to that many before the UNION */
    private function filtered(array $filters, ?int $upTo = null): Builder
    {
        [$records, $uploads] = $this->branches($filters);
        $direction = ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc';
        if ($upTo !== null) {
            foreach ([$records, $uploads] as $branch) {
                $branch->orderBy('submitted_at', $direction)->orderBy('entry_id', $direction)->limit($upTo);
            }
        }

        return DB::query()->fromSub($records->unionAll($uploads), 'entries')
            ->orderBy('submitted_at', $direction)->orderBy('kind')->orderBy('entry_id', $direction);
    }

    /** @return array{0: Builder, 1: Builder} Student Records versions and enrollment uploads, each with the filters applied. */
    private function branches(array $filters): array
    {
        return [
            $this->applyFilters(DB::query()->fromSub($this->records(), 'e'), $filters),
            $this->applyFilters(DB::query()->fromSub($this->enrollmentUploads(), 'e'), $filters),
        ];
    }

    private function applyFilters(Builder $query, array $filters): Builder
    {
        if (! empty($filters['state'])) {
            $query->where('state', $filters['state']);
        }
        if (! empty($filters['source'])) {
            $query->where('source', $filters['source']);
        }
        if (! empty($filters['document_type_id'])) {
            $query->where('document_type_id', (int) $filters['document_type_id']);
        }
        if (! empty($filters['from'])) {
            $query->where('submitted_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        }
        if (! empty($filters['to'])) {
            $query->where('submitted_at', '<=', Carbon::parse($filters['to'])->endOfDay());
        }
        foreach (preg_split('/\s+/', trim((string) ($filters['search'] ?? ''))) ?: [] as $term) {
            if ($term === '') {
                continue;
            }
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(function (Builder $match) use ($like): void {
                foreach (['first_name', 'last_name', 'student_number', 'applicant_number', 'document_name'] as $column) {
                    $match->orWhere($column, 'like', $like);
                }
            });
        }

        return $query;
    }

    /** @return array{awaiting_review: int, submitted_today: int, submitted_this_week: int, needs_resubmission: int} */
    public function summary(): array
    {
        $today = now()->startOfDay();
        $week = now()->subDays(6)->startOfDay();
        $keys = ['awaiting_review', 'submitted_today', 'submitted_this_week', 'needs_resubmission'];
        $totals = array_fill_keys($keys, 0);
        foreach ($this->branches([]) as $branch) {
            $row = $branch->selectRaw(
                "SUM(CASE WHEN state = 'pending' THEN 1 ELSE 0 END) as awaiting_review,
                 SUM(CASE WHEN submitted_at >= ? THEN 1 ELSE 0 END) as submitted_today,
                 SUM(CASE WHEN submitted_at >= ? THEN 1 ELSE 0 END) as submitted_this_week,
                 SUM(CASE WHEN state = 'rejected' AND kind = 'record' AND is_current = 1 THEN 1 ELSE 0 END) as needs_resubmission",
                [$today, $week],
            )->first();
            foreach ($keys as $key) {
                $totals[$key] += (int) ($row->{$key} ?? 0);
            }
        }

        return $totals;
    }

    /** @return list<array{id: int, name: string}> */
    public function documentTypes(): array
    {
        return DB::table('document_types')->whereNotIn('document_name', self::EXCLUDED_TYPES)
            ->orderBy('document_name')->get(['id', 'document_name'])
            ->map(fn (object $type): array => ['id' => (int) $type->id, 'name' => $type->document_name])->all();
    }

    /** Every version kept in Student Records: uploaded by the student, the Registrar, or carried over from enrollment. */
    private function records(): Builder
    {
        // A version is current only while its file is still the document's file; NULLs count as "not current".
        $current = '(d.file_path IS NOT NULL AND s.version = d.verification_version AND s.file_path = d.file_path)';

        return DB::table('student_document_submissions as s')
            ->join('student_documents as d', 'd.id', '=', 's.student_document_id')
            ->join('students as st', 'st.id', '=', 'd.student_id')
            ->join('document_types as t', 't.id', '=', 'd.document_type_id')
            ->leftJoin('user_profiles as sp', 'sp.id', '=', 'st.user_profile_id')
            ->whereNotIn('t.document_name', self::EXCLUDED_TYPES)
            ->selectRaw("'record' as kind, s.id as entry_id, d.id as student_document_id, st.id as student_id, NULL as application_id")
            ->selectRaw('t.id as document_type_id, t.document_name, s.version, s.submitted_at')
            // A waiting version that a newer file replaced is no longer waiting for anyone.
            ->selectRaw("CASE WHEN s.verification_status = 'pending' AND NOT ({$current}) THEN 'replaced' ELSE s.verification_status END as state")
            ->selectRaw("CASE
                WHEN EXISTS (SELECT 1 FROM enrollment_documents ed WHERE ed.student_document_id = d.id AND ed.file_path = s.file_path) THEN 'enrollment'
                WHEN s.submitted_by_user_id IS NULL THEN 'imported'
                WHEN s.submitted_by_user_id = st.user_id THEN 'student'
                ELSE 'registrar' END as source")
            ->selectRaw('s.reviewed_by_user_id as reviewer_id, s.reviewed_at')
            ->selectRaw('sp.first_name, sp.last_name, st.student_number, NULL as applicant_number')
            ->selectRaw("CASE WHEN {$current} THEN 1 ELSE 0 END as is_current");
    }

    /** Files attached to a submitted enrollment application that have not reached Student Records yet. */
    private function enrollmentUploads(): Builder
    {
        return DB::table('enrollment_documents as ed')
            ->join('enrollment_applications as a', 'a.id', '=', 'ed.application_id')
            ->join('document_types as t', 't.id', '=', 'ed.document_type_id')
            ->leftJoin('students as st', 'st.id', '=', 'a.student_id')
            ->leftJoin('admission_applicants as ap', 'ap.id', '=', 'a.admission_applicant_id')
            ->leftJoin('user_profiles as op', 'op.user_id', '=', 'a.owner_user_id')
            ->whereNull('ed.student_document_id')
            ->whereNotNull('ed.file_path')
            ->whereNotIn('a.status', ['draft', 'cancelled'])
            ->whereNotIn('t.document_name', self::EXCLUDED_TYPES)
            ->selectRaw("'enrollment' as kind, ed.id as entry_id, NULL as student_document_id, a.student_id, a.id as application_id")
            ->selectRaw('t.id as document_type_id, t.document_name, 1 as version, ed.updated_at as submitted_at')
            ->selectRaw("CASE WHEN a.documents_verified_at IS NOT NULL THEN 'verified' WHEN a.status = 'rejected' THEN 'rejected' ELSE 'pending' END as state")
            ->selectRaw("'enrollment' as source")
            ->selectRaw('a.documents_verified_by as reviewer_id, a.documents_verified_at as reviewed_at')
            ->selectRaw('op.first_name, op.last_name, st.student_number, ap.applicant_number')
            ->selectRaw('1 as is_current');
    }

    /** Adds reviewer names and review remarks to the rows of one page or export chunk. */
    private function withDetails(Collection $rows): Collection
    {
        $reviewers = DB::table('user_profiles')->whereIn('user_id', $rows->pluck('reviewer_id')->filter()->unique()->values())
            ->get(['user_id', 'first_name', 'last_name'])->keyBy('user_id');
        $remarks = DB::table('student_document_submissions')->whereIn('id', $rows->where('kind', 'record')->pluck('entry_id')->values())
            ->whereNotNull('review_remark')->pluck('review_remark', 'id');

        return $rows->map(function (object $row) use ($reviewers, $remarks): object {
            $reviewer = $row->reviewer_id ? $reviewers->get($row->reviewer_id) : null;
            $row->reviewer_first_name = $reviewer?->first_name;
            $row->reviewer_last_name = $reviewer?->last_name;
            $row->review_remark = $row->kind === 'record' ? $remarks->get($row->entry_id) : null;

            return $row;
        });
    }

    private function present(object $row): array
    {
        $name = trim(implode(' ', array_filter([$row->first_name, $row->last_name])));
        $reviewer = trim(implode(' ', array_filter([$row->reviewer_first_name, $row->reviewer_last_name])));

        return [
            'id' => "{$row->kind}-{$row->entry_id}",
            'kind' => $row->kind,
            'student_id' => $row->student_id ? (int) $row->student_id : null,
            'student_document_id' => $row->student_document_id ? (int) $row->student_document_id : null,
            'application_id' => $row->application_id ? (int) $row->application_id : null,
            'student_name' => $name !== '' ? $name : 'Unnamed account',
            'student_number' => $row->student_number,
            'applicant_number' => $row->applicant_number,
            'document_type_id' => (int) $row->document_type_id,
            'document_name' => $row->document_name,
            'version' => (int) $row->version,
            'submitted_at' => $row->submitted_at ? Carbon::parse($row->submitted_at)->toIso8601String() : null,
            'state' => $row->state,
            'source' => $row->source,
            'is_current' => (bool) $row->is_current,
            'reviewed_at' => $row->reviewed_at ? Carbon::parse($row->reviewed_at)->toIso8601String() : null,
            'reviewed_by' => $reviewer !== '' ? $reviewer : ($row->reviewer_id ? 'Registrar staff' : null),
            'review_remark' => $row->review_remark,
        ];
    }
}
