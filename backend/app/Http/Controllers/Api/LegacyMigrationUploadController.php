<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\CommitLegacyMigrationBatch;
use App\Jobs\RecheckLegacyBatch;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\LegacyMigrationBatch;
use App\Models\LegacyMigrationUpload;
use App\Models\Semester;
use App\Services\StudentRecords\HistoricalGradeService;
use App\Services\StudentRecords\LegacyFieldRules;
use App\Services\StudentRecords\LegacyMigrationMatcher;
use App\Services\StudentRecords\LegacyUploadService;
use App\Services\StudentRecords\StudentRosterImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Registrar-run MS Access/Excel migration. Records are created only by an approved, separately started import. */
class LegacyMigrationUploadController extends Controller
{
    public function __construct(
        private readonly LegacyUploadService $uploads,
        private readonly LegacyMigrationMatcher $matcher,
    ) {}

    public function options(): JsonResponse
    {
        return $this->ok([
            'fields' => LegacyFieldRules::FIELDS,
            'value_mapped' => LegacyFieldRules::VALUE_MAPPED,
            'courses' => Course::query()->with(['curriculums' => fn ($query) => $query->orderByDesc('effective_year')])
                ->orderBy('course_code')->get(['id', 'course_code', 'course_name', 'years'])
                ->map(fn (Course $course) => [
                    'course_code' => $course->course_code,
                    'course_name' => $course->course_name,
                    'years' => $course->years,
                    'curricula' => $course->curriculums->map(fn ($curriculum) => $curriculum->only(['curriculum_code', 'status']))->values(),
                ]),
            'academic_years' => AcademicYear::query()->orderByDesc('start_date')->pluck('school_year'),
            'semesters' => Semester::query()->orderBy('semester_order')->pluck('semester_name'),
            'statuses' => ['regular', 'irregular', 'graduated', 'transferred', 'dropped', 'leave_of_absence'],
            'genders' => ['Male', 'Female', 'Prefer not to say'],
            'results' => ['Passed', 'Failed', 'Incomplete'],
        ]);
    }

