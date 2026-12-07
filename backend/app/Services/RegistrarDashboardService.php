<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\DocumentRequest;
use App\Models\Enrollment\EnrollmentApplication;
use App\Models\Enrollment\EnrollmentSubjectPetition;
use App\Models\GradeSheet;
use App\Models\Student;
use App\Models\StudentAccountVisitRequest;
use App\Models\StudentDocument;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the Registrar's Office should work on: every queue across documents, records, enrollment and
 * grading with how long its oldest item has waited, today's counter agenda and tomorrow's preparation.
 * Dates are school dates (Asia/Manila).
 */
class RegistrarDashboardService
{
    public const TIMEZONE = 'Asia/Manila';

    /** A request waiting longer than this many days for a first decision is counted as overdue. */
    public const REVIEW_TARGET_DAYS = 3;

    /** @return list<array<string, mixed>> Queues in the order staff usually work them. */
    public function queues(): array
    {
        $overdueBefore = $this->now()->subDays(self::REVIEW_TARGET_DAYS)->utc();

        return [
            $this->queue('document_requests_to_review', 'documents', DocumentRequest::query()->where('status', 'pending'), 'created_at', $overdueBefore),
            $this->queue('document_requests_in_process', 'documents', DocumentRequest::query()->where('status', 'approved'), 'approved_at'),
            $this->queue('uploads_to_verify', 'records', StudentDocument::query()->where('verification_status', 'pending')->whereNotNull('file_path'), 'updated_at', $overdueBefore),
            $this->queue('hard_copies_waiting', 'records', StudentDocument::query()->where('physical_copy_status', 'required'), 'updated_at'),
            $this->queue('records_without_location', 'records', Student::query()->whereDoesntHave('physicalRecordLocation'), 'created_at'),
            $this->queue('visit_requests_to_schedule', 'records', StudentAccountVisitRequest::query()->where('status', 'requested'), 'created_at'),
            $this->queue('enrollment_applications_to_review', 'enrollment', EnrollmentApplication::query()->whereIn('status', ['submitted', 'under_review']), 'submitted_at', $overdueBefore),
            $this->queue('enrollment_to_finalize', 'enrollment', EnrollmentApplication::query()->where('status', 'approved'), 'reviewed_at'),
            $this->queue('petitions_pending', 'enrollment', EnrollmentSubjectPetition::query()->where('status', EnrollmentSubjectPetition::STATUS_PENDING), 'created_at', $overdueBefore),
            $this->queue('grade_sheets_to_review', 'grading', GradeSheet::query()->where('status', 'submitted'), 'submitted_at', $overdueBefore),
            $this->queue('grades_to_release', 'grading', GradeSheet::query()->where('status', 'approved'), 'reviewed_at'),
        ];
    }

