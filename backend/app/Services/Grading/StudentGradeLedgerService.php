<?php

namespace App\Services\Grading;

use App\Models\Student;
use App\Services\StudentService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every student's grades in one list: CDM grade sheets the Registrar published, and verified
 * grades imported from earlier records. Students are filtered exactly like the grade-history
 * directory; grades by term, subject, result and source.
 *
 * Paging is done on a light key list (source, id, sort fields) and only the shown page is read in
 * full, so 50 rows out of hundreds of thousands stay quick and the export reuses the same order.
 */
class StudentGradeLedgerService
{
    public const SOURCES = ['cdm', 'previous'];

    public const RESULTS = ['passed', 'failed', 'incomplete'];

    public function __construct(private readonly StudentService $students) {}

    /** @param array<string, mixed> $filters */
    public function page(array $filters, int $page = 1, int $perPage = 50): array
    {
        $keys = DB::query()->fromSub($this->keys($filters), 'grade_keys');
        $total = (clone $keys)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        return [
            'data' => $this->hydrate($this->ordered($keys)->forPage($page, $perPage)->get()),
            'meta' => [
                'current_page' => $page, 'last_page' => $lastPage, 'per_page' => $perPage, 'total' => $total,
                'from' => $total ? ($page - 1) * $perPage + 1 : 0, 'to' => min($total, $page * $perPage),
                'students' => (clone $keys)->distinct()->count('student_id'),
            ],
        ];
    }

    /**
     * The same rows in the same order for an export, read 500 at a time.
     *
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<string, mixed>>
     */
    public function each(array $filters, int $limit): \Generator
    {
        $keys = $this->ordered(DB::query()->fromSub($this->keys($filters), 'grade_keys'));
        $sent = 0;
        for ($page = 1; $sent < $limit; $page++) {
            $chunk = (clone $keys)->forPage($page, 500)->get();
            if ($chunk->isEmpty()) {
                return;
            }
            foreach ($this->hydrate($chunk) as $row) {
                if ($sent++ >= $limit) {
                    return;
                }
                yield $row;
            }
        }
    }

    /** @param array<string, mixed> $filters */
    public function count(array $filters): int
    {
        return DB::query()->fromSub($this->keys($filters), 'grade_keys')->count();
    }

    /** @param array<string, mixed> $filters */
    private function keys(array $filters): Builder
    {
        $students = $this->students->applyDirectoryFilters(Student::query(), $filters)->select('students.id')->toBase();
        $source = $filters['source'] ?? null;
        $result = $filters['result'] ?? null;
        $subject = trim((string) ($filters['subject'] ?? ''));

        $cdm = DB::table('grade_submission_students as gss')
            ->join('grade_submission_attempts as gsa', 'gsa.id', '=', 'gss.grade_submission_attempt_id')
            ->join('grade_sheets as gs', 'gs.id', '=', 'gsa.grade_sheet_id')
            ->join('section_subjects as ss', 'ss.id', '=', 'gs.section_subject_id')
            ->join('sections as sec', 'sec.id', '=', 'ss.section_id')
            ->leftJoin('subjects as sub', 'sub.id', '=', 'ss.subject_id')
            ->where('gs.status', 'published')
            // Only the latest submitted attempt of a sheet is the official grade.
            ->whereRaw('gsa.attempt_number = (select max(latest.attempt_number) from grade_submission_attempts as latest where latest.grade_sheet_id = gs.id)')
            ->whereIn('gss.student_id', $students)
            ->when($filters['academic_year_id'] ?? null, fn ($query, $year) => $query->where('sec.academic_year_id', $year))
            ->when($filters['semester_id'] ?? null, fn ($query, $semester) => $query->where('sec.semester_id', $semester))
            ->when($subject !== '', fn ($query) => $query->where(fn ($match) => $match->where('sub.subject_code', 'like', "%{$subject}%")->orWhere('sub.subject_name', 'like', "%{$subject}%")))
            ->when($result, fn ($query, string $value) => $query->whereRaw('lower(gss.remarks) = ?', [$value]))
            ->selectRaw("'cdm' as source, gss.id as row_id, gss.student_id as student_id, gss.student_number as student_number, sec.academic_year_id as academic_year_id, sec.semester_id as semester_id, sub.subject_code as subject_code");

        $previous = DB::table('historical_grade_records as h')
            ->join('students as s', 's.id', '=', 'h.student_id')
            ->where('h.verification_status', 'verified')
            ->whereIn('h.student_id', $students)
            ->when($filters['academic_year_id'] ?? null, fn ($query, $year) => $query->where('h.academic_year_id', $year))
            ->when($filters['semester_id'] ?? null, fn ($query, $semester) => $query->where('h.semester_id', $semester))
            ->when($subject !== '', fn ($query) => $query->where(fn ($match) => $match->where('h.subject_code', 'like', "%{$subject}%")->orWhere('h.subject_name', 'like', "%{$subject}%")))
            ->when($result, fn ($query, string $value) => $query->whereRaw('lower(h.official_result) = ?', [$value]))
            ->selectRaw("'previous' as source, h.id as row_id, h.student_id as student_id, s.student_number as student_number, h.academic_year_id as academic_year_id, h.semester_id as semester_id, h.subject_code as subject_code");

        return match ($source) {
            'cdm' => $cdm,
            'previous' => $previous,
            default => $cdm->unionAll($previous),
        };
    }