    public function index(): JsonResponse
    {
        $uploads = LegacyMigrationUpload::query()->with(['batch', 'uploader.profile'])
            ->whereNotIn('state', ['discarded'])->orderByDesc('id')->limit(50)->get()
            ->map(fn (LegacyMigrationUpload $upload) => $this->summary($upload));

        return $this->ok($uploads);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'entity' => ['required', Rule::in(['students', 'grades'])],
            'file' => ['required', 'file', 'max:102400', 'mimes:csv,txt,xlsx'],
        ], ['file.max' => 'The file is larger than 100 MB. Split it into smaller files, for example one per school year.']);

        return $this->ok($this->summary($this->uploads->create($data['file'], $data['entity'], $request->user())), 201);
    }

    public function show(LegacyMigrationUpload $upload): JsonResponse
    {
        return $this->ok($this->detail($upload));
    }

    public function configure(Request $request, LegacyMigrationUpload $upload): JsonResponse
    {
        $fields = array_keys(LegacyFieldRules::FIELDS[$upload->entity]);
        $data = $request->validate([
            'mapping' => ['required', 'array'],
            'mapping.*' => ['nullable', 'integer', 'min:0'],
            'defaults' => ['nullable', 'array'],
            'defaults.*' => ['nullable', 'string', 'max:255'],
            'values' => ['nullable', 'array'],
            'values.*' => ['array', 'max:500'],
            'values.*.*' => ['nullable', 'string', 'max:255'],
            'date_order' => ['required', Rule::in(['mdy', 'dmy'])],
            'auto_curriculum' => ['boolean'],
            'skip_existing' => ['boolean'],
            'result_from_remarks' => ['boolean'],
        ]);
        $unknown = array_diff(array_keys($data['mapping'] + ($data['defaults'] ?? []) + ($data['values'] ?? [])), $fields);
        if ($unknown !== [] || array_diff(array_keys($data['values'] ?? []), LegacyFieldRules::VALUE_MAPPED) !== []) {
            throw ValidationException::withMessages(['mapping' => ['Map only the listed CDM Portal fields.']]);
        }
        $settings = [
            'mapping' => array_map(fn ($index) => $index === null ? null : (int) $index, array_intersect_key($data['mapping'], array_flip($fields)) + array_fill_keys($fields, null)),
            'defaults' => array_filter(array_map(fn ($value) => trim((string) $value), $data['defaults'] ?? []), fn ($value) => $value !== ''),
            'values' => collect($data['values'] ?? [])->map(fn ($map) => array_filter(array_map(fn ($value) => trim((string) $value), $map), fn ($value) => $value !== ''))->filter()->all(),
            'date_order' => $data['date_order'],
            'auto_curriculum' => (bool) ($data['auto_curriculum'] ?? true),
            'skip_existing' => (bool) ($data['skip_existing'] ?? true),
            'result_from_remarks' => $upload->entity === 'grades' && (bool) ($data['result_from_remarks'] ?? false),
        ];

        return $this->ok($this->detail($this->uploads->configure($upload, $settings)));
    }

    public function remap(LegacyMigrationUpload $upload): JsonResponse
    {
        return $this->ok($this->detail($this->uploads->remap($upload)));
    }

    public function destroy(LegacyMigrationUpload $upload): JsonResponse
    {
        $this->uploads->discard($upload);

        return $this->ok(['discarded' => true]);
    }

    public function recheck(LegacyMigrationBatch $batch): JsonResponse
    {
        $updated = DB::transaction(function () use ($batch): LegacyMigrationBatch {
            $locked = LegacyMigrationBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['staged', 'matched', 'preflighted'], true) || $locked->approved_by || in_array($locked->job_state, ['recheck_queued', 'rechecking'], true)) {
                throw ValidationException::withMessages(['batch' => ['Only an unapproved, idle batch can be checked again.']]);
            }
            $locked->update(['job_state' => 'recheck_queued', 'job_error' => null]);

            return $locked;
        });
        RecheckLegacyBatch::dispatch($updated->id);

        return $this->ok($this->batchReport($updated->fresh()));
    }

    public function commit(Request $request, LegacyMigrationBatch $batch): JsonResponse
    {
        $data = $request->validate(['source_sha256' => ['required', 'string', 'size:64']]);
        $updated = DB::transaction(function () use ($batch, $data): LegacyMigrationBatch {
            $locked = LegacyMigrationBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if (! hash_equals((string) $locked->source_sha256, $data['source_sha256'])) {
                throw ValidationException::withMessages(['source_sha256' => ['This is not the approved file. Reload the batch and try again.']]);
            }
            if (! in_array($locked->status, ['approved', 'importing'], true) || ! $locked->approved_by
                || in_array($locked->job_state, ['commit_queued', 'committing'], true)) {
                throw ValidationException::withMessages(['batch' => ['Only an approved batch that is not already importing can be imported.']]);
            }
            $locked->update(['job_state' => 'commit_queued', 'job_error' => null]);

            return $locked;
        });
        CommitLegacyMigrationBatch::dispatch($updated->id, $request->user()->id);

        return $this->ok($this->batchReport($updated->fresh()));
    }

    public function withdraw(Request $request, LegacyMigrationBatch $batch): JsonResponse
    {
        return $this->ok($this->batchReport($this->uploads->withdrawApproval($batch, $request->user())->fresh()));
    }

    /** Rows that need attention, with the importer's own messages, for fixing in Access. */
    public function exceptions(LegacyMigrationBatch $batch, StudentRosterImportService $roster, HistoricalGradeService $grades): StreamedResponse
    {
        $labels = [
            'missing_student_number' => 'Student number is blank',
            'duplicate_source_key' => 'The same record appears more than once in the file',
            'student_already_exists' => 'Student number already exists in CDM Portal',
            'missing_required_roster_field' => 'A required student field is blank',
            'unknown_course' => 'Program/course is not in CDM Portal',
            'unknown_curriculum' => 'Curriculum is not set up for this program',
            'duplicate_enrollment_email' => 'Email is used by more than one record in the file',
            'roster_validation_failed' => 'Student details do not pass validation',
            'missing_grade_field' => 'A required grade field is blank',
            'ambiguous_student' => 'Student number matches more than one record',
            'unknown_student' => 'Student is not in CDM Portal yet (import students first)',
            'unknown_term' => 'School year or semester is not set up in CDM Portal',
            'unknown_or_ambiguous_subject' => 'Subject code is not in the student\'s curriculum',
            'missing_official_result_or_source' => 'Result or grade reference is blank',
            'student_not_imported' => 'Student is not imported yet (import students first, then check again)',
            'grade_validation_failed' => 'Grade does not pass validation',
        ];

        return response()->streamDownload(function () use ($batch, $labels, $roster, $grades): void {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Row in uploaded file', 'Student number', 'Problem', 'Details'], ',', '"', '');
            $batch->rows()->where('status', 'needs_review')->chunkById(200, function ($rows) use ($out, $batch, $labels, $roster, $grades): void {
                foreach ($rows as $row) {
                    $payload = $row->payload;
                    $details = '';
                    if (in_array($row->reason_code, ['roster_validation_failed', 'student_already_exists', 'missing_required_roster_field'], true)) {
                        $input = [];
                        foreach (StudentRosterImportService::HEADERS as $field) {
                            $input[$field] = (string) ($payload[$field] ?? '');
                        }
                        $details = implode(' ', $roster->inspect([$input])[0]['errors']);
                    } elseif ($row->reason_code === 'grade_validation_failed') {
                        try {
                            $grades->resolve($payload);
                        } catch (ValidationException $exception) {
                            $details = implode(' ', collect($exception->errors())->flatten()->all());
                        }
                    }
                    $cells = [(int) ($payload['file_row'] ?? $row->source_row), $payload['student_number'] ?? '', $labels[$row->reason_code] ?? (string) $row->reason_code, $details];
                    fputcsv($out, array_map(fn ($value) => is_string($value) && preg_match('/^[=+\-@]/', $value) ? "'".$value : $value, $cells), ',', '"', '');
                }
            });
            fclose($out);
        }, "migration-batch-{$batch->id}-rows-to-fix.csv", ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function summary(LegacyMigrationUpload $upload): array
    {
        $profile = $upload->uploader?->profile;

        return [
            'id' => $upload->uuid,
            'entity' => $upload->entity,
            'original_name' => $upload->original_name,
            'original_sha256' => $upload->original_sha256,
            'state' => $upload->state,
            'error' => $upload->error,
            'row_count' => $upload->row_count,
            'skipped_count' => $upload->skipped_count,
            'uploaded_by' => trim(($profile?->first_name ?? '').' '.($profile?->last_name ?? '')) ?: $upload->uploader?->username,
            'created_at' => $upload->created_at?->toIso8601String(),
            'batch' => $upload->batch ? $this->batchReport($upload->batch) : null,
        ];
    }

    private function detail(LegacyMigrationUpload $upload): array
    {
        $upload->refresh();

        return $this->summary($upload) + [
            'scan' => $upload->state === 'imported' ? null : $upload->scan,
            'settings' => $upload->settings === null ? null : [
                ...$upload->settings,
                // Keep maps as JSON objects even when empty, so clients never receive [].
                'defaults' => (object) ($upload->settings['defaults'] ?? []),
                'values' => (object) array_map(fn ($map) => (object) $map, $upload->settings['values'] ?? []),
            ],
        ];
    }

    private function batchReport(LegacyMigrationBatch $batch): array
    {
        return $this->matcher->report($batch) + [
            'job_state' => $batch->job_state,
            'job_error' => $batch->job_error,
            'committed_at' => $batch->committed_at?->toIso8601String(),
        ];
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }
}
