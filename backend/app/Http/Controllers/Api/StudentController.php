<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\BulkUpdateStudentsRequest;
use App\Http\Requests\StudentIndexRequest;
use App\Http\Requests\UpdateStudentAcademicRequest;
use App\Http\Requests\UpdateStudentRequest;
use App\Http\Resources\StudentDocumentResource;
use App\Http\Resources\StudentResource;
use App\Models\Cabinet;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\Exports\HistoryExporter;
use App\Services\StudentHistoryService;
use App\Services\StudentRecords\StudentRecordProductivityService;
use App\Services\StudentRecords\StudentRecordRequirementService;
use App\Services\StudentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class StudentController extends Controller
{
    public function __construct(private readonly StudentService $studentService) {}

    public function index(StudentIndexRequest $request): JsonResponse
    {
        $students = $this->studentService->paginate($request->validated());

        return StudentResource::collection($students)
            ->additional([
                'success' => true,
                'message' => 'Student records retrieved successfully.',
            ])
            ->response();
    }

    public function show(Request $request, Student $student, StudentRecordProductivityService $productivity): JsonResponse
    {
        $productivity->recordView($request->user(), $student);

        return response()->json([
            'success' => true,
            'message' => 'Student record retrieved successfully.',
            'data' => new StudentResource($this->studentService->find($student->id)),
        ]);
    }

    public function quickSearch(Request $request): JsonResponse
    {
        $attributes = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);

        return response()->json(['success' => true, 'data' => $this->studentService->quickSearch($attributes['q'])]);
    }

    public function history(Student $student, StudentHistoryService $history): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $history->show($this->studentService->find($student->id))]);
    }

    /** One student's academic history (enrollments, applications, record activity) as a file. */
    public function historyExport(Request $request, Student $student, StudentHistoryService $history, HistoryExporter $exporter): Response
    {
        $format = $request->validate(['format' => ['required', Rule::in(HistoryExporter::FORMATS)]])['format'];
        $student = $this->studentService->find($student->id);
        $data = $history->show($student);
        $label = fn ($value): string => ucfirst(str_replace('_', ' ', (string) $value));
        $date = fn ($value): string => HistoryExporter::localTime($value, 'Y-m-d');
        $profile = $student->user?->profile;
        $overview = $data['overview'];

        $subjects = collect($data['academic_history'])->flatMap(fn (array $term) => collect($term['subjects'])->whenEmpty(fn ($empty) => $empty->push(null))
            ->map(fn (?array $subject): array => [
                $term['academic_year'], $term['semester'], $term['section'], $label($term['status']), $date($term['enrollment_date']),
                $subject['code'] ?? '', $subject['name'] ?? 'No subjects recorded', $subject ? $subject['units'] : '', $subject ? $label($subject['status']) : '',
            ]));

        return $exporter->download($format, 'Student Academic History', 'academic-history-'.$student->student_number, array_filter([
            'Student' => trim(($profile?->first_name ?? '').' '.($profile?->last_name ?? '')),
            'Student number' => $student->student_number,
            'Program' => $overview['course'],
            'Year level' => $overview['year_level'],
            'Section' => $overview['section'],
            'Academic status' => $overview['academic_status'] ? $label($overview['academic_status']) : null,
            'Entry' => $data['entry_classification'],
            'Admission' => $data['admission']['applicant_number'] ?? null,
        ]), [
            [
                'title' => 'Enrolled Subjects',
                'headers' => ['School Year', 'Semester', 'Section', 'Enrollment Status', 'Enrolled On', 'Subject Code', 'Subject', 'Units', 'Subject Status'],
                'rows' => $subjects,
            ],
            [
                'title' => 'Enrollment Applications',
                'headers' => ['School Year', 'Semester', 'Classification', 'Program', 'Section', 'Status', 'Finalized', 'Subjects', 'Total Units'],
                'rows' => collect($data['applications'])->map(fn (array $item): array => [
                    $item['academic_year'], $item['semester'], $label($item['classification']), $item['course'], $item['section'],
                    $label($item['status']), $date($item['finalized_at']), collect($item['subjects'])->pluck('code')->filter()->implode(', '), $item['total_units'],
                ]),
            ],
            [
                'title' => 'Record Activity',
                'headers' => ['Date', 'Activity', 'Staff', 'Role'],
                'rows' => collect($data['record_activity'])->map(fn (array $event): array => [
                    HistoryExporter::localTime($event['occurred_at']),
                    $label($event['action']), $event['staff_name'], $event['staff_role'],
                ]),
            ],
        ], $request->user()?->id);
    }

    public function bulkOptions(Request $request): JsonResponse
    {
        $user = $request->user();
        $isRegistrar = $user instanceof User && $user->role?->role_name === Role::REGISTRAR_STAFF;

        return response()->json([
            'success' => true,
            'message' => 'Student bulk-update options retrieved successfully.',
            'data' => [
                'actions' => array_values(array_filter([
                    ['value' => BulkUpdateStudentsRequest::CHANGE_STATUS, 'label' => 'Change Student Status'],
                    $isRegistrar ? ['value' => BulkUpdateStudentsRequest::ASSIGN_RECORD_LOCATION, 'label' => 'Assign / Change Physical Record Location'] : null,
                    $isRegistrar ? ['value' => BulkUpdateStudentsRequest::UPDATE_DOCUMENT_AVAILABILITY, 'label' => 'Update Student Document Availability'] : null,
                ])),
                'cabinets' => $isRegistrar ? Cabinet::query()
                    ->with(['slots' => fn ($query) => $query
                        ->where('status', 'active')
                        ->withCount('studentRecordLocations')
                        ->orderBy('slot_code')])
                    ->orderBy('cabinet_code')
                    ->get()
                    ->map(fn (Cabinet $cabinet): array => [
                        'id' => $cabinet->id,
                        'code' => $cabinet->cabinet_code,
                        'description' => $cabinet->description,
                        'slots' => $cabinet->slots->map(fn ($slot): array => [
                            'id' => $slot->id,
                            'code' => $slot->slot_code,
                            'capacity' => $slot->capacity,
                            'size' => $slot->size,
                            'status' => $slot->status,
                            'record_count' => (int) $slot->student_record_locations_count,
                        ])->values(),
                    ])->values() : [],
                'document_types' => $isRegistrar ? DocumentType::query()
                    ->orderBy('document_name')
                    ->get(['id', 'document_name']) : [],
            ],
        ]);
    }

    public function bulkUpdate(BulkUpdateStudentsRequest $request): JsonResponse
    {
        $attributes = $request->validated();
        $result = $this->studentService->bulkUpdate(
            $request->user(),
            $attributes['student_ids'],
            $attributes['action'],
            $attributes['value'],
        );

        return response()->json([
            'success' => true,
            'message' => sprintf('%d student records updated successfully.', $result['updated_count']),
            'data' => $result,
        ]);
    }

    public function update(UpdateStudentRequest $request, Student $student): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Student record updated successfully.',
            'data' => new StudentResource($this->studentService->update($request->user(), $student->id, $request->validated())),
        ]);
    }

    public function academicOptions(Student $student): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->studentService->academicOptions($student),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function updateAcademic(UpdateStudentAcademicRequest $request, Student $student): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Academic information corrected successfully.',
            'data' => new StudentResource($this->studentService->updateAcademic($request->user(), $student->id, $request->validated())),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function documents(Student $student, StudentRecordRequirementService $requirements): JsonResponse
    {
        $student = $this->studentService->find($student->id);
        $documents = $student->documents()
            ->with(['documentType', 'verifiedBy.profile'])
            ->whereHas('documentType', fn ($query) => $query->where('document_name', '!=', 'Birth Certificate'))
            ->orderByDesc('submitted_date')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Student documents retrieved successfully.',
            'data' => [
                'student' => new StudentResource($student),
                'documents' => StudentDocumentResource::collection($documents),
                'requirements' => $requirements->requirements($student),
            ],
        ]);
    }
}
