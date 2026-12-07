<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\StudentAccountVisitRequest;
use App\Services\StudentAccountVisitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentAccountVisitController extends Controller
{
    public function __construct(private readonly StudentAccountVisitService $visits) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'student_number' => ['required', 'string', 'max:20'],
            'full_name' => ['required', 'string', 'min:3', 'max:200'],
            'contact_email' => ['required', 'email', 'max:255'],
            // The Registrar needs a day's notice; "today" is the school's date, not the server's.
            'preferred_date' => ['required', 'date_format:Y-m-d', 'after:'.StudentAccountVisitService::today()],
            'preferred_time' => ['required', 'in:morning,afternoon'],
        ]);
        [$visit, $repeated] = $this->visits->request($data);

        return response()->json([
            'success' => true,
            'message' => $repeated
                ? 'You already have an open visit request for this student number. We e-mailed its reference to your contact email again.'
                : 'Visit requested. Your preferred date is not confirmed yet. We e-mailed your reference and will e-mail you when the Registrar schedules it.',
            'data' => $this->visits->publicData($visit),
        ], $repeated ? 200 : 201);
    }

    public function show(string $reference): JsonResponse
    {
        $this->visits->expireStale();
        $visit = StudentAccountVisitRequest::query()->where('reference', $reference)->firstOrFail();

        return response()->json(['success' => true, 'data' => $this->visits->publicData($visit)]);
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()?->role?->role_name === Role::REGISTRAR_STAFF, 403);
        $queue = $this->visits->queue();

        return response()->json([
            'success' => true,
            'data' => $queue,
            'counts' => ['open' => $queue->count(), 'today' => $queue->where('is_today', true)->count()],
            'today' => StudentAccountVisitService::today(),
        ]);
    }

    public function update(Request $request, StudentAccountVisitRequest $visit): JsonResponse
    {
        abort_unless($request->user()?->role?->role_name === Role::REGISTRAR_STAFF, 403);
        $data = $request->validate([
            'status' => ['required', 'in:scheduled,resolved,declined'],
            'scheduled_date' => ['required_if:status,scheduled', 'nullable', 'date_format:Y-m-d'],
            'scheduled_time' => ['required_if:status,scheduled', 'nullable', 'date_format:H:i'],
            'decline_reason' => ['required_if:status,declined', 'nullable', 'string', 'min:5', 'max:500'],
            'email' => ['required_if:status,resolved', 'nullable', 'email', 'max:255'],
            'physical_school_id_checked' => ['required_if:status,resolved', 'boolean'],
        ]);
        if ($data['status'] === 'resolved' && empty($data['physical_school_id_checked'])) {
            abort(422, 'Confirm the physical school ID, name, and student number before resolving the visit.');
        }

        $updated = match ($data['status']) {
            'scheduled' => $this->visits->schedule($request->user(), $visit, $data['scheduled_date'], $data['scheduled_time']),
            'declined' => $this->visits->decline($request->user(), $visit, $data['decline_reason']),
            'resolved' => $this->visits->resolve($request->user(), $visit, $data['email']),
        };

        return response()->json([
            'success' => true,
            'message' => match ($data['status']) {
                'scheduled' => 'Visit scheduled. The student was e-mailed the date, time and visit pass.',
                'declined' => 'Visit declined. The student was e-mailed the reason.',
                'resolved' => 'Email corrected. The student was e-mailed to activate the account with the new address.',
            },
            'data' => [...$this->visits->publicData($updated), 'id' => $updated->id],
        ]);
    }
}
