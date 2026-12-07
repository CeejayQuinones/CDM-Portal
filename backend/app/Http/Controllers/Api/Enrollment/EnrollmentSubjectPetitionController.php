<?php

namespace App\Http\Controllers\Api\Enrollment;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Enrollment\EnrollmentPeriod;
use App\Models\Enrollment\EnrollmentSubjectPetition as Petition;
use App\Models\Enrollment\EnrollmentWorkflowEvent;
use App\Models\Role;
use App\Models\Student;
use App\Models\Subject;
use App\Notifications\EnrollmentNotice;
use App\Services\Enrollment\EnrollmentAccess;
use App\Services\Enrollment\EnrollmentAuditWriter;
use App\Services\Enrollment\EnrollmentSchedulePublication;
use App\Services\Enrollment\RetakePetitionEligibility;
use App\Models\Enrollment as EnrollmentRecord;
use App\Models\EnrollmentSubject;
use App\Models\HistoricalGradeRecord;
use App\Models\User;
use App\Services\Exports\HistoryExporter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Subject petitions: a Student asks the Registrar to open an unoffered
 * curriculum subject or to retake a failed one. Staff endorse or decline.
 * Endorsement is a review decision only; it never enrolls, reserves a seat,
 * creates a Section, or publishes a schedule. Endorsed petitions of either type
 * are added to a class in Petition classes (EnrollmentBackSubjectController).
 *
 * A Student can withdraw a pending request and send a declined or withdrawn one
 * again in the same term; staff can reopen a decision with a reason. Every step
 * is written to the enrollment audit log in the same transaction.
 */
class EnrollmentSubjectPetitionController extends Controller
{
    private const STAFF_PAGE_SIZE = 25;

    private const REOPEN_REASON_MIN = 8;

    /** Audit actions shown as petition activity, with the label staff read. */
    private const ACTIVITY_LABELS = [
        'enrollment.petition_filed' => 'Submitted',
        'enrollment.petition_resubmitted' => 'Sent again',
        'enrollment.petition_withdrawn' => 'Withdrawn by student',
        'enrollment.petition_endorsed' => 'Endorsed',
        'enrollment.petition_declined' => 'Declined',
        'enrollment.petition_reopened' => 'Reopened for review',
    ];

    public function __construct(
        private readonly RetakePetitionEligibility $eligibility,
        private readonly EnrollmentSchedulePublication $publication,
        private readonly EnrollmentAuditWriter $audit,
    ) {}

    /** The Student's petition workspace for the open term: back subjects, requestable subjects, and history. */
    public function studentIndex(Request $request): JsonResponse
    {
        $student = $this->student($request);
        $period = $this->openPeriod();
        $petitions = Petition::where('student_id', $student->id)
            ->with(['subject:id,subject_code,subject_name', 'period.academicYear:id,school_year', 'period.semester:id,semester_name'])
            ->latest()->limit(50)->get();

        if (! $period) {
            return $this->studentWorkspace($student, null, collect(), collect(), collect(), $petitions);
        }

        $offeredIds = $this->eligibility->offeredSubjectIds($student, $period);
        $enrolledIds = $this->eligibility->currentLoadSubjectIds($student, $period);
        // A declined or withdrawn request does not hold the subject: the Student may send it again.
        $petitionedIds = Petition::where('student_id', $student->id)->whereIn('status', Petition::ACTIVE)
            ->where('enrollment_period_id', $period->id)->pluck('subject_id')->map(fn ($id): int => (int) $id)->all();

        $classes = $this->currentClasses($student, $period);
        foreach ($petitions as $petition) {
            if ((int) $petition->enrollment_period_id === (int) $period->id) {
                $petition->setAttribute('offered_this_term', in_array((int) $petition->subject_id, $offeredIds, true));
                $petition->setAttribute('enrolled_this_term', in_array((int) $petition->subject_id, $enrolledIds, true));
                $petition->setAttribute('current_class', $classes[(int) $petition->subject_id] ?? null);
            }
        }

        $backSubjects = $this->eligibility->backSubjects($student, $period);
        $failures = $this->failedResults($backSubjects);
        $termPetitions = $petitions->where('enrollment_period_id', $period->id)->keyBy('subject_id');
        $backSubjects->each(function (Subject $subject) use ($offeredIds, $classes, $failures, $termPetitions): void {
            $subject->setAttribute('offered_this_term', in_array($subject->id, $offeredIds, true));
            $subject->setAttribute('failed_result', $failures[$subject->id] ?? null);
            $subject->setAttribute('current_class', $classes[$subject->id] ?? null);
            $petition = $termPetitions->get($subject->id);
            $subject->setAttribute('petition', $petition ? [
                'id' => $petition->id, 'status' => $petition->status, 'review_note' => $petition->review_note,
                'resubmissions' => (int) $petition->resubmissions,
            ] : null);
        });
        $retakeSubjects = $backSubjects
            ->reject(fn (Subject $subject) => $subject->currently_enrolled || $subject->offered_this_term || in_array($subject->id, $petitionedIds, true))
            ->values();
        // Failed back subjects use the retake path, never the general opening path.
        $openingSubjects = $student->curriculum_id
            ? Subject::with('semester:id,semester_name')
                ->where('curriculum_id', $student->curriculum_id)->where('status', 'active')
                ->whereNotIn('id', [...$offeredIds, ...$petitionedIds, ...$backSubjects->pluck('id')->all()])
                ->orderBy('subject_code')->get(['id', 'semester_id', 'subject_code', 'subject_name', 'year_level'])
            : collect();

        return $this->studentWorkspace($student, $period, $openingSubjects, $retakeSubjects, $backSubjects, $petitions);
    }

