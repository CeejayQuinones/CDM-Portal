<?php

namespace App\Http\Controllers\Api\Enrollment;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\DocumentType;
use App\Models\Enrollment\EnrollmentApplication;
use App\Models\Enrollment\EnrollmentPeriod;
use App\Models\Role;
use App\Models\Semester;
use App\Services\Enrollment\EnrollmentAccess;
use App\Services\Enrollment\EnrollmentPhysicalDocumentService;
use App\Services\Enrollment\EnrollmentWorkflowService;
use App\Services\Enrollment\EnrollmentYearLevelReview;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class EnrollmentWorkflowController extends Controller
{
    public function __construct(private EnrollmentWorkflowService $workflow, private EnrollmentYearLevelReview $yearLevels) {}

    private function ok($data, int $status = 200)
    {
        return response()->json(['success' => true, 'data' => $data], $status);
    }

    private function classification(): array
    {
        return ['required', Rule::in(['regular', 'irregular', 'transferee', 'returnee'])];
    }

    public function periods(Request $r)
    {
        EnrollmentAccess::require($r->user(), true);

        return $this->ok(['periods' => EnrollmentPeriod::with(['academicYear', 'semester'])->latest('id')->paginate(20),
            'academic_years' => AcademicYear::orderByDesc('start_date')->get(), 'semesters' => Semester::where('status', 'active')->get(['id', 'semester_name']),
            'document_types' => DocumentType::where('status', 'active')->where('student_uploadable', true)->orderBy('document_name')->get(['id', 'document_name'])]);
    }

    public function saveAcademicYear(Request $r, ?int $id = null)
    {
        EnrollmentAccess::require($r->user(), true);
        $input = $r->validate([
            'school_year' => ['required', 'string', 'max:20', 'regex:/^(\d{4})-(\d{4})$/'],
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
            'status' => ['required', Rule::in(['upcoming', 'active', 'completed'])],
        ]);
        [$start, $end] = array_map('intval', explode('-', $input['school_year']));
        abort_unless($end === $start + 1, 422, 'Academic year must use consecutive years, such as 2026-2027.');
        abort_unless((int) substr($input['start_date'], 0, 4) === $start && (int) substr($input['end_date'], 0, 4) === $end, 422, 'Academic year dates must match the school-year label.');

        return $this->ok($this->workflow->academicYear($r->user(), $input, $id), $id ? 200 : 201);
    }

    public function savePeriod(Request $r, ?int $id = null)
    {
        EnrollmentAccess::require($r->user(), true);
        $requirements = $r->input('document_requirements', []);
        foreach (['regular', 'irregular', 'transferee', 'returnee'] as $classification) {
            $value = $requirements[$classification] ?? [];
            if (is_array($value) && array_is_list($value)) {
                $requirements[$classification] = ['required' => $value, 'optional' => []];
            }
        }
        $r->merge(['document_requirements' => $requirements]);
        $rules = ['academic_year_id' => ['required', 'integer', Rule::exists('academic_years', 'id')->whereIn('status', ['active', 'upcoming'])], 'semester_id' => ['required', 'integer', Rule::exists('semesters', 'id')->where('status', 'active')],
            'opens_at' => 'required|date', 'closes_at' => 'required|date|after:opens_at', 'enabled' => 'required|boolean', 'document_requirements' => 'required|array:regular,irregular,transferee,returnee', 'version' => $id ? 'required|integer|min:1' : 'sometimes|integer'];
        foreach (['regular', 'irregular', 'transferee', 'returnee'] as $c) {
            $rules['document_requirements.'.$c] = 'present|array:required,optional';
            foreach (['required', 'optional'] as $kind) {
                $rules['document_requirements.'.$c.'.'.$kind] = 'present|array|max:20';
                $rules['document_requirements.'.$c.'.'.$kind.'.*'] = ['integer', 'distinct', Rule::exists('document_types', 'id')->where(fn ($query) => $query->where('status', 'active')->where('student_uploadable', true))];
            }
        }
        $input = $r->validate($rules);
        $input['academic_year_id'] = (int) $input['academic_year_id'];
        $input['semester_id'] = (int) $input['semester_id'];
        if ($id) {
            $input['version'] = (int) $input['version'];
        }
        foreach ($input['document_requirements'] as &$configuration) {
            foreach (['required', 'optional'] as $kind) {
                $configuration[$kind] = array_map('intval', $configuration[$kind]);
                sort($configuration[$kind]);
            }
            abort_if(array_intersect($configuration['required'], $configuration['optional']), 422, 'A document cannot be both required and optional for the same classification.');
        }unset($configuration);

        return $this->ok($this->workflow->period($r->user(), $input, $id), $id ? 200 : 201);
    }

    public function mine(Request $r)
    {
        $actor = EnrollmentAccess::require($r->user());

        return $this->ok(EnrollmentApplication::ownedBy($actor)->with(['period.academicYear', 'period.semester', 'course', 'curriculum'])->latest('id')->paginate(10));
    }

    public function create(Request $r)
    {
        EnrollmentAccess::require($r->user());
        $input = $r->validate(['period_id' => 'required|integer|exists:enrollment_periods,id', 'classification' => $this->classification(), 'year_level' => 'sometimes|integer|min:1|max:12']);

        return $this->ok($this->workflow->create($r->user(), $input), 201);
    }

    public function index(Request $r)
    {
        EnrollmentAccess::require($r->user(), true);
        $in = $r->validate(['search' => 'nullable|string|max:100', 'course_id' => 'nullable|integer', 'period_id' => 'nullable|integer', 'classification' => ['nullable', Rule::in(['regular', 'irregular', 'transferee', 'returnee'])], 'status' => ['nullable', Rule::in(['draft', 'submitted', 'under_review', 'approved', 'enrolled', 'rejected', 'cancelled'])], 'sort' => ['nullable', Rule::in(['newest', 'oldest'])]]);
        $q = EnrollmentApplication::with(['student.userProfile', 'owner.profile', 'admissionApplicant', 'course', 'curriculum', 'period.academicYear', 'period.semester']);
        foreach (['course_id', 'period_id', 'classification', 'status'] as $key) {
            if (! empty($in[$key])) {
                $q->where($key, $in[$key]);
            }
        }
        if (! empty($in['search'])) {
            foreach (preg_split('/\s+/', trim($in['search']), -1, PREG_SPLIT_NO_EMPTY) as $part) {
                $search = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $part).'%';
                $q->where(function ($owner) use ($search): void {
                    $owner->whereHas('student', fn ($student) => $student->whereRaw("student_number LIKE ? ESCAPE '!'", [$search]))
                        ->orWhereHas('admissionApplicant', fn ($applicant) => $applicant->whereRaw("applicant_number LIKE ? ESCAPE '!'", [$search]))
                        ->orWhereHas('owner.profile', fn ($profile) => $profile->whereRaw("first_name LIKE ? ESCAPE '!'", [$search])->orWhereRaw("last_name LIKE ? ESCAPE '!'", [$search]));
                });
            }
        }

        return $this->ok(['applications' => $q->orderBy('id', ($in['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')->paginate(25),
            'courses' => Course::orderBy('course_name')->get(['id', 'course_name']), 'periods' => EnrollmentPeriod::with(['academicYear', 'semester'])->latest('id')->get()]);
    }

    private function authorized(Request $r, int $id): EnrollmentApplication
    {
        $staff = in_array($r->user()->fresh('role')->role?->role_name, [Role::ADMIN, Role::REGISTRAR_STAFF], true);
        $actor = EnrollmentAccess::require($r->user(), $staff);

        return EnrollmentApplication::when(! $staff, fn ($q) => $q->ownedBy($actor))->findOrFail($id);
    }

    public function show(Request $r, int $id)
    {
        $a = $this->authorized($r, $id)->load(['student.userProfile', 'owner.profile', 'admissionApplicant', 'course', 'curriculum', 'period.academicYear', 'period.semester', 'documents']);
        if ($a->status === 'draft' && ! $a->personal_details) {
            // Pre-migration drafts receive an authorized, non-persisted starting value.
            $a->setAttribute('personal_details', $this->workflow->personalDetailsFor($a));
        }

        // Applicants see their hand-in schedule and checklist; only staff see the filing location.
        $physical = app(EnrollmentPhysicalDocumentService::class);
        $staff = in_array($r->user()->fresh('role')->role?->role_name, [Role::ADMIN, Role::REGISTRAR_STAFF], true);

        return $this->ok(['application' => $a, 'requirements' => $this->workflow->requirements($a), 'year_level_review' => $this->yearLevels->review($a),
            'physical_documents' => $staff ? $physical->forStaff($a) : $physical->forApplicant($a)]);
    }

    public function action(Request $r, int $id, string $action)
    {
        $staff = in_array($action, ['review', 'approve', 'reject'], true);
        EnrollmentAccess::require($r->user(), $staff);
        $rules = ['version' => 'required|integer|min:1'];
        if ($action === 'save') {
            $rules['classification'] = $this->classification();
            $rules['year_level'] = 'sometimes|integer|min:1|max:12';
            $rules += [
                'personal_details' => 'required|array:first_name,middle_name,last_name,birth_date,gender,contact_number,email,address',
                'personal_details.first_name' => 'required|string|max:100',
                'personal_details.middle_name' => 'nullable|string|max:100',
                'personal_details.last_name' => 'required|string|max:100',
                'personal_details.birth_date' => 'required|date|before_or_equal:today',
                'personal_details.gender' => ['required', Rule::in(['Male', 'Female', 'Prefer not to say'])],
                'personal_details.contact_number' => 'required|string|max:20',
                'personal_details.email' => 'required|email|max:255',
                'personal_details.address' => 'required|string|max:1000',
            ];
        }
        if ($staff) {
            $rules['notes'] = ($action === 'reject' ? 'required' : 'nullable').'|string|max:3000';
        }
        if (in_array($action, ['submit', 'approve', 'reject', 'cancel'])) {
            $rules['confirmed'] = 'required|accepted';
        }
        if ($action === 'approve') {
            $rules['documents_reviewed'] = 'sometimes|accepted';
        }
        $input = $r->validate($rules);
        $input['version'] = (int) $input['version'];

        return $this->ok($this->workflow->mutate($r->user(), $id, $action, $input));
    }

    public function upload(Request $r, int $id)
    {
        EnrollmentAccess::require($r->user());
        $input = $r->validate(['version' => 'required|integer|min:1', 'document_type_id' => 'required|integer', 'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240']);
        $input['version'] = (int) $input['version'];
        $input['document_type_id'] = (int) $input['document_type_id'];

        return $this->ok($this->workflow->upload($r->user(), $id, $input, $r->file('file')), 201);
    }

    public function download(Request $r, int $id, int $document)
    {
        $a = $this->authorized($r, $id);
        $doc = $a->documents()->findOrFail($document);
        $presentation = $this->workflow->documentPresentation($a, $doc);
        $path = $presentation['path'];
        abort_unless($path && Storage::disk('local')->exists($path), 404, 'Document unavailable.');

        $filename = $presentation['filename'];
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'Content-Type' => $presentation['mime_type']];

        return $r->boolean('preview')
            ? Storage::disk('local')->response($path, $filename, $headers, 'inline')
            : Storage::disk('local')->download($path, $filename, $headers);
    }
}
