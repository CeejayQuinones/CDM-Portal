<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\EnrollmentSubject;
use App\Models\GradeSheet;
use App\Models\Role;
use App\Models\SectionSubject;
use App\Models\Student;
use App\Services\Grading\GradingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardSummaryController extends Controller
{
    public function student(Request $request): JsonResponse
    {
        $actor = $request->user()->loadMissing(['role', 'profile']);
        abort_unless($actor->role?->role_name === Role::STUDENT, 403, 'Student dashboard access required.');

        $student = Student::query()
            ->with(['userProfile', 'course'])
            ->where('user_id', $actor->id)
            ->first();
        $enrollment = $student?->enrollments()
            ->with(['section', 'academicYear', 'semester'])
            ->whereIn('status', ['enrolled', 'completed'])
            ->whereHas('academicYear', fn ($query) => $query->where('status', 'active'))
            ->whereHas('semester', fn ($query) => $query->where('status', 'active'))
            ->latest('id')
            ->first();
        $enrollment ??= $student?->enrollments()
            ->with(['section', 'academicYear', 'semester'])
            ->whereIn('status', ['enrolled', 'completed'])
            ->latest('id')
            ->first();
        $profile = $student?->userProfile ?? $actor->profile;

        return $this->ok([
            'identity' => [
                'name' => trim(implode(' ', array_filter([$profile?->first_name, $profile?->middle_name, $profile?->last_name]))),
                'student_number' => $student?->student_number,
                'program' => $student?->course?->course_name,
                'program_code' => $student?->course?->course_code,
                'year_level' => $enrollment?->section?->year_level ?? $student?->year_level,
                'section' => $enrollment?->section?->section_name,
            ],
            'summary' => [
                'enrollment_status' => $enrollment?->status,
                'academic_term' => $enrollment ? trim(($enrollment->academicYear?->school_year ?? '').' · '.($enrollment->semester?->semester_name ?? ''), ' ·') : null,
                'enrolled_subjects' => $enrollment?->enrollmentSubjects()->whereIn('subject_status', ['enrolled', 'completed'])->count() ?? 0,
            ],
            'has_finalized_enrollment' => $enrollment !== null,
        ]);
    }

    public function professor(Request $request, GradingService $grading): JsonResponse
    {
        $actor = $request->user()->loadMissing(['role', 'profile']);
        $professor = $grading->professor($actor);
        $assignmentIds = SectionSubject::query()
            ->where('professor_id', $professor->id)
            ->whereHas('section.academicYear', fn ($query) => $query->where('status', 'active'))
            ->whereHas('section.semester', fn ($query) => $query->where('status', 'active'))
            ->pluck('section_subjects.id');

        $studentCount = $assignmentIds->isEmpty() ? 0 : EnrollmentSubject::query()
            ->from('enrollment_subjects as es')
            ->join('enrollments as e', 'e.id', '=', 'es.enrollment_id')
            ->join('section_subjects as ss', function ($join): void {
                $join->on('ss.section_id', '=', 'e.section_id')
                    ->on('ss.subject_id', '=', 'es.subject_id');
            })
            ->whereIn('ss.id', $assignmentIds)
            ->where('ss.professor_id', $professor->id)
            ->where('es.professor_id', $professor->id)
            ->whereIn('e.status', ['enrolled', 'completed'])
            ->whereIn('es.subject_status', ['enrolled', 'completed'])
            ->distinct('e.student_id')
            ->count('e.student_id');
        $ownedSheets = GradeSheet::query()
            ->where('professor_id', $professor->id)
            ->whereIn('section_subject_id', $assignmentIds);
        $profile = $actor->profile;
        $classes = $this->professorClasses($assignmentIds->all());

        return $this->ok([
            'identity' => [
                'name' => trim(implode(' ', array_filter([$profile?->first_name, $profile?->middle_name, $profile?->last_name]))),
                'faculty_id' => $professor->employee_number,
                'department' => Department::query()->whereKey($professor->department_id)->value('department_name'),
            ],
            'summary' => [
                'assigned_classes' => $assignmentIds->count(),
                'students' => $studentCount,
                'grade_sheets_needing_work' => (clone $ownedSheets)->whereIn('status', ['draft', 'returned'])->count(),
                'submitted_grade_sheets' => (clone $ownedSheets)->where('status', 'submitted')->count(),
                'rejected_grade_sheets' => (clone $ownedSheets)->where(fn ($query) => $query->where('status', 'returned')->orWhere('midterm_status', 'returned'))->count(),
            ],
            // Every class's grade sheet with where it stands (Rejected first), for the dashboard list.
            'grade_sheets' => (clone $ownedSheets)
                ->with('sectionSubject.subject', 'sectionSubject.section')
                ->get()
                ->map(fn (GradeSheet $sheet) => [
                    'id' => $sheet->id,
                    'subject_code' => $sheet->sectionSubject?->subject?->subject_code,
                    'subject_name' => $sheet->sectionSubject?->subject?->subject_name,
                    'section' => $sheet->sectionSubject?->section?->section_name,
                    'status' => $sheet->status,
                    'midterm_status' => $sheet->midterm_status,
                    'return_reason' => $sheet->status === 'returned' ? $sheet->return_reason : ($sheet->midterm_status === 'returned' ? $sheet->midterm_return_reason : null),
                ])
                ->sortBy(fn (array $sheet) => sprintf('%d:%s:%s', $sheet['status'] === 'returned' || $sheet['midterm_status'] === 'returned' ? 0 : 1, $sheet['subject_code'], $sheet['section']))
                ->values()
                ->all(),
            // The subjects and sections this Professor handles this term, and their institutes, shown under the name.
            'classes' => $classes,
            'institutes' => collect($classes)->pluck('institute')->filter()->unique()->values()->all(),
            'has_assignments' => $assignmentIds->isNotEmpty(),
        ]);
    }

    /**
     * One row per assigned class (active term): subject, section, program, institute, enrolled students and
     * where its grade sheet stands. The student count uses the same roster rule as Grading.
     *
     * @param  array<int, int>  $assignmentIds
     * @return array<int, array<string, mixed>>
     */
    private function professorClasses(array $assignmentIds): array
    {
        if ($assignmentIds === []) {
            return [];
        }

        return SectionSubject::query()
            ->whereIn('section_subjects.id', $assignmentIds)
            ->with(['section.course.department', 'subject', 'gradeSheet'])
            ->select('section_subjects.*')
            ->selectSub(function ($query): void {
                $query->from('enrollment_subjects as es')->join('enrollments as e', 'e.id', '=', 'es.enrollment_id')
                    ->whereColumn('es.subject_id', 'section_subjects.subject_id')
                    ->where(fn ($roster) => $roster->whereColumn('es.section_subject_id', 'section_subjects.id')
                        ->orWhere(fn ($home) => $home->whereNull('es.section_subject_id')
                            ->whereColumn('e.section_id', 'section_subjects.section_id')))
                    ->whereIn('e.status', ['enrolled', 'completed'])->whereIn('es.subject_status', ['enrolled', 'completed'])
                    ->selectRaw('count(*)');
            }, 'student_count')
            ->get()
            ->map(fn (SectionSubject $assignment) => [
                'id' => $assignment->id,
                'subject_code' => $assignment->subject?->subject_code,
                'subject_name' => $assignment->subject?->subject_name,
                'section' => $assignment->section?->section_name,
                'year_level' => $assignment->section?->year_level,
                'program' => $assignment->section?->course?->course_code ?? $assignment->section?->course?->course_name,
                'institute' => $assignment->section?->course?->department?->department_name,
                'student_count' => (int) $assignment->student_count,
                'sheet_status' => $assignment->gradeSheet?->status,
                'midterm_status' => $assignment->gradeSheet?->midterm_status,
            ])
            ->sortBy(fn (array $class) => sprintf('%s:%s:%s', $class['subject_code'], $class['year_level'], $class['section']))
            ->values()
            ->all();
    }

    private function ok(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }
}