    /** By student, newest term first, then subject: how a transcript reads. */
    private function ordered(Builder $keys): Builder
    {
        return $keys->orderBy('student_number')->orderByDesc('academic_year_id')->orderByDesc('semester_id')
            ->orderBy('subject_code')->orderBy('source')->orderBy('row_id');
    }

    /** @return list<array<string, mixed>> Full rows for the given keys, in the keys' order. */
    private function hydrate(Collection $keys): array
    {
        $cdmIds = $keys->where('source', 'cdm')->pluck('row_id')->all();
        $previousIds = $keys->where('source', 'previous')->pluck('row_id')->all();
        $rows = collect();

        if ($cdmIds) {
            DB::table('grade_submission_students as gss')
                ->join('grade_submission_attempts as gsa', 'gsa.id', '=', 'gss.grade_submission_attempt_id')
                ->join('grade_sheets as gs', 'gs.id', '=', 'gsa.grade_sheet_id')
                ->join('section_subjects as ss', 'ss.id', '=', 'gs.section_subject_id')
                ->join('sections as sec', 'sec.id', '=', 'ss.section_id')
                ->leftJoin('subjects as sub', 'sub.id', '=', 'ss.subject_id')
                ->leftJoin('academic_years as ay', 'ay.id', '=', 'sec.academic_year_id')
                ->leftJoin('semesters as sm', 'sm.id', '=', 'sec.semester_id')
                ->leftJoin('courses as c', 'c.id', '=', 'sec.course_id')
                ->leftJoin('professors as p', 'p.id', '=', 'gs.professor_id')
                ->leftJoin('user_profiles as pp', 'pp.user_id', '=', 'p.user_id')
                ->whereIn('gss.id', $cdmIds)
                ->get([
                    'gss.id', 'gss.student_id', 'gss.student_number', 'gss.student_name', 'gss.midterm_grade', 'gss.finals_grade',
                    'gss.final_grade', 'gss.grade_point', 'gss.remarks', 'gsa.configuration', 'gs.published_at',
                    'sec.section_name', 'sec.year_level', 'sub.subject_code', 'sub.subject_name', 'sub.units',
                    'ay.school_year', 'sm.semester_name', 'c.course_code', 'pp.first_name as professor_first', 'pp.last_name as professor_last',
                ])
                ->each(function (object $row) use ($rows): void {
                    // Sheets keep a snapshot of their class as submitted; it wins over today's names.
                    $snapshot = json_decode((string) $row->configuration, true)['context'] ?? [];
                    $rows->put('cdm:'.$row->id, [
                        'source' => 'cdm',
                        'id' => 'cdm-'.$row->id,
                        'student_id' => $row->student_id,
                        'student_number' => $row->student_number,
                        'student_name' => $row->student_name,
                        'program' => $snapshot['course'] ?? $row->course_code,
                        'year_level' => $snapshot['year_level'] ?? $row->year_level,
                        'section' => $snapshot['section'] ?? $row->section_name,
                        'academic_year' => $snapshot['academic_year'] ?? $row->school_year,
                        'semester' => $snapshot['semester'] ?? $row->semester_name,
                        'subject_code' => $snapshot['subject_code'] ?? $row->subject_code,
                        'subject_name' => $snapshot['subject_name'] ?? $row->subject_name,
                        'units' => (float) ($snapshot['units'] ?? $row->units ?? 0),
                        'midterm_grade' => $row->midterm_grade,
                        'finals_grade' => $row->finals_grade,
                        'final_grade' => $row->final_grade,
                        'grade_point' => $row->grade_point,
                        'result' => $row->remarks ? ucfirst(strtolower($row->remarks)) : null,
                        'professor' => $snapshot['professor'] ?? (trim(($row->professor_first ?? '').' '.($row->professor_last ?? '')) ?: null),
                        'recorded_at' => $row->published_at,
                        'reference' => null,
                    ]);
                });
        }

        if ($previousIds) {
            DB::table('historical_grade_records as h')
                ->join('students as s', 's.id', '=', 'h.student_id')
                ->leftJoin('user_profiles as up', 'up.id', '=', 's.user_profile_id')
                ->leftJoin('courses as c', 'c.id', '=', 's.course_id')
                ->leftJoin('academic_years as ay', 'ay.id', '=', 'h.academic_year_id')
                ->leftJoin('semesters as sm', 'sm.id', '=', 'h.semester_id')
                ->whereIn('h.id', $previousIds)
                ->get([
                    'h.id', 'h.student_id', 's.student_number', 'up.first_name', 'up.middle_name', 'up.last_name', 'up.suffix',
                    'c.course_code', 's.year_level', 'ay.school_year', 'sm.semester_name', 'h.subject_code', 'h.subject_name',
                    'h.credited_units', 'h.final_grade', 'h.official_result', 'h.source_type', 'h.source_reference', 'h.verified_at',
                ])
                ->each(function (object $row) use ($rows): void {
                    $rows->put('previous:'.$row->id, [
                        'source' => 'previous',
                        'id' => 'previous-'.$row->id,
                        'student_id' => $row->student_id,
                        'student_number' => $row->student_number,
                        'student_name' => collect([$row->first_name, $row->middle_name ? mb_substr($row->middle_name, 0, 1).'.' : null, $row->last_name, $row->suffix])->filter()->join(' '),
                        'program' => $row->course_code,
                        'year_level' => $row->year_level,
                        'section' => null,
                        'academic_year' => $row->school_year,
                        'semester' => $row->semester_name,
                        'subject_code' => $row->subject_code,
                        'subject_name' => $row->subject_name,
                        'units' => (float) $row->credited_units,
                        'midterm_grade' => null,
                        'finals_grade' => null,
                        'final_grade' => $row->final_grade,
                        'grade_point' => null,
                        'result' => $row->official_result,
                        'professor' => null,
                        'recorded_at' => $row->verified_at,
                        'reference' => trim(str_replace('_', ' ', (string) $row->source_type).($row->source_reference ? ' · '.$row->source_reference : '')),
                    ]);
                });
        }

        return $keys->map(fn (object $key): ?array => $rows->get($key->source.':'.$key->row_id))->filter()->values()->all();
    }
}
