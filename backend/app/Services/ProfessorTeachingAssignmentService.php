<?php

namespace App\Services;

use App\Models\EnrollmentSubject;
use App\Models\GradeSheet;
use App\Models\Professor;
use App\Models\Role;
use App\Models\Section;
use App\Models\SectionSubject;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ProfessorTeachingAssignmentService
{
    public function __construct(private readonly AccountAuditWriter $audit) {}

    public function options(Professor $professor): array
    {
        $sections = Section::query()
            ->with(['course', 'curriculum.subjects', 'academicYear', 'semester', 'schedules'])
            ->where('status', 'open')
            ->whereHas('course', fn ($query) => $query->where('department_id', $professor->department_id)->where('status', 'active'))
            ->whereHas('curriculum', fn ($query) => $query->where('status', 'active')->whereColumn('curriculums.course_id', 'sections.course_id'))
            ->whereHas('academicYear', fn ($query) => $query->where('status', 'active'))
            ->whereHas('semester', fn ($query) => $query->where('status', 'active'))
            ->orderByDesc('academic_year_id')->orderBy('section_name')->get()
            ->map(function (Section $section): array {
                return [
                    'id' => $section->id,
                    'name' => $section->section_name,
                    'program' => $section->course->course_code,
                    'year_level' => $section->year_level,
                    'term' => $section->academicYear->school_year.' · '.$section->semester->semester_name,
                    'subjects' => $section->curriculum->subjects
                        ->filter(fn (Subject $subject): bool => $subject->status === 'active'
                            && (int) $subject->semester_id === (int) $section->semester_id
                            && (int) $subject->year_level === (int) $section->year_level)
                        ->map(function (Subject $subject) use ($section): array {
                            $offering = $section->schedules->firstWhere('subject_id', $subject->id);

                            return [
                                'id' => $subject->id,
                                'code' => $subject->subject_code,
                                'name' => $subject->subject_name,
                                'professor_id' => $offering?->professor_id,
                            ];
                        })->values()->all(),
                ];
            })->values()->all();

        $assigned = SectionSubject::query()
            ->with(['section.course', 'section.academicYear', 'section.semester', 'subject', 'meetings'])
            ->where('professor_id', $professor->id)->orderBy('section_id')->orderBy('subject_id')->get()
            ->map(fn (SectionSubject $offering): array => [
                'section_id' => $offering->section_id,
                'subject_id' => $offering->subject_id,
                'section_name' => $offering->section?->section_name,
                'program' => $offering->section?->course?->course_code,
                'year_level' => $offering->section?->year_level,
                'term' => $offering->section?->academicYear?->school_year.' · '.$offering->section?->semester?->semester_name,
                'subject_code' => $offering->subject?->subject_code,
                'subject_name' => $offering->subject?->subject_name,
                'locked' => $this->isProtected($offering),
            ])->values()->all();

        return ['sections' => $sections, 'assigned' => $assigned];
    }

    public function sync(User $actor, Professor $professor, array $pairs): void
    {
        DB::transaction(function () use ($actor, $professor, $pairs): void {
            $professor = Professor::query()->with('user.role')->lockForUpdate()->findOrFail($professor->id);
            abort_unless($professor->status === 'active' && $professor->user?->status === 'active'
                && $professor->user->role?->role_name === Role::PROFESSOR, 422, 'Choose an active Professor account.');

            $requested = [];
            foreach ($pairs as $pair) {
                $key = $pair['section_id'].':'.$pair['subject_id'];
                abort_if(isset($requested[$key]), 422, 'A section and subject can only be assigned once.');
                $requested[$key] = $pair;
            }

            $current = SectionSubject::query()->where('professor_id', $professor->id)->lockForUpdate()->get();
            $before = $current->map(fn ($item) => $item->section_id.':'.$item->subject_id)->all();
            $currentKeys = array_fill_keys($before, true);
            foreach ($current as $offering) {
                if (isset($requested[$offering->section_id.':'.$offering->subject_id])) {
                    continue;
                }
                abort_if($this->isProtected($offering), 409, 'A scheduled, graded, or student-linked teaching assignment cannot be removed here.');
                $offering->forceFill(['professor_id' => null, 'version' => $offering->version + 1])->save();
            }

            foreach ($requested as $key => $pair) {
                if (isset($currentKeys[$key])) {
                    continue;
                }
                $section = Section::query()->with(['course', 'curriculum', 'academicYear', 'semester'])
                    ->lockForUpdate()->findOrFail($pair['section_id']);
                abort_unless($section->status === 'open' && $section->course?->status === 'active'
                    && (int) $section->course?->department_id === (int) $professor->department_id
                    && $section->curriculum?->status === 'active'
                    && (int) $section->curriculum?->course_id === (int) $section->course_id
                    && $section->academicYear?->status === 'active' && $section->semester?->status === 'active',
                    422, 'Choose an open section in this Professor institute and an active academic term.');
                $subject = Subject::query()->lockForUpdate()->findOrFail($pair['subject_id']);
                abort_unless($subject->status === 'active'
                    && (int) $subject->curriculum_id === (int) $section->curriculum_id
                    && (int) $subject->semester_id === (int) $section->semester_id
                    && (int) $subject->year_level === (int) $section->year_level,
                    422, 'Choose an active subject from the Section curriculum, semester, and year level.');

                $offering = SectionSubject::query()->where('section_id', $section->id)
                    ->where('subject_id', $subject->id)->lockForUpdate()->first();
                abort_if($offering && $offering->professor_id && (int) $offering->professor_id !== (int) $professor->id,
                    409, 'This section and subject already have another Professor. Use Scheduling to review reassignment.');
                abort_if($offering && ! $offering->professor_id && $this->isProtected($offering),
                    409, 'This offering already has a schedule or student record. Review it in Scheduling.');
                if (! $offering) {
                    SectionSubject::query()->create(['section_id' => $section->id, 'subject_id' => $subject->id, 'professor_id' => $professor->id]);
                } elseif (! $offering->professor_id) {
                    $offering->forceFill(['professor_id' => $professor->id, 'version' => $offering->version + 1])->save();
                }
            }

            $after = array_keys($requested);
            sort($before);
            sort($after);
            if ($before !== $after) {
                $this->audit->record($actor, $professor->user, 'professor_teaching_assignments_updated', [
                    'before' => $before,
                    'after' => $after,
                ]);
            }
        }, 3);
    }

    private function isProtected(SectionSubject $offering): bool
    {
        return filled($offering->day) || filled($offering->start_time) || filled($offering->end_time)
            || filled($offering->room) || $offering->meetings()->exists()
            || GradeSheet::query()->where('section_subject_id', $offering->id)->exists()
            || DB::table('enrollment_application_subjects')->where('section_subject_id', $offering->id)->exists()
            || EnrollmentSubject::query()->where('subject_id', $offering->subject_id)
                ->whereHas('enrollment', fn ($query) => $query->where('section_id', $offering->section_id))->exists();
    }
}
