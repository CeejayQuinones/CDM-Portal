<?php

namespace App\Http\Controllers\Api\Enrollment;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\Enrollment\EnrollmentApplication;
use App\Models\Enrollment\EnrollmentPeriod;
use App\Models\Enrollment\EnrollmentSubjectPetition as Petition;
use App\Models\EnrollmentSubject;
use App\Models\GradeSheet;
use App\Models\Professor;
use App\Models\SectionSubject;
use App\Models\Student;
use App\Models\Subject;
use App\Notifications\EnrollmentNotice;
use App\Services\Enrollment\EnrollmentAccess;
use App\Services\Enrollment\EnrollmentAcademicService;
use App\Services\Enrollment\EnrollmentAuditWriter;
use App\Services\Enrollment\BackSubjectRegistry;
use App\Services\Enrollment\EnrollmentSchedulePublication;
use App\Services\Enrollment\EnrollmentTeachingPlacementService;
use App\Services\Enrollment\RetakePetitionEligibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Registrar workbench ("Petition classes") for endorsed subject petitions: retakes of failed
 * subjects and requests to open an unoffered subject. Petitions are grouped by subject, program,
 * curriculum and term; one published class can take every endorsed student in a group.
 */
class EnrollmentBackSubjectController extends Controller
{
    public function __construct(
        private readonly RetakePetitionEligibility $eligibility,
        private readonly EnrollmentAcademicService $academic,
        private readonly EnrollmentTeachingPlacementService $placements,
        private readonly EnrollmentAuditWriter $audit,
        private readonly EnrollmentSchedulePublication $publication,
        private readonly BackSubjectRegistry $backSubjects,
    ) {}

    public function index(Request $request): JsonResponse
    {
        EnrollmentAccess::require($request->user(), true);
        $input = $request->validate([
            'period_id' => ['nullable', 'integer', Rule::exists('enrollment_periods', 'id')],
            'search' => ['nullable', 'string', 'max:100'],
            'petition_type' => ['nullable', Rule::in(Petition::TYPES)],
        ]);
        $groups = DB::table('enrollment_subject_petitions as p')
            ->join('students as st', 'st.id', '=', 'p.student_id')
            ->join('subjects as su', 'su.id', '=', 'p.subject_id')
            ->join('courses as co', 'co.id', '=', 'st.course_id')
            ->join('enrollment_periods as ep', 'ep.id', '=', 'p.enrollment_period_id')
            ->join('academic_years as ay', 'ay.id', '=', 'ep.academic_year_id')
            ->join('semesters as sem', 'sem.id', '=', 'ep.semester_id')
            ->when($input['petition_type'] ?? null, fn ($query, $type) => $query->where('p.petition_type', $type))
            ->whereIn('p.status', [Petition::STATUS_PENDING, Petition::STATUS_ENDORSED, Petition::STATUS_DECLINED])
            ->when($input['period_id'] ?? null, fn ($query, $id) => $query->where('p.enrollment_period_id', $id))
            ->when(trim($input['search'] ?? ''), fn ($query, $search) => $query->where(fn ($match) => $match
                ->where('su.subject_code', 'like', '%'.$search.'%')
                ->orWhere('su.subject_name', 'like', '%'.$search.'%')
                ->orWhere('co.course_code', 'like', '%'.$search.'%')))
            ->selectRaw('p.enrollment_period_id as period_id, p.subject_id, st.course_id, st.curriculum_id, su.subject_code, su.subject_name, co.course_code, ay.school_year, sem.semester_name, COUNT(*) as petition_count, SUM(CASE WHEN p.status = ? THEN 1 ELSE 0 END) as endorsed_count, SUM(CASE WHEN p.petition_type = ? THEN 1 ELSE 0 END) as retake_count, SUM(CASE WHEN p.petition_type = ? THEN 1 ELSE 0 END) as opening_count', [Petition::STATUS_ENDORSED, Petition::TYPE_RETAKE, Petition::TYPE_OPENING])
            ->groupBy('p.enrollment_period_id', 'p.subject_id', 'st.course_id', 'st.curriculum_id', 'su.subject_code', 'su.subject_name', 'co.course_code', 'ay.school_year', 'sem.semester_name')
            ->orderByDesc('p.enrollment_period_id')->orderBy('su.subject_code')->paginate(25);

        return response()->json(['success' => true, 'data' => $groups]);
    }