    /**
     * Today's counter work in time order: one row per student and time (a student collecting five
     * documents is one visit), plus account-recovery visits scheduled for today.
     *
     * @return array{items: list<array<string, mixed>>, appointments: int, students: int, done: int}
     */
    public function agenda(): array
    {
        $today = $this->today();
        $appointments = Appointment::query()
            ->whereDate('appointment_date', $today)
            ->whereNotIn('status', ['cancelled'])
            ->with([
                'student:id,user_id,student_number',
                'student.user:id',
                'student.user.profile:id,user_id,first_name,last_name',
                'documentRequest:id,document_type_id,status',
                'documentRequest.documentType:id,document_name',
            ])
            ->orderBy('appointment_time')->orderBy('id')->get();

        $items = $appointments
            ->groupBy(fn (Appointment $appointment): string => $this->time($appointment->appointment_time).'|'.$appointment->student_id)
            ->map(function (Collection $group): array {
                /** @var Appointment $first */
                $first = $group->first();
                $open = $group->whereNotIn('status', ['completed']);

                return [
                    'kind' => 'appointment',
                    'time' => $this->time($first->appointment_time),
                    'student_id' => $first->student_id,
                    'student_name' => $this->studentName($first->student),
                    'student_number' => $first->student?->student_number,
                    'documents' => $group->map(fn (Appointment $appointment): array => [
                        'appointment_id' => $appointment->id,
                        'request_id' => $appointment->document_request_id,
                        'name' => $appointment->documentRequest?->documentType?->document_name ?? $appointment->purpose ?? 'Document',
                        'status' => $appointment->status,
                        // Release needs the request approved; anything else must be prepared first.
                        'ready' => $appointment->documentRequest?->status === 'approved' || $appointment->status === 'completed',
                    ])->values()->all(),
                    'status' => $open->isEmpty() ? 'completed' : ($open->contains('status', 'confirmed') ? 'confirmed' : 'pending'),
                    'first_appointment_id' => $first->id,
                ];
            })->values();

        $visits = StudentAccountVisitRequest::query()->where('status', 'scheduled')->whereDate('scheduled_date', $today)
            ->orderBy('scheduled_time')->get()
            ->map(fn (StudentAccountVisitRequest $visit): array => [
                'kind' => 'visit',
                'time' => $this->time($visit->scheduled_time),
                'student_name' => $visit->full_name,
                'student_number' => $visit->student_number,
                'short_code' => StudentAccountVisitService::shortCode($visit->reference),
                'status' => 'scheduled',
            ]);

        return [
            'items' => $items->concat($visits)->sortBy(fn (array $item): string => ($item['time'] ?? '99:99').$item['kind'])->values()->all(),
            'appointments' => $appointments->count(),
            'students' => $items->count(),
            'done' => $items->where('status', 'completed')->count(),
        ];
    }

    /** @return array{appointments: int, students: int, not_ready: int} Tomorrow's counter load. */
    public function tomorrow(): array
    {
        $appointments = Appointment::query()->whereDate('appointment_date', $this->now()->addDay()->toDateString())
            ->whereNotIn('status', ['cancelled', 'completed'])->with('documentRequest:id,status')->get(['id', 'student_id', 'document_request_id', 'status']);

        return [
            'appointments' => $appointments->count(),
            'students' => $appointments->pluck('student_id')->unique()->count(),
            // Documents students will collect tomorrow whose request is not approved yet.
            'not_ready' => $appointments->filter(fn (Appointment $appointment): bool => $appointment->documentRequest !== null && $appointment->documentRequest->status !== 'approved')->count(),
        ];
    }

    /** @return array<string, int|float|null> Document requests over the last seven days. */
    public function week(): array
    {
        $since = $this->now()->subDays(6)->startOfDay()->utc();
        $completed = DocumentRequest::query()->where('completed_at', '>=', $since)->get(['created_at', 'completed_at']);
        $days = $completed->map(fn (DocumentRequest $request): float => max(0, $request->created_at->diffInHours($request->completed_at) / 24));

        return [
            'received' => DocumentRequest::query()->where('created_at', '>=', $since)->count(),
            'completed' => $completed->count(),
            'rejected' => DocumentRequest::query()->where('rejected_at', '>=', $since)->count(),
            'average_days_to_complete' => $days->isEmpty() ? null : round($days->avg(), 1),
        ];
    }

    public function today(): string
    {
        return $this->now()->toDateString();
    }

    /** @return array<string, mixed> */
    private function queue(string $key, string $area, Builder $query, string $ageColumn, ?CarbonImmutable $overdueBefore = null): array
    {
        $oldest = (clone $query)->whereNotNull($ageColumn)->min($ageColumn);

        return [
            'key' => $key,
            'area' => $area,
            'count' => (clone $query)->count(),
            'oldest_at' => $oldest ? CarbonImmutable::parse($oldest)->toISOString() : null,
            'overdue' => $overdueBefore ? (clone $query)->where($ageColumn, '<', $overdueBefore)->count() : null,
        ];
    }

    private function time(mixed $value): ?string
    {
        $time = substr((string) $value, 0, 5);

        // Seeded or imported rows can carry midnight with no real slot: show "time not set".
        return $time === '' || $time === '00:00' ? null : $time;
    }

    private function studentName(mixed $student): string
    {
        $profile = $student?->user?->profile;

        return collect([$profile?->first_name, $profile?->last_name])->filter()->join(' ') ?: 'Unknown student';
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE);
    }
}
