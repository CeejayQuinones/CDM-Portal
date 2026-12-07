<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GradeSheet;
use App\Models\Student;
use App\Services\Exports\HistoryExporter;
use App\Services\Grading\GradingService;
use App\Services\Grading\StudentGradeLedgerService;
use App\Services\Grading\StudentGradeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GradingExperienceController extends Controller
{
    public function __construct(private readonly StudentGradeService $grades) {}

    public function studentGrades(Request $request): JsonResponse
    {
        return $this->ok($this->grades->report($request->user(), $this->termFilters($request)));
    }

    public function studentExport(Request $request): StreamedResponse
    {
        return $this->grades->studentCsv($request->user(), $this->termFilters($request));
    }

    public function staffStudentGrades(Request $request, Student $student): JsonResponse
    {
        return $this->ok($this->grades->forStudent($student, $this->termFilters($request)));
    }

    public function staffStudentExport(Request $request, Student $student, HistoryExporter $exporter): Response
    {
        $format = $request->validate(['format' => ['nullable', Rule::in(HistoryExporter::FORMATS)]])['format'] ?? 'csv';
        if ($format === 'csv') {
            return $this->grades->studentCsv($request->user(), $this->termFilters($request), $student);
        }

        return $this->grades->studentFile($request->user(), $this->termFilters($request), $student, $format, $exporter);
    }

    /** Every student's grades (published CDM sheets and verified previous records), 50 per page. */
    public function allGrades(Request $request, StudentGradeLedgerService $ledger): JsonResponse
    {
        $filters = $this->ledgerFilters($request);

        return response()->json(['success' => true, ...$ledger->page($filters, (int) ($filters['page'] ?? 1)), 'options' => [
            'academic_years' => DB::table('academic_years')->orderByDesc('school_year')->get(['id', 'school_year']),
            'semesters' => DB::table('semesters')->orderBy('id')->get(['id', 'semester_name']),
        ]])->header('Cache-Control', 'private, no-store');
    }

    /** The same list as PDF, Excel or CSV, in the same order and with the filters printed on top. */
    public function allGradesExport(Request $request, StudentGradeLedgerService $ledger, GradingService $grading, HistoryExporter $exporter): Response
    {
        $filters = $this->ledgerFilters($request);
        $format = $request->validate(['format' => ['nullable', Rule::in(HistoryExporter::FORMATS)]])['format'] ?? 'csv';
        $limit = HistoryExporter::ROW_LIMITS[$format];
        $total = $ledger->count($filters);
        $grading->audit($request->user(), 'grade_report.exported', null, null, ['scope' => 'all_students', 'format' => $format, 'rows' => min($total, $limit), 'filters' => array_filter($filters)]);

        $names = fn (string $table, string $column, mixed $id): ?string => $id ? DB::table($table)->where('id', $id)->value($column) : null;

        return $exporter->download($format, 'Student Grades', 'student-grades', array_filter([
            'Students' => $filters['search'] ?? null ? 'Matching "'.$filters['search'].'"' : 'All students',
            'Program' => $filters['course'] ?? null ? ($names('courses', 'course_code', is_numeric($filters['course']) ? $filters['course'] : null) ?? $filters['course']) : null,
            'Year level' => $filters['year_level'] ?? null,
            'Section' => $filters['section'] ?? null,
            'Academic year' => $names('academic_years', 'school_year', $filters['academic_year_id'] ?? null),
            'Semester' => $names('semesters', 'semester_name', $filters['semester_id'] ?? null),
            'Subject' => $filters['subject'] ?? null,
            'Result' => isset($filters['result']) ? ucfirst($filters['result']) : null,
            'Source' => ['cdm' => 'CDM grade sheets only', 'previous' => 'Previous records only'][$filters['source'] ?? ''] ?? 'CDM grade sheets and verified previous records',
            'Rows' => number_format($total),
        ]), [[
            'title' => 'Grades',
            'headers' => ['Student Number', 'Student Name', 'Program', 'Year', 'Section', 'Academic Year', 'Semester', 'Subject Code', 'Subject Description', 'Units', 'Midterm', 'Finals', 'Final Grade', 'Grade Point', 'Result', 'Professor', 'Source', 'Recorded'],
            'rows' => (function () use ($ledger, $filters, $limit) {
                // One row past the limit lets the exporter say the list was cut short.
                foreach ($ledger->each($filters, $limit + 1) as $row) {
                    yield [
                        $row['student_number'], $row['student_name'], $row['program'], $row['year_level'], $row['section'],
                        $row['academic_year'], $row['semester'], $row['subject_code'], $row['subject_name'], $row['units'],
                        $row['midterm_grade'], $row['finals_grade'], $row['final_grade'], $row['grade_point'], $row['result'],
                        $row['professor'], $row['source'] === 'cdm' ? 'CDM grade sheet' : 'Previous record'.($row['reference'] ? ' ('.$row['reference'].')' : ''),
                        HistoryExporter::localTime($row['recorded_at'], 'Y-m-d'),
                    ];
                }
            })(),
        ]], $request->user()->id);
    }

    public function classExport(Request $request, GradeSheet $gradeSheet): StreamedResponse
    {
        return $this->grades->classCsv($request->user(), $gradeSheet);
    }

    private function termFilters(Request $request): array
    {
        return $request->validate(['academic_year_id' => 'nullable|integer|exists:academic_years,id', 'semester_id' => 'nullable|integer|exists:semesters,id']);
    }

    /** @return array<string, mixed> */
    private function ledgerFilters(Request $request): array
    {
        return $request->validate([
            'search' => 'nullable|string|max:100',
            'course' => 'nullable|string|max:50',
            'year_level' => 'nullable|integer|min:1|max:6',
            'section' => 'nullable|string|max:50',
            'academic_year_id' => 'nullable|integer|exists:academic_years,id',
            'semester_id' => 'nullable|integer|exists:semesters,id',
            'subject' => 'nullable|string|max:100',
            'result' => ['nullable', Rule::in(StudentGradeLedgerService::RESULTS)],
            'source' => ['nullable', Rule::in(StudentGradeLedgerService::SOURCES)],
            'page' => 'nullable|integer|min:1',
        ]);
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }
}