    public function show(Request $request): JsonResponse
    {
        EnrollmentAccess::require($request->user(), true);
        $input = $request->validate([
            'period_id' => ['required', 'integer', Rule::exists('enrollment_periods', 'id')],
            'subject_id' => ['required', 'integer', Rule::exists('subjects', 'id')],
            'course_id' => ['required', 'integer', Rule::exists('courses', 'id')],
            'curriculum_id' => ['required', 'integer', Rule::exists('curriculums', 'id')],
        ]);
        $period = EnrollmentPeriod::with(['academicYear', 'semester'])->findOrFail($input['period_id']);
        $subject = Subject::findOrFail($input['subject_id']);
        abort_unless((int) $subject->curriculum_id === (int) $input['curriculum_id'], 422, 'The subject and curriculum do not match.');
        $petitions = Petition::with(['student.userProfile', 'student.user', 'student.course'])
            ->where('status', '!=', Petition::STATUS_WITHDRAWN)
            ->where('enrollment_period_id', $period->id)->where('subject_id', $subject->id)
            ->whereHas('student', fn ($query) => $query->where('course_id', $input['course_id'])->where('curriculum_id', $input['curriculum_id']))
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [Petition::STATUS_ENDORSED])
            ->orderBy('id')->paginate(50);
        $studentIds = $petitions->getCollection()->pluck('student_id');
        $enrollments = Enrollment::with(['enrollmentSubjects' => fn ($query) => $query->where('subject_id', $subject->id)])
            ->whereIn('student_id', $studentIds)->where('academic_year_id', $period->academic_year_id)
            ->where('semester_id', $period->semester_id)->get()->keyBy('student_id');
        $applications = EnrollmentApplication::whereIn('student_id', $studentIds)
            ->where('period_id', $period->id)->where('status', 'approved')->get(['id', 'student_id'])->keyBy('student_id');
        $addedRows = DB::table('enrollment_subject_amendments')->where('action', 'add')
            ->whereIn('enrollment_subject_id', $enrollments->flatMap(fn (Enrollment $enrollment) => $enrollment->enrollmentSubjects->pluck('id')))
            ->pluck('petition_id', 'enrollment_subject_id');
        $petitions->getCollection()->transform(function (Petition $petition) use ($enrollments, $applications, $addedRows): Petition {
            $enrollment = $enrollments->get($petition->student_id);
            $load = $enrollment?->enrollmentSubjects->first();
            $petition->setAttribute('enrollment_state', $enrollment?->status ?? ($applications->has($petition->student_id) ? 'approved_application' : 'not_finalized'));
            $petition->setAttribute('enrollment_subject_id', $load?->id);
            $petition->setAttribute('subject_status', $load?->subject_status);
            $petition->setAttribute('can_drop', $load && $load->subject_status === 'enrolled'
                && (int) ($addedRows[$load->id] ?? 0) === (int) $petition->id);
            $petition->setAttribute('application_id', $applications->get($petition->student_id)?->id);
            return $petition;
        });
        $offerings = SectionSubject::with(['section', 'professor.user.profile', 'meetings'])
            ->where('subject_id', $subject->id)->whereHas('section', fn ($query) => $query
                ->where('course_id', $input['course_id'])->where('curriculum_id', $input['curriculum_id'])
                ->where('academic_year_id', $period->academic_year_id)->where('semester_id', $period->semester_id)
                ->where('year_level', $subject->year_level))
            ->orderBy('id')->get()->map(function (SectionSubject $offering): array {
                return $this->publication->staffView($offering) + [
                    'occupied_count' => $this->academic->occupied($offering->section, false),
                ];
            });
        $offerings = $this->backSubjects->annotate($offerings);

