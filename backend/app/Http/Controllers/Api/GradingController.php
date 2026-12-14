<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\GradeAssessment;
use App\Models\GradeAuditEvent;
use App\Models\GradeLateSubmissionExtension;
use App\Models\GradePeriodSchedule;
use App\Models\GradeReleaseSchedule;
use App\Models\GradeSheet;
use App\Models\Professor;
use App\Models\Section;
use App\Models\SectionSubject;
use App\Models\Semester;
use App\Models\Subject;
use App\Services\Grading\GradingService;
use App\Services\Grading\GradingWorkflowService;
use App\Services\Grading\ProfessorGradesheetImportService;
use App\Services\Grading\ProfessorGradesheetPdfService;
use App\Services\Grading\ProfessorGradesheetWorkbookService;
use App\Support\ClientPlatform;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class GradingController extends Controller
{
    public function __construct(
        private GradingService $grading,
        private GradingWorkflowService $workflow,
        private ProfessorGradesheetWorkbookService $workbooks,
        private ProfessorGradesheetImportService $workbookImports,
    ) {}

    private function ok(mixed $data, int $status = 200)
    {
        return response()->json(['success' => true, 'data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }

    public function finalWeightConfiguration()
    {
        return $this->ok(DB::table('grade_final_weight_configurations')->where('id', 1)->first());
    }

    public function updateFinalWeightConfiguration(Request $request)
    {
        $input = $request->validate([
            'midterm_weight' => 'required|numeric|decimal:0,2|min:0|max:100',
            'finals_weight' => 'required|numeric|decimal:0,2|min:0|max:100',
            'version' => 'required|integer|min:1',
        ]);
        abort_unless(abs((float) $input['midterm_weight'] + (float) $input['finals_weight'] - 100) < 0.001, 422,
            'Midterm and Finals weights must total 100%.');

        $configuration = DB::transaction(function () use ($request, $input) {
            $current = DB::table('grade_final_weight_configurations')->where('id', 1)->lockForUpdate()->first();
            abort_unless($current && $current->version === (int) $input['version'], 409,
                'Final grade weights changed. Reload before saving.');
            $old = ['midterm_weight' => $current->midterm_weight, 'finals_weight' => $current->finals_weight];
            DB::table('grade_final_weight_configurations')->where('id', 1)->update([
                'midterm_weight' => $input['midterm_weight'],
                'finals_weight' => $input['finals_weight'],
                'version' => $current->version + 1,
                'updated_at' => now(),
            ]);
            DB::table('grade_sheets')->whereIn('status', ['draft', 'returned'])
                ->where(function ($query) use ($input) {
                    $query->where('midterm_weight', '!=', $input['midterm_weight'])
                        ->orWhere('finals_weight', '!=', $input['finals_weight']);
                })->update([
                    'midterm_weight' => $input['midterm_weight'],
                    'finals_weight' => $input['finals_weight'],
                    'version' => DB::raw('version + 1'),
                    'updated_at' => now(),
                ]);
            $this->grading->audit($request->user(), 'grade_final_weights.configured', null, null, [
                'old' => $old,
                'new' => ['midterm_weight' => $input['midterm_weight'], 'finals_weight' => $input['finals_weight']],
                'version' => $current->version + 1,
            ]);

            return DB::table('grade_final_weight_configurations')->where('id', 1)->first();
        });

        return $this->ok($configuration);
    }

    public function periods(Request $request)
    {
        $input = $request->validate(['academic_year_id' => 'nullable|integer', 'semester_id' => 'nullable|integer', 'status' => ['nullable', Rule::in(['active', 'archived'])]]);
        $query = GradePeriodSchedule::with(['academicYear', 'semester']);
        foreach ($input as $key => $value) {
            if ($value !== null && $value !== '') {
                $query->where($key, $value);
            }
        }
        $items = $query->latest('id')->paginate(25);
        $items->getCollection()->transform(fn ($row) => $this->grading->scheduleData($row));

        return $this->ok(['periods' => $items, 'academic_years' => AcademicYear::orderByDesc('start_date')->limit(50)->get(), 'semesters' => Semester::orderBy('semester_order')->get(), 'courses' => Course::with('department:id,department_code')->orderBy('course_code')->limit(300)->get(['id', 'course_code', 'course_name', 'department_id']), 'sections' => Section::orderByDesc('id')->limit(500)->get(['id', 'section_name', 'year_level', 'course_id', 'academic_year_id', 'semester_id']), 'subjects' => Subject::orderBy('subject_code')->limit(500)->get(['id', 'subject_code', 'subject_name']), 'professors' => Professor::with('user.profile')->where('status', 'active')->limit(300)->get()]);
    }

    public function storePeriod(Request $request)
    {
        $input = $this->periodInput($request);
        $period = DB::transaction(function () use ($request, $input) {
            $period = GradePeriodSchedule::create($input + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
            $this->grading->audit($request->user(), 'grading_period.created', null, $period, ['new' => $period->only(array_keys($input))]);

            return $period;
        });

        return $this->ok($this->grading->scheduleData($period->load(['academicYear', 'semester'])), 201);
    }

    public function updatePeriod(Request $request, GradePeriodSchedule $gradePeriodSchedule)
    {
        $input = $this->periodInput($request, true);
        $period = DB::transaction(function () use ($request, $input, $gradePeriodSchedule) {
            $period = GradePeriodSchedule::lockForUpdate()->findOrFail($gradePeriodSchedule->id);
            abort_unless($period->version === (int) $input['version'], 409, 'This grade period changed. Reload before continuing.');
            $old = $period->only(['academic_year_id', 'semester_id', 'midterm_opens_at', 'midterm_deadline', 'finals_opens_at', 'finals_deadline', 'status']);
            $termChanged = (int) $period->academic_year_id !== (int) $input['academic_year_id']
                || (int) $period->semester_id !== (int) $input['semester_id'];
            abort_if($termChanged && $this->termHasGradingActivity($period), 409, 'The academic term cannot be changed because grading activity already exists. Edit the schedule dates instead.');

            // The Midterm deadline now always follows the Finals deadline, so it is not compared on its own.
            $datesChanged = collect(['midterm_opens_at', 'finals_opens_at', 'finals_deadline'])
                ->contains(fn ($field) => ! $period->{$field}->equalTo($input[$field]));
            abort_if($datesChanged && $this->termHasLockedGradingHistory($period), 409, 'Grade period dates cannot be changed because submitted, approved, or published grading history already exists.');

            unset($input['version']);
            $period->fill($input + ['updated_by' => $request->user()->id]);
            $period->version++;
            $period->save();
            $this->grading->audit($request->user(), 'grading_period.updated', null, $period, ['old' => $old, 'new' => $period->only(array_keys($old))]);

            return $period;
        });

        return $this->ok($this->grading->scheduleData($period->load(['academicYear', 'semester'])));
    }

    public function destroyPeriod(Request $request, GradePeriodSchedule $gradePeriodSchedule)
    {
        $input = $request->validate(['version' => 'required|integer|min:1', 'confirmed' => 'required|accepted']);
        DB::transaction(function () use ($request, $input, $gradePeriodSchedule) {
            $period = GradePeriodSchedule::lockForUpdate()->findOrFail($gradePeriodSchedule->id);
            abort_unless($period->version === (int) $input['version'], 409, 'This grade period changed. Reload before continuing.');
            abort_if($this->termHasGradingActivity($period), 409, 'This grade period cannot be deleted because grading activity already exists. Edit the schedule instead.');

            $snapshot = $period->only(['id', 'academic_year_id', 'semester_id', 'midterm_opens_at', 'midterm_deadline', 'finals_opens_at', 'finals_deadline', 'status', 'version']);
            $this->grading->audit($request->user(), 'grading_period.deleted', null, $period, ['deleted' => $snapshot]);
            $period->delete();
        });

        return $this->ok(null);
    }

    public function archivePeriod(Request $request, GradePeriodSchedule $gradePeriodSchedule)
    {
        $input = $request->validate(['version' => 'required|integer|min:1']);
        $period = DB::transaction(function () use ($request, $input, $gradePeriodSchedule) {
            $period = GradePeriodSchedule::lockForUpdate()->findOrFail($gradePeriodSchedule->id);
            abort_unless($period->version === (int) $input['version'], 409, 'This grade period changed. Reload before continuing.');
            $period->update(['status' => 'archived', 'updated_by' => $request->user()->id, 'version' => $period->version + 1]);
            $this->grading->audit($request->user(), 'grading_period.archived', null, $period);

            return $period;
        });

        return $this->ok($this->grading->scheduleData($period));
    }

    public function lateExtensions(GradePeriodSchedule $gradePeriodSchedule)
    {
        return $this->ok($this->grading->periodLateExtensions($gradePeriodSchedule));
    }

    public function storeLateExtension(Request $request, GradePeriodSchedule $gradePeriodSchedule, GradeSheet $gradeSheet)
    {
        $input = $request->validate(
            ['reason' => 'required|string|min:5|max:1000', 'expires_at' => 'required|date|after:now'],
            [
                'reason.required' => 'Explain why late-submission access is being granted.',
                'reason.min' => 'The reason must contain at least 5 characters.',
                'expires_at.required' => 'Select when late-submission access expires.',
                'expires_at.after' => 'The expiration must be in the future.',
            ],
        );
        $extension = $this->grading->grantLateExtension($request->user(), $gradePeriodSchedule, $gradeSheet, $input);

        return $this->ok($this->grading->lateExtensionData($extension), 201);
    }

    public function revokeLateExtension(Request $request, GradeLateSubmissionExtension $gradeLateSubmissionExtension)
    {
        $input = $request->validate(['version' => 'required|integer|min:1']);
        $extension = $this->grading->revokeLateExtension($request->user(), $gradeLateSubmissionExtension, (int) $input['version']);

        return $this->ok($this->grading->lateExtensionData($extension));
    }

    /**
     * The Professor's submission history for the Grade Submission page: every grade sheet whose Midterm or
     * Final grades were sent to the Registrar at least once, newest first, with each step's date and status.
     * Read-only; submitting happens on Grade Entry.
     */
    public function submissions(Request $request)
    {
        $professor = $this->grading->professor($request->user());
        $date = fn ($value) => $value?->toIso8601String();
        $sheets = GradeSheet::query()
            ->where('professor_id', $professor->id)
            ->where(fn ($query) => $query->whereNotNull('submitted_at')->orWhereNotNull('midterm_submitted_at'))
            ->with(['sectionSubject.subject', 'sectionSubject.section.course.department', 'sectionSubject.section.academicYear', 'sectionSubject.section.semester'])
            ->get()
            ->map(function (GradeSheet $sheet) use ($date) {
                $section = $sheet->sectionSubject?->section;
                $latest = collect([$sheet->submitted_at, $sheet->midterm_submitted_at, $sheet->reviewed_at, $sheet->returned_at, $sheet->midterm_reviewed_at, $sheet->published_at, $sheet->midterm_published_at])->filter()->max();

                return [
                    'id' => $sheet->id,
                    'class_id' => $sheet->section_subject_id,
                    'subject_code' => $sheet->sectionSubject?->subject?->subject_code,
                    'subject_name' => $sheet->sectionSubject?->subject?->subject_name,
                    'section' => $section?->section_name,
                    'year_level' => $section?->year_level,
                    'program' => $section?->course?->course_code ?? $section?->course?->course_name,
                    'institute' => $section?->course?->department?->department_name,
                    'academic_year' => $section?->academicYear?->school_year,
                    'semester' => $section?->semester?->semester_name,
                    'midterm' => [
                        'status' => $sheet->midterm_status,
                        'submitted_at' => $date($sheet->midterm_submitted_at),
                        'reviewed_at' => $date($sheet->midterm_reviewed_at),
                        'published_at' => $date($sheet->midterm_published_at),
                        'return_reason' => $sheet->midterm_status === 'returned' ? $sheet->midterm_return_reason : null,
                    ],
                    'final' => [
                        'status' => $sheet->status,
                        'submitted_at' => $date($sheet->submitted_at),
                        'reviewed_at' => $date($sheet->reviewed_at),
                        'returned_at' => $date($sheet->returned_at),
                        'published_at' => $date($sheet->published_at),
                        'return_reason' => $sheet->status === 'returned' ? $sheet->return_reason : null,
                    ],
                    'updated_at' => $date($latest),
                ];
            })
            ->sortByDesc('updated_at')
            ->values();

        return $this->ok($sheets);
    }

    public function classes(Request $request)
    {
        $input = $request->validate(['search' => 'nullable|string|max:100', 'academic_year_id' => 'nullable|integer', 'semester_id' => 'nullable|integer']);

        return $this->ok($this->grading->classes($request->user(), $input));
    }

    public function workspace(Request $request, SectionSubject $sectionSubject)
    {
        return $this->ok($this->grading->openWorkspace($request->user(), $sectionSubject));
    }

    public function storeAssessment(Request $request, GradeSheet $gradeSheet)
    {
        return $this->ok($this->grading->saveAssessment($request->user(), $gradeSheet, $request->validate($this->assessmentRules())), 201);
    }

    public function storeAssessmentsBulk(Request $request, GradeSheet $gradeSheet)
    {
        $input = $request->validate([
            'period' => ['required', Rule::in(['midterm', 'finals'])],
            'assessments' => ['required', 'array', 'min:1', 'max:100'],
            'assessments.*.label' => ['required', 'string', 'max:80'],
            'assessments.*.category' => ['required', 'string', 'max:30', 'regex:/^[\pL\pN][\pL\pN\s&\/-]*$/u'],
            'assessments.*.max_score' => ['required', 'numeric', 'gt:0', 'max:999999.99'],
            'assessments.*.display_order' => ['required', 'integer', 'min:1', 'max:65535'],
        ]);

        return $this->ok($this->grading->saveAssessmentsBulk($request->user(), $gradeSheet, $input), 201);
    }

    public function updateAssessment(Request $request, GradeSheet $gradeSheet, GradeAssessment $gradeAssessment)
    {
        abort_unless($gradeAssessment->grade_sheet_id === $gradeSheet->id, 404);

        return $this->ok($this->grading->saveAssessment($request->user(), $gradeSheet, $request->validate($this->assessmentRules(true)), $gradeAssessment));
    }

    public function assessmentStatus(Request $request, GradeSheet $gradeSheet, GradeAssessment $gradeAssessment)
    {
        abort_unless($gradeAssessment->grade_sheet_id === $gradeSheet->id, 404);
        $input = $request->validate(['version' => 'required|integer|min:1', 'status' => ['required', Rule::in(['active', 'archived'])]]);

        return $this->ok($this->grading->assessmentStatus($request->user(), $gradeSheet, $gradeAssessment, $input));
    }

    public function scores(Request $request, GradeSheet $gradeSheet)
    {
        $input = $request->validate(['assessment_id' => 'required|integer|exists:grade_assessments,id', 'scores' => 'required|array|min:1|max:500', 'scores.*.enrollment_subject_id' => 'required|integer|distinct', 'scores.*.score' => 'present|nullable|numeric|min:0', 'scores.*.version' => 'nullable|integer|min:1']);

        return $this->ok($this->grading->saveScores($request->user(), $gradeSheet, $input));
    }

    public function scoreHistory(Request $request, GradeSheet $gradeSheet)
    {
        return $this->ok($this->grading->scoreSaveHistory($request->user(), $gradeSheet));
    }

    public function restoreScores(Request $request, GradeSheet $gradeSheet, GradeAuditEvent $save)
    {
        $input = $request->validate(['revision' => 'required|integer|min:0']);
        $this->grading->restoreScoreSave($request->user(), $gradeSheet, $save, (int) $input['revision']);

        return $this->ok($this->grading->scoreSaveHistory($request->user(), $gradeSheet));
    }

    public function exportWorkbook(Request $request, GradeSheet $gradeSheet)
    {
        abort_unless($request->header(ClientPlatform::HEADER) === ClientPlatform::WEB, 403, 'Professor Excel gradesheets are available on the Website only.');
        $input = $request->validate(['period' => ['required', Rule::in(['midterm', 'finals'])]]);
        $export = $this->workbooks->export($request->user(), $gradeSheet, $input['period']);

        return response()->streamDownload(function () use ($export): void {
            $writer = new Xlsx($export['workbook']);
            $writer->save('php://output');
            $export['workbook']->disconnectWorksheets();
        }, $export['filename'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The class gradesheet as a PDF with the Grade Entry header, named PROFESSORNAME_COURSE_YEARSECTION.pdf. */
    public function exportPdf(Request $request, GradeSheet $gradeSheet, ProfessorGradesheetPdfService $pdfs)
    {
        $input = $request->validate(['period' => ['required', Rule::in(ProfessorGradesheetPdfService::PERIODS)]]);
        $export = $pdfs->export($request->user(), $gradeSheet, $input['period']);

        return response()->streamDownload(function () use ($export): void {
            echo $export['content'];
        }, $export['filename'], [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Several of the Professor's classes in one PDF: every class, or one institute's (label ALL or the institute code). */
    public function exportPdfBundle(Request $request, ProfessorGradesheetPdfService $pdfs)
    {
        $input = $request->validate([
            'period' => ['required', Rule::in(ProfessorGradesheetPdfService::PERIODS)],
            'sheets' => ['required', 'array', 'min:1', 'max:'.ProfessorGradesheetPdfService::BUNDLE_LIMIT],
            'sheets.*' => ['integer', 'min:1'],
            'label' => ['required', 'string', 'regex:/^[A-Za-z][A-Za-z0-9]{1,11}$/'],
        ], [
            'sheets.max' => 'Download at most '.ProfessorGradesheetPdfService::BUNDLE_LIMIT.' classes at a time.',
        ]);
        $label = strtoupper($input['label']) === 'ALL' ? 'All classes' : strtoupper($input['label']);
        $export = $pdfs->exportBundle($request->user(), $input['sheets'], $input['period'], $label);

        return response()->streamDownload(function () use ($export): void {
            echo $export['content'];
        }, $export['filename'], [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function previewWorkbook(Request $request, GradeSheet $gradeSheet)
    {
        abort_unless($request->header(ClientPlatform::HEADER) === ClientPlatform::WEB, 403, 'Professor Excel gradesheets are available on the Website only.');
        $input = $request->validate([
            'period' => ['required', Rule::in(['midterm', 'finals'])],
            'file' => ['required', 'file', 'mimes:xlsx', 'max:5120'],
        ]);

        return $this->ok($this->workbooks->preview($request->user(), $gradeSheet, $input['period'], $input['file']));
    }

    public function applyWorkbook(Request $request, GradeSheet $gradeSheet)
    {
        abort_unless($request->header(ClientPlatform::HEADER) === ClientPlatform::WEB, 403, 'Professor Excel gradesheets are available on the Website only.');
        $input = $request->validate([
            'period' => ['required', Rule::in(['midterm', 'finals'])],
            'proposal_token' => ['required', 'string', 'max:200'],
            'confirmed' => ['required', 'accepted'],
        ]);

        return $this->ok($this->workbookImports->apply($request->user(), $gradeSheet, $input['period'], $input['proposal_token']));
    }

    public function weights(Request $request, GradeSheet $gradeSheet, string $period)
    {
        abort_unless(in_array($period, ['midterm', 'finals'], true), 404);
        $input = $request->validate(['weights' => 'required|array|min:4|max:20', 'weights.*.category' => ['required', 'distinct', 'string', 'max:30'], 'weights.*.weight_percentage' => 'required|numeric|min:0|max:100', 'weights.*.version' => 'required|integer|min:1']);

        return $this->ok($this->grading->updateWeights($request->user(), $gradeSheet, $period, $input['weights']));
    }

    public function archiveCategory(Request $request, GradeSheet $gradeSheet)
    {
        $input = $request->validate([
            'period' => ['required', Rule::in(['midterm', 'finals'])],
            'category' => ['required', 'string', 'max:30'],
            'password' => ['required', 'string'],
        ]);

        return $this->ok($this->grading->archiveCategory($request->user(), $gradeSheet, $input));
    }

    public function restoreCategory(Request $request, GradeSheet $gradeSheet)
    {
        $input = $request->validate([
            'period' => ['required', Rule::in(['midterm', 'finals'])],
            'category' => ['required', 'string', 'max:30'],
        ]);

        return $this->ok($this->grading->restoreCategory($request->user(), $gradeSheet, $input));
    }

    public function readiness(Request $request, GradeSheet $gradeSheet)
    {
        return $this->ok($this->workflow->readiness($request->user(), $gradeSheet));
    }

    public function zeroPolicy(Request $request, GradeSheet $gradeSheet)
    {
        $input = $request->validate(['zero_score_policy' => ['required', Rule::in(GradingWorkflowService::ZERO_POLICIES)], 'version' => 'required|integer|min:1']);

        return $this->ok($this->workflow->updateZeroPolicy($request->user(), $gradeSheet, $input['zero_score_policy'], (int) $input['version']));
    }

    public function submit(Request $request, GradeSheet $gradeSheet)
    {
        $input = $request->validate(['version' => 'required|integer|min:1']);

        return $this->ok($this->workflow->submit($request->user(), $gradeSheet, (int) $input['version']));
    }

    public function reviews(Request $request)
    {
        $input = $request->validate(['search' => 'nullable|string|max:100', 'status' => ['nullable', Rule::in(['submitted', 'approved', 'published'])], 'academic_year_id' => 'nullable|integer', 'semester_id' => 'nullable|integer', 'course_id' => 'nullable|integer', 'year_level' => 'nullable|integer|min:1|max:20', 'section_id' => 'nullable|integer', 'subject_id' => 'nullable|integer', 'professor_id' => 'nullable|integer']);

        return $this->ok($this->workflow->reviewList($input));
    }

    public function reviewDetail(GradeSheet $gradeSheet)
    {
        return $this->ok($this->workflow->reviewDetail($gradeSheet));
    }

    public function review(Request $request, GradeSheet $gradeSheet, string $action)
    {
        abort_unless(in_array($action, ['approve', 'return'], true), 404);
        $input = $request->validate(['version' => 'required|integer|min:1', 'reason' => $action === 'return' ? 'required|string|min:3|max:2000' : 'nullable|string|max:2000']);

        return $this->ok($this->workflow->review($request->user(), $gradeSheet, $action, (int) $input['version'], $input['reason'] ?? null));
    }

    public function releases()
    {
        return $this->ok($this->workflow->releaseList());
    }

    public function storeRelease(Request $request)
    {
        $input = $request->validate(['academic_year_id' => 'required|integer|exists:academic_years,id', 'semester_id' => 'required|integer|exists:semesters,id', 'release_at' => 'required|date', 'grade_sheet_ids' => 'required|array|min:1|max:200', 'grade_sheet_ids.*' => 'required|integer|distinct|exists:grade_sheets,id']);

        return $this->ok($this->workflow->createRelease($request->user(), $input), 201);
    }

    public function updateRelease(Request $request, GradeReleaseSchedule $gradeReleaseSchedule)
    {
        $input = $request->validate(['release_at' => 'required|date', 'version' => 'required|integer|min:1']);

        return $this->ok($this->workflow->updateRelease($request->user(), $gradeReleaseSchedule, $input));
    }

    public function executeRelease(Request $request, GradeReleaseSchedule $gradeReleaseSchedule)
    {
        return $this->ok($this->workflow->executeRelease($gradeReleaseSchedule, $request->user(), true));
    }

    private function periodInput(Request $request, bool $updating = false): array
    {
        $ignore = $updating ? $request->route('gradePeriodSchedule')?->id : null;

        $input = $request->validate(
            ['academic_year_id' => ['required', 'integer', 'exists:academic_years,id', Rule::unique('grade_period_schedules')->where(fn ($q) => $q->where('semester_id', $request->input('semester_id')))->ignore($ignore)], 'semester_id' => 'required|integer|exists:semesters,id', 'midterm_opens_at' => 'required|date|before:finals_deadline', 'midterm_deadline' => 'sometimes|nullable|date', 'finals_opens_at' => 'required|date', 'finals_deadline' => 'required|date|after:finals_opens_at', 'status' => ['sometimes', Rule::in(['active', 'archived'])], 'version' => $updating ? 'required|integer|min:1' : 'sometimes|integer'],
            [
                'academic_year_id.required' => 'Select an academic year.',
                'academic_year_id.exists' => 'The selected academic year is unavailable.',
                'academic_year_id.unique' => 'A grade period schedule already exists for the selected academic term.',
                'semester_id.required' => 'Select a semester.',
                'semester_id.exists' => 'The selected semester is unavailable.',
                'midterm_opens_at.required' => 'Enter when Midterm grading opens.',
                'midterm_opens_at.before' => 'Midterm grading must open before the submission deadline.',
                'finals_opens_at.required' => 'Enter when Finals grading opens.',
                'finals_deadline.required' => 'Enter the grade submission deadline.',
                'finals_deadline.after' => 'The submission deadline must be after Finals grading opens.',
            ],
        );
        // One deadline: Midterm and Finals are submitted together, so the Midterm closes with the Finals.
        $input['midterm_deadline'] = $input['finals_deadline'];

        return $input;
    }

    private function termHasGradingActivity(GradePeriodSchedule $period): bool
    {
        return $this->termGradeSheets($period)->exists()
            || GradeReleaseSchedule::where('academic_year_id', $period->academic_year_id)
                ->where('semester_id', $period->semester_id)
                ->exists();
    }

    private function termHasLockedGradingHistory(GradePeriodSchedule $period): bool
    {
        return $this->termGradeSheets($period)
            ->whereIn('grade_sheets.status', ['submitted', 'approved', 'published'])
            ->exists();
    }

    private function termGradeSheets(GradePeriodSchedule $period)
    {
        return GradeSheet::query()->whereHas('sectionSubject.section', fn ($section) => $section
            ->where('academic_year_id', $period->academic_year_id)
            ->where('semester_id', $period->semester_id));
    }

    private function assessmentRules(bool $updating = false): array
    {
        return ['period' => ['required', Rule::in(['midterm', 'finals'])], 'label' => 'required|string|max:80', 'category' => ['required', 'string', 'max:30', 'regex:/^[\pL\pN][\pL\pN\s&\/-]*$/u'], 'create_category' => 'sometimes|boolean', 'max_score' => 'required|numeric|gt:0|max:999999.99', 'display_order' => 'required|integer|min:1|max:65535', 'version' => $updating ? 'required|integer|min:1' : 'sometimes|integer'];
    }
}