    public function store(Request $request): JsonResponse
    {
        $student = $this->student($request);
        $input = $request->validate([
            'subject_id' => ['required', 'integer', Rule::exists('subjects', 'id')],
            'petition_type' => ['sometimes', Rule::in(Petition::TYPES)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $type = $input['petition_type'] ?? Petition::TYPE_OPENING;

        $petition = DB::transaction(function () use ($student, $input, $type): Petition {
            // Serialises concurrent submissions from the same Student.
            $student = Student::with('user.role')->whereKey($student->id)->lockForUpdate()->firstOrFail();
            $period = $this->openPeriod();
            abort_unless($period, 409, 'No enrollment term is currently open for petitions.');
            abort_unless($student->curriculum_id && $student->course_id, 409, 'Your program and curriculum must be verified first.');
            $subject = Subject::whereKey($input['subject_id'])->where('curriculum_id', $student->curriculum_id)
                ->where('status', 'active')->first();
            abort_unless($subject, 422, 'Choose an active subject from your curriculum.');

            $alreadyOffered = in_array($subject->id, $this->eligibility->offeredSubjectIds($student, $period), true);
            $failure = null;
            if ($type === Petition::TYPE_RETAKE) {
                $eligible = $this->eligibility->options($student, $period)->firstWhere('id', $subject->id);
                abort_unless($eligible, 422, 'A retake petition requires a failed official result from a prior term and no passing result or current enrollment.');
                abort_if($alreadyOffered, 409, 'This subject already has a section this term. Check enrollment, or contact the registrar if the section is closed.');
                $failure = $eligible->failure_evidence;
            } else {
                abort_if($alreadyOffered, 409, 'This subject is already offered this term.');
                abort_if($this->eligibility->backSubjects($student, $period)->contains('id', $subject->id), 409,
                    'This is a failed back subject. Choose a retake request instead.');
            }
            $existing = Petition::where('student_id', $student->id)->where('subject_id', $subject->id)
                ->where('enrollment_period_id', $period->id)->lockForUpdate()->first();
            abort_if($existing && ! in_array($existing->status, Petition::RESUBMITTABLE, true), 409,
                'You already have a request for this subject this term. Check “My requests” below.');
            $values = [
                'petition_type' => $type,
                'failure_source_type' => $failure['source'] ?? null,
                'failure_source_id' => $failure['id'] ?? null,
                'status' => Petition::STATUS_PENDING,
                'reason' => $this->cleanText($input['reason'] ?? null),
                'submitted_at' => now(),
            ];

            if ($existing) {
                // One row per Student, subject and term: sending again reopens it. The earlier
                // decision and note stay in the audit log.
                $previous = $existing->status;
                $existing->update($values + [
                    'resubmissions' => (int) $existing->resubmissions + 1,
                    'review_note' => null, 'reviewed_by' => null, 'reviewed_at' => null,
                ]);
                $this->recordActivity($student->user, 'petition_resubmitted', $existing, $previous);

                return $existing;
            }

            $petition = Petition::create($values + [
                'student_id' => $student->id,
                'subject_id' => $subject->id,
                'enrollment_period_id' => $period->id,
                'resubmissions' => 0,
            ]);
            $this->recordActivity($student->user, 'petition_filed', $petition);

            return $petition;
        });

        return response()->json(['success' => true, 'data' => $petition->load('subject:id,subject_code,subject_name')], 201);
    }

    /** Registrar queue: pending first, then by submission age; counts follow every filter except status. */
    public function staffIndex(Request $request): JsonResponse
    {
        EnrollmentAccess::require($request->user(), true);
        $input = $this->staffFilters($request);

        $filtered = $this->filteredQueue($input);
        $counts = (clone $filtered)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $direction = ($input['sort'] ?? 'oldest') === 'newest' ? 'desc' : 'asc';
        $page = $filtered
            ->when($input['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->with([
                'student.userProfile:id,first_name,last_name', 'student.course:id,course_code,course_name',
                'subject:id,subject_code,subject_name,year_level',
                'period.academicYear:id,school_year', 'period.semester:id,semester_name',
                'reviewer:id,username', 'reviewer.profile:id,user_id,first_name,last_name',
            ])
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [Petition::STATUS_PENDING])
            ->orderBy('submitted_at', $direction)->orderBy('id', $direction)
            ->paginate((int) ($input['per_page'] ?? self::STAFF_PAGE_SIZE))->withQueryString();
        $activity = $this->activity($page->getCollection()->pluck('id'));
        $classes = $this->addedClasses($page->getCollection()->pluck('id'));
        $page->getCollection()->each(function (Petition $petition) use ($activity, $classes): void {
            $petition->setAttribute('activity', $activity[$petition->id] ?? []);
            $petition->setAttribute('added_class', $classes[$petition->id] ?? null);
        });

        return response()->json([
            'success' => true,
            'data' => $page,
            'filters' => $this->filterOptions(),
            'counts' => collect(Petition::STATUSES)->mapWithKeys(fn (string $status) => [$status => (int) ($counts[$status] ?? 0)]),
        ]);
    }

    public function review(Request $request, Petition $petition): JsonResponse
    {
        $actor = EnrollmentAccess::require($request->user(), true);
        $input = $request->validate([
            'decision' => ['required', Rule::in(Petition::DECISIONS)],
            'review_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = DB::transaction(function () use ($petition, $actor, $input): Petition {
            $locked = Petition::whereKey($petition->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->status === Petition::STATUS_WITHDRAWN, 409, 'The student withdrew this request.');
            abort_unless($locked->isPending(), 409, 'This petition has already been reviewed. Reload to see the decision.');
            if ($input['decision'] === Petition::STATUS_ENDORSED) {
                if ($locked->isRetake()) {
                    // Grades may have been corrected since submission; never endorse on stale evidence.
                    $stillEligible = $this->eligibility->options($locked->student, $locked->period)->contains('id', $locked->subject_id)
                        && $this->eligibility->recordedFailureStillValid($locked);
                    abort_unless($stillEligible, 409, 'The failed-grade evidence or enrollment changed. Review the student record before endorsing.');
                } else {
                    $locked->loadMissing(['student', 'subject']);
                    abort_unless($locked->subject?->status === 'active'
                        && (int) $locked->subject->curriculum_id === (int) $locked->student?->curriculum_id, 409,
                        'The subject is no longer active in this student’s curriculum. Decline the request instead.');
                }
            }

            $locked->update([
                'status' => $input['decision'],
                'review_note' => $this->cleanText($input['review_note'] ?? null),
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);
            $this->recordActivity($actor, $input['decision'] === Petition::STATUS_ENDORSED ? 'petition_endorsed' : 'petition_declined', $locked, Petition::STATUS_PENDING);
            $locked->load(['student.user', 'subject:id,subject_code']);
            // Database channel, so the notice commits or rolls back with the decision.
            $locked->student->user?->notify(new EnrollmentNotice(
                'petition_reviewed',
                "Your petition for {$locked->subject->subject_code} was {$input['decision']}. Open Enrollment → Petitions for details.",
                $locked->id,
            ));

            return $locked;
        });

        return response()->json(['success' => true, 'data' => $result]);
    }

    /** The Student takes back a request that has not been reviewed yet. */
    public function withdraw(Request $request, Petition $petition): JsonResponse
    {
        $student = $this->student($request);
        abort_unless((int) $petition->student_id === (int) $student->id, 404);

        $result = DB::transaction(function () use ($petition, $student): Petition {
            $locked = Petition::whereKey($petition->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->isPending(), 409, 'Only a request that is still waiting for review can be withdrawn.');
            $locked->update(['status' => Petition::STATUS_WITHDRAWN, 'reviewed_by' => null, 'reviewed_at' => null]);
            $this->recordActivity($student->user()->with('role')->firstOrFail(), 'petition_withdrawn', $locked, Petition::STATUS_PENDING);

            return $locked;
        });

        return response()->json(['success' => true, 'data' => $result->load('subject:id,subject_code,subject_name')]);
    }

    /**
     * Staff return a decided petition to review, e.g. after a mistaken decision or a grade
     * correction. An endorsed petition whose student is already in a class through it must
     * have that subject dropped first, so the roster and the decision never disagree.
     */
    public function reopen(Request $request, Petition $petition): JsonResponse
    {
        $actor = EnrollmentAccess::require($request->user(), true);
        $input = $request->validate(['reason' => ['required', 'string', 'min:'.self::REOPEN_REASON_MIN, 'max:1000']]);

        $result = DB::transaction(function () use ($petition, $actor, $input): Petition {
            $locked = Petition::whereKey($petition->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, Petition::DECISIONS, true), 409,
                $locked->isPending() ? 'This petition is already waiting for review.' : 'A withdrawn request can only be sent again by the student.');
            abort_if($this->addedClasses([$locked->id])->isNotEmpty(), 409,
                'The student is in a class through this petition. Drop the subject in Petition classes before reopening.');
            $previous = $locked->status;
            $locked->update([
                'status' => Petition::STATUS_PENDING,
                'review_note' => 'Reopened for review: '.trim($input['reason']),
                'reviewed_by' => null, 'reviewed_at' => null,
            ]);
            $this->recordActivity($actor, 'petition_reopened', $locked, $previous);
            $locked->load(['student.user', 'subject:id,subject_code']);
            $locked->student->user?->notify(new EnrollmentNotice(
                'petition_reopened',
                "The Registrar reopened your petition for {$locked->subject->subject_code} for another review. Open Enrollment → Petitions for details.",
                $locked->id,
            ));

            return $locked;
        });

        return response()->json(['success' => true, 'data' => $result]);
    }

    /** Pending count for the staff menu badge. */
    public function summary(Request $request): JsonResponse
    {
        EnrollmentAccess::require($request->user(), true);

        return response()->json(['success' => true, 'data' => [
            'pending' => Petition::where('status', Petition::STATUS_PENDING)->count(),
        ]]);
    }

    /** The staff queue as PDF, Excel or CSV, with the same filters, plus each petition's activity. */
    public function export(Request $request, HistoryExporter $exporter): Response
    {
        $actor = EnrollmentAccess::require($request->user(), true);
        $format = $request->validate(['format' => ['required', Rule::in(HistoryExporter::FORMATS)]])['format'];
        $input = $this->staffFilters($request);
        $filtered = $this->filteredQueue($input)
            ->when($input['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status));
        $direction = ($input['sort'] ?? 'oldest') === 'newest' ? 'desc' : 'asc';
        $date = fn ($value): string => HistoryExporter::localTime($value);
        $statusLabel = fn (?string $status): string => $status === Petition::STATUS_PENDING ? 'Waiting for review' : ucfirst((string) $status);
        $typeLabel = fn (?string $type): string => $type === Petition::TYPE_RETAKE ? 'Retake' : 'Open subject';
        $code = fn (int $id): string => sprintf('PET-%06d', $id);
        $period = isset($input['period_id']) ? EnrollmentPeriod::with(['academicYear', 'semester'])->find($input['period_id']) : null;
        $course = isset($input['course_id']) ? Course::find($input['course_id']) : null;

        $petitions = (clone $filtered)
            ->with([
                'student.userProfile:id,first_name,last_name', 'student.course:id,course_code',
                'subject:id,subject_code,subject_name', 'period.academicYear:id,school_year', 'period.semester:id,semester_name',
                'reviewer:id,username', 'reviewer.profile:id,user_id,first_name,last_name',
            ])
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [Petition::STATUS_PENDING])
            ->orderBy('submitted_at', $direction)->orderBy('id', $direction)
            ->lazy(1000)
            ->map(fn (Petition $petition): array => [
                $code($petition->id), $petition->student?->student_number, $this->personName($petition->student?->userProfile),
                $petition->student?->course?->course_code, $petition->subject?->subject_code, $petition->subject?->subject_name,
                $typeLabel($petition->petition_type), $this->termLabel($petition->period), $statusLabel($petition->status),
                $date($petition->submitted_at ?? $petition->created_at), (int) $petition->resubmissions,
                $date($petition->reviewed_at), $petition->reviewer ? ($this->personName($petition->reviewer->profile) ?: $petition->reviewer->username) : '',
                $petition->reason, $petition->review_note,
            ]);

        $events = EnrollmentWorkflowEvent::query()
            ->where('subject_type', 'petition')->whereIn('subject_id', (clone $filtered)->select('id'))
            ->with('actor:id,username', 'actor.profile:id,user_id,first_name,last_name')
            ->orderBy('subject_id')->orderBy('created_at')->orderBy('id')
            ->lazy(2000)
            ->map(fn (EnrollmentWorkflowEvent $event): array => [
                $code((int) $event->subject_id), $date($event->created_at),
                self::ACTIVITY_LABELS[$event->action] ?? $event->action,
                $event->actor ? ($this->personName($event->actor->profile) ?: $event->actor->username) : '',
                $event->actor_role,
                isset($event->metadata['previous_status']) ? $statusLabel($event->metadata['previous_status']) : '',
                $statusLabel($event->metadata['status'] ?? null),
            ]);

        return $exporter->download($format, 'Subject Petitions', 'subject-petitions', array_filter([
            'Status' => isset($input['status']) && $input['status'] !== '' ? $statusLabel($input['status']) : 'All statuses',
            'Request type' => isset($input['petition_type']) ? $typeLabel($input['petition_type']) : null,
            'Program' => $course?->course_code,
            'Academic term' => $period ? $this->termLabel($period) : null,
            'Search' => $this->cleanText($input['search'] ?? null),
            'Order' => $direction === 'desc' ? 'Newest first' : 'Oldest first',
        ]), [
            [
                'title' => 'Petitions',
                'headers' => ['Petition', 'Student Number', 'Student Name', 'Program', 'Subject Code', 'Subject', 'Type', 'Term', 'Status', 'Submitted', 'Times Sent Again', 'Reviewed', 'Reviewed By', 'Student Reason', 'Registrar Note'],
                'rows' => $petitions,
            ],
            [
                'title' => 'Petition Activity',
                'headers' => ['Petition', 'When', 'Action', 'By', 'Role', 'From', 'To'],
                'rows' => $events,
            ],
        ], $actor->id);
    }

    private function student(Request $request): Student
    {
        $actor = EnrollmentAccess::require($request->user());
        abort_unless($actor->role?->role_name === Role::STUDENT, 403);

        return Student::where('user_id', $actor->id)->firstOrFail();
    }

    /** The latest enabled enrollment period whose window is open now. */
    private function openPeriod(): ?EnrollmentPeriod
    {
        return EnrollmentPeriod::with(['academicYear:id,school_year,start_date', 'semester:id,semester_name,semester_order'])
            ->where('enabled', true)->where('opens_at', '<=', now())->where('closes_at', '>', now())
            ->latest('id')->first();
    }

    private function studentWorkspace(Student $student, ?EnrollmentPeriod $period, $subjects, $retakeSubjects, $backSubjects, $petitions): JsonResponse
    {
        $student->loadMissing(['course:id,course_code,course_name', 'curriculum:id,curriculum_code']);
        $period?->loadMissing(['academicYear:id,school_year', 'semester:id,semester_name']);

        return response()->json(['success' => true, 'data' => [
            'student' => [
                'student_number' => $student->student_number,
                'program' => $student->course?->course_name,
                'program_code' => $student->course?->course_code,
                'curriculum' => $student->curriculum?->curriculum_code,
            ],
            'period' => $period,
            'subjects' => $subjects,
            'retake_subjects' => $retakeSubjects,
            'back_subjects' => $backSubjects,
            'petitions' => $petitions,
        ]]);
    }

    /**
     * The Student's own class for each subject in this term's load: section, professor and the
     * published meetings only (an unpublished draft is never shown to Students).
     *
     * @return array<int, array<string, mixed>>
     */
    private function currentClasses(Student $student, EnrollmentPeriod $period): array
    {
        $enrollment = EnrollmentRecord::where('student_id', $student->id)
            ->where('academic_year_id', $period->academic_year_id)->where('semester_id', $period->semester_id)
            ->whereIn('status', ['enrolled', 'completed'])->with('section:id,section_name')->first();
        if (! $enrollment) {
            return [];
        }
        $rows = EnrollmentSubject::with(['teachingAssignment.section:id,section_name'])
            ->where('enrollment_id', $enrollment->id)->where('subject_status', '!=', 'dropped')->get();
        $classes = [];
        foreach ($rows as $row) {
            $published = $this->publication->present($row->teachingAssignment);
            $profile = $published['professor']['user']['profile'] ?? null;
            $classes[(int) $row->subject_id] = [
                'enrollment_id' => $enrollment->id,
                'section' => $row->teachingAssignment?->section?->section_name ?? $enrollment->section?->section_name,
                'professor' => $profile ? trim(($profile['first_name'] ?? '').' '.($profile['last_name'] ?? '')) : null,
                'meetings' => collect($published['meetings'] ?? [])->map(fn (array $meeting): array => [
                    'day' => $meeting['day'], 'start_time' => substr((string) $meeting['start_time'], 0, 5),
                    'end_time' => substr((string) $meeting['end_time'], 0, 5), 'room' => $meeting['room'],
                ])->values()->all(),
            ];
        }

        return $classes;
    }

    /**
     * Where and when each back subject was failed, from the official evidence the eligibility check used.
     *
     * @return array<int, array<string, mixed>>
     */
    private function failedResults($backSubjects): array
    {
        $bySource = $backSubjects->groupBy(fn (Subject $subject) => $subject->failure_evidence['source'] ?? '');
        $results = [];
        $official = EnrollmentSubject::with(['enrollment.academicYear:id,school_year', 'enrollment.semester:id,semester_name'])
            ->whereIn('id', ($bySource[Petition::SOURCE_ENROLLMENT_RESULT] ?? collect())->map(fn (Subject $subject) => $subject->failure_evidence['id']))
            ->get();
        foreach ($official as $row) {
            $results[(int) $row->subject_id] = [
                'term' => trim(($row->enrollment?->academicYear?->school_year ?? '').' · '.($row->enrollment?->semester?->semester_name ?? ''), ' ·'),
                'grade' => $row->final_grade !== null ? number_format((float) $row->final_grade, 2) : null,
                'source' => Petition::SOURCE_ENROLLMENT_RESULT,
            ];
        }
        $history = HistoricalGradeRecord::with(['academicYear:id,school_year', 'semester:id,semester_name'])
            ->whereIn('id', ($bySource[Petition::SOURCE_VERIFIED_HISTORICAL] ?? collect())->map(fn (Subject $subject) => $subject->failure_evidence['id']))
            ->get();
        foreach ($history as $row) {
            $results[(int) $row->subject_id] = [
                'term' => trim(($row->academicYear?->school_year ?? '').' · '.($row->semester?->semester_name ?? ''), ' ·'),
                'grade' => $row->final_grade,
                'source' => Petition::SOURCE_VERIFIED_HISTORICAL,
            ];
        }

        return $results;
    }

    /** Petitions matching every staff filter except status. Each search word must match a student or subject field. */
    private function filteredQueue(array $input): Builder
    {
        $query = Petition::query()
            ->when($input['petition_type'] ?? null, fn (Builder $query, string $type) => $query->where('petition_type', $type))
            ->when($input['period_id'] ?? null, fn (Builder $query, $periodId) => $query->where('enrollment_period_id', $periodId))
            ->when($input['course_id'] ?? null, fn (Builder $query, $courseId) => $query->whereHas('student', fn ($student) => $student->where('course_id', $courseId)));

        foreach (preg_split('/\s+/', trim($input['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = "%{$word}%";
            $query->where(fn (Builder $match) => $match
                ->whereHas('student', fn ($student) => $student->where('student_number', 'like', $like))
                ->orWhereHas('student.userProfile', fn ($profile) => $profile->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like))
                ->orWhereHas('student.course', fn ($course) => $course->where('course_code', 'like', $like))
                ->orWhereHas('subject', fn ($subject) => $subject->where('subject_code', 'like', $like)->orWhere('subject_name', 'like', $like)));
        }

        return $query;
    }

    /** Terms and programs that actually have petitions, for the staff filter menus. */
    private function filterOptions(): array
    {
        return [
            'periods' => EnrollmentPeriod::with(['academicYear:id,school_year', 'semester:id,semester_name'])
                ->whereIn('id', Petition::query()->select('enrollment_period_id'))
                ->orderByDesc('id')->get(['id', 'academic_year_id', 'semester_id']),
            'courses' => Course::whereIn('id', Student::query()->whereIn('id', Petition::query()->select('student_id'))->select('course_id'))
                ->orderBy('course_code')->get(['id', 'course_code', 'course_name']),
        ];
    }

    private function cleanText(?string $value): ?string
    {
        return trim($value ?? '') ?: null;
    }

    private function staffFilters(Request $request): array
    {
        return $request->validate([
            'status' => ['nullable', Rule::in(Petition::STATUSES)],
            'petition_type' => ['nullable', Rule::in(Petition::TYPES)],
            'search' => ['nullable', 'string', 'max:100'],
            'course_id' => ['nullable', 'integer', Rule::exists('courses', 'id')],
            'period_id' => ['nullable', 'integer', Rule::exists('enrollment_periods', 'id')],
            'sort' => ['nullable', Rule::in(['oldest', 'newest'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::STAFF_PAGE_SIZE],
        ]);
    }

    /** Writes one petition step to the enrollment audit log; must run inside the caller's transaction. */
    private function recordActivity(User $actor, string $action, Petition $petition, ?string $previous = null): void
    {
        $actor->loadMissing('role');
        $this->audit->record($actor, $action, 'petition', $petition->id, array_filter([
            'status' => $petition->status,
            'previous_status' => $previous,
            'petition_type' => $petition->petition_type,
            'subject_id' => (int) $petition->subject_id,
        ], fn ($value) => $value !== null));
    }

    /**
     * Audit history for a page of petitions, oldest first, with who acted.
     *
     * @return array<int, list<array<string, mixed>>>
     */
    private function activity(Collection $petitionIds): array
    {
        if ($petitionIds->isEmpty()) {
            return [];
        }

        return EnrollmentWorkflowEvent::query()
            ->where('subject_type', 'petition')->whereIn('subject_id', $petitionIds)
            ->with('actor:id,username', 'actor.profile:id,user_id,first_name,last_name')
            ->orderBy('created_at')->orderBy('id')->get()
            ->groupBy('subject_id')
            ->map(fn (Collection $events) => $events->map(fn (EnrollmentWorkflowEvent $event): array => [
                'action' => str_replace('enrollment.', '', $event->action),
                'label' => self::ACTIVITY_LABELS[$event->action] ?? $event->action,
                'actor' => $event->actor ? ($this->personName($event->actor->profile) ?: $event->actor->username) : null,
                'actor_role' => $event->actor_role,
                'at' => $event->created_at?->toIso8601String(),
            ])->values()->all())
            ->all();
    }

    /**
     * Petitions whose student is in a class (enrolled or completed) through a petition add.
     *
     * @return Collection<int, array{section: ?string, subject_status: string}>
     */
    private function addedClasses(iterable $petitionIds): Collection
    {
        $ids = collect($petitionIds)->filter()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        return DB::table('enrollment_subject_amendments as amendment')
            ->join('enrollment_subjects as es', 'es.id', '=', 'amendment.enrollment_subject_id')
            ->leftJoin('section_subjects as ss', 'ss.id', '=', 'es.section_subject_id')
            ->leftJoin('sections as section', 'section.id', '=', 'ss.section_id')
            ->where('amendment.action', 'add')->whereIn('amendment.petition_id', $ids)
            ->whereIn('es.subject_status', ['enrolled', 'completed'])
            ->get(['amendment.petition_id', 'section.section_name', 'es.subject_status'])
            ->keyBy('petition_id')
            ->map(fn ($row): array => ['section' => $row->section_name, 'subject_status' => $row->subject_status]);
    }

    private function personName($profile): string
    {
        return trim(($profile?->first_name ?? '').' '.($profile?->last_name ?? ''));
    }

    private function termLabel(?EnrollmentPeriod $period): string
    {
        return trim(($period?->academicYear?->school_year ?? '').' · '.($period?->semester?->semester_name ?? ''), ' ·');
    }
}