        return response()->json(['success' => true, 'data' => compact('period', 'subject', 'petitions', 'offerings')]);
    }

    /** A registrar confirms one add or drop; both the roster and audit record commit together. */
    public function amend(Request $request, Petition $petition): JsonResponse
    {
        $actor = EnrollmentAccess::require($request->user(), true);
        $input = $request->validate([
            'action' => ['required', Rule::in(['add', 'drop'])],
            'assignment_id' => ['required_if:action,add', 'nullable', 'integer', Rule::exists('section_subjects', 'id')],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $result = DB::transaction(function () use ($petition, $actor, $input): EnrollmentSubject {
            $petition = Petition::with(['period', 'subject', 'student.user'])->whereKey($petition->id)->lockForUpdate()->firstOrFail();
            abort_unless($petition->status === Petition::STATUS_ENDORSED, 409, 'Endorse the petition before amending enrollment.');
            $student = Student::whereKey($petition->student_id)->lockForUpdate()->firstOrFail();
            $period = $petition->period;
            $subject = $petition->subject;
            $enrollment = Enrollment::where('student_id', $student->id)
                ->where('academic_year_id', $period->academic_year_id)->where('semester_id', $period->semester_id)
                ->lockForUpdate()->first();
            abort_unless($enrollment && $enrollment->status === 'enrolled', 409, 'This student needs a finalized enrollment before an add/drop amendment.');
            abort_unless((int) $subject->curriculum_id === (int) $student->curriculum_id, 409, 'The student curriculum changed.');
            $row = EnrollmentSubject::where('enrollment_id', $enrollment->id)->where('subject_id', $subject->id)->lockForUpdate()->first();
            if ($input['action'] === 'add') {
                abort_unless($subject->status === 'active', 409, 'This subject is no longer active.');
                $period->loadMissing(['academicYear', 'semester']);
                abort_unless($period->academicYear?->status === 'active' && $period->semester?->status === 'active', 409,
                    'The academic term is no longer active.');
                abort_if($row, 409, 'This subject already has an enrollment row. Review it before another amendment.');
                if ($petition->isRetake()) {
                    abort_unless($this->eligibility->recordedFailureStillValid($petition)
                        && $this->eligibility->options($student, $period)->contains('id', $subject->id), 409,
                        'The failed-grade evidence or current load changed. Review the student record.');
                } else {
                    abort_if($this->eligibility->hasPassed($student, $subject->id), 409,
                        'This student already passed the subject. Review the student record.');
                }
                $assignment = SectionSubject::with(['section', 'meetings'])->whereKey($input['assignment_id'])->lockForUpdate()->firstOrFail();
                $section = $assignment->section;
                abort_unless((int) $assignment->subject_id === (int) $subject->id && $assignment->professor_id
                    && $section?->status === 'open' && (int) $section->course_id === (int) $student->course_id
                    && (int) $section->curriculum_id === (int) $student->curriculum_id
                    && (int) $section->academic_year_id === (int) $period->academic_year_id
                    && (int) $section->semester_id === (int) $period->semester_id
                    && (int) $section->year_level === (int) $subject->year_level, 422,
                    'Choose an open teaching section for this subject, program, curriculum, and term.');
                abort_unless($assignment->published_snapshot && $assignment->published_at, 409, 'Publish the class schedule before enrolling students.');
                abort_unless($this->publication->state($assignment) === 'published', 409, 'Publish the pending schedule changes before adding students.');
                $alreadyInTeachingSection = (int) $enrollment->section_id === (int) $section->id
                    || EnrollmentSubject::where('enrollment_id', $enrollment->id)->where('subject_status', 'enrolled')
                        ->whereHas('teachingAssignment', fn ($query) => $query->where('section_id', $section->id))->exists();
                abort_unless($alreadyInTeachingSection || $this->academic->occupied($section, true) < $section->capacity, 409, 'The teaching section is full.');
                $sheet = GradeSheet::where('section_subject_id', $assignment->id)->lockForUpdate()->first();
                abort_if($sheet && $sheet->status !== 'draft', 409, 'The professor grade sheet has already entered review.');
                $current = EnrollmentSubject::with('teachingAssignment.meetings')->where('enrollment_id', $enrollment->id)
                    ->where('subject_status', 'enrolled')->lockForUpdate()->get();
                $this->placements->assertNoTimetableConflict($current->pluck('teachingAssignment')->push($assignment));
                $row = EnrollmentSubject::create([
                    'enrollment_id' => $enrollment->id, 'subject_id' => $subject->id,
                    'section_subject_id' => $assignment->id, 'professor_id' => $assignment->professor_id,
                    'subject_status' => 'enrolled', 'remarks' => 'In Progress',
                ]);
            } else {
                abort_unless($row && $row->subject_status === 'enrolled', 409, 'There is no active enrollment in this subject to drop.');
                $added = DB::table('enrollment_subject_amendments')->where('enrollment_subject_id', $row->id)->where('petition_id', $petition->id)->where('action', 'add')->exists();
                abort_unless($added, 409, 'Only a subject added through this petition can be dropped here.');
                abort_if($row->final_grade !== null || DB::table('grades')->where('enrollment_subject_id', $row->id)->exists()
                    || DB::table('grade_scores')->where('enrollment_subject_id', $row->id)->exists()
                    || DB::table('grade_submission_students')->where('enrollment_subject_id', $row->id)->exists(), 409,
                    'Grades already exist for this student. Resolve the grade record before dropping the subject.');
                $assignment = SectionSubject::whereKey($row->section_subject_id)->firstOrFail();
                $sheet = GradeSheet::where('section_subject_id', $assignment->id)->lockForUpdate()->first();
                abort_if($sheet && $sheet->status !== 'draft', 409, 'The professor grade sheet has already entered review.');
                $row->update(['subject_status' => 'dropped', 'remarks' => 'Dropped']);
            }
            DB::table('enrollment_subject_amendments')->insert([
                'enrollment_id' => $enrollment->id, 'enrollment_subject_id' => $row->id,
                'petition_id' => $petition->id, 'section_subject_id' => $assignment->id,
                'action' => $input['action'], 'reason' => trim($input['reason']),
                'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor, $input['action'] === 'add' ? 'back_subject_added' : 'back_subject_dropped', 'enrollment', $enrollment->id, [
                'petition_id' => $petition->id, 'subject_id' => $subject->id, 'section_subject_id' => $assignment->id,
                'petition_type' => $petition->petition_type,
            ]);
            $petition->student->user?->notify(new EnrollmentNotice(
                'back_subject_'.$input['action'],
                'Your '.($petition->isRetake() ? $subject->subject_code.' back subject' : 'requested subject '.$subject->subject_code).' was '
                    .($input['action'] === 'add' ? 'added' : 'dropped').' by the Registrar. Review your enrollment record.',
                $enrollment->id,
            ));
            Professor::with('user')->find($assignment->professor_id)?->user?->notify(new EnrollmentNotice(
                'back_subject_roster_changed',
                'The roster for '.$subject->subject_code.' changed after a Registrar add/drop review. Review your class list.',
                $assignment->section_id,
            ));
            return $row;
        }, 3);

        return response()->json(['success' => true, 'data' => $result]);
    }
}
