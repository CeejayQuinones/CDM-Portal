<?php

namespace App\Services\Enrollment;

use App\Models\CabinetSlot;
use App\Models\DocumentType;
use App\Models\Enrollment\EnrollmentApplication;
use App\Models\Enrollment\EnrollmentPeriod;
use App\Models\Enrollment\EnrollmentPhysicalCheckin;
use App\Models\Enrollment\EnrollmentPhysicalSession;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentRecordLocation;
use App\Models\User;
use App\Notifications\EnrollmentNotice;
use App\Services\StudentRecords\StudentRecordAuditWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Original (hard-copy) documents for first-time applicants.
 *
 * After their application and uploads are approved, first-time applicants hand in the originals on a
 * Registrar schedule. The Registrar ticks off each original, files them in a cabinet slot and marks
 * the hand-in complete. Finalization (which creates the Student) refuses until then, and then
 * records the received originals and the filing location on the new Student record.
 *
 * Applicants see their schedule and checklist through forApplicant() only; the filing location is
 * never part of what they receive.
 */
class EnrollmentPhysicalDocumentService
{
    public const BUSINESS_TIMEZONE = 'Asia/Manila';

    private const ASSIGN_LIMIT = 500;

    public function __construct(
        private EnrollmentAuditWriter $audit,
        private StudentRecordAuditWriter $studentAudit,
    ) {}

    /** Applications that create a new Student must hand in originals first. */
    public static function applies(EnrollmentApplication $application): bool
    {
        return $application->admission_applicant_id !== null;
    }

    // ---------------------------------------------------------------- Registrar: schedules

    public function overview(User $user, ?int $periodId): array
    {
        EnrollmentAccess::require($user, true);
        $periods = EnrollmentPeriod::with(['academicYear', 'semester'])->latest('id')->limit(12)->get();
        $period = $periodId ? $periods->firstWhere('id', $periodId) ?? EnrollmentPeriod::with(['academicYear', 'semester'])->findOrFail($periodId)
            : ($periods->firstWhere('state', 'open') ?? $periods->first());
        if (! $period) {
            return ['periods' => [], 'period' => null, 'sessions' => [], 'waiting' => [], 'document_types' => $this->documentTypes(), 'suggested_document_type_ids' => [], 'cabinet_slots' => $this->slots()];
        }

        $sessions = EnrollmentPhysicalSession::where('period_id', $period->id)
            ->withCount(['checkins', 'checkins as completed_count' => fn ($q) => $q->whereNotNull('completed_at')])
            ->orderBy('scheduled_date')->orderBy('starts_at')->get()
            ->map(fn (EnrollmentPhysicalSession $session) => $this->sessionPayload($session) + [
                'assigned_count' => $session->checkins_count, 'completed_count' => $session->completed_count,
            ]);

        return [
            'periods' => $periods, 'period' => $period, 'sessions' => $sessions,
            'waiting' => $this->waiting($period->id)->map(fn ($a) => $this->applicantPayload($a))->values(),
            'document_types' => $this->documentTypes(),
            'suggested_document_type_ids' => collect(['regular', 'irregular', 'transferee', 'returnee'])
                ->flatMap(fn ($classification) => $period->documentConfiguration($classification)['required'])
                ->map(fn ($id) => (int) $id)->unique()->sort()->values(),
            'cabinet_slots' => $this->slots(),
        ];
    }

    public function saveSession(User $user, array $input, ?int $id = null): EnrollmentPhysicalSession
    {
        $data = Validator::make($input, [
            'period_id' => [$id ? 'prohibited' : 'required', 'integer'],
            'title' => 'required|string|max:120',
            'scheduled_date' => 'required|date_format:Y-m-d',
            'starts_at' => 'required|date_format:H:i',
            'ends_at' => 'required|date_format:H:i|after:starts_at',
            'venue' => 'required|string|max:160',
            'instructions' => 'nullable|string|max:2000',
            'document_type_ids' => 'required|array|min:1|max:30',
            'document_type_ids.*' => 'integer|distinct',
            'capacity' => 'nullable|integer|min:1|max:5000',
            'version' => $id ? 'required|integer|min:1' : 'prohibited',
        ])->validate();

        return DB::transaction(function () use ($user, $data, $id) {
            $actor = EnrollmentAccess::require($user, true, true);
            $session = $id ? EnrollmentPhysicalSession::lockForUpdate()->findOrFail($id) : new EnrollmentPhysicalSession;
            if ($id) {
                abort_unless($session->version === (int) $data['version'], 409, 'This schedule changed. Reload before saving.');
                abort_if($session->status === EnrollmentPhysicalSession::CANCELLED, 409, 'A cancelled schedule cannot be edited.');
            } else {
                $period = EnrollmentPeriod::lockForUpdate()->findOrFail($data['period_id']);
                $session->period_id = $period->id;
                $session->created_by = $actor->id;
            }
            $today = CarbonImmutable::now(self::BUSINESS_TIMEZONE)->toDateString();
            $dateChanged = ! $id || $session->scheduled_date->toDateString() !== $data['scheduled_date'];
            abort_if($dateChanged && $data['scheduled_date'] < $today, 422, 'Choose today or a later date for the hand-in.');
            $types = array_values(array_unique(array_map('intval', $data['document_type_ids'])));
            sort($types);
            abort_unless(DocumentType::whereIn('id', $types)->where('status', 'active')->count() === count($types), 422, 'Choose active document types only.');

            $assigned = $id ? EnrollmentPhysicalCheckin::where('session_id', $id)->lockForUpdate()->get() : collect();
            abort_if(isset($data['capacity']) && $assigned->count() > $data['capacity'], 422, "This schedule already has {$assigned->count()} applicants. Set a capacity of at least that.");
            $before = $id ? $session->only(['scheduled_date', 'starts_at', 'ends_at', 'venue', 'document_type_ids']) : null;
            if ($id && $assigned->contains(fn ($c) => $c->completed_at) && $types !== array_map('intval', $session->document_type_ids)) {
                abort(409, 'Some applicants already completed this hand-in. Create a new schedule instead of changing its documents.');
            }

            $session->fill([
                'title' => trim($data['title']), 'scheduled_date' => $data['scheduled_date'],
                'starts_at' => $data['starts_at'], 'ends_at' => $data['ends_at'], 'venue' => trim($data['venue']),
                'instructions' => filled($data['instructions'] ?? null) ? trim($data['instructions']) : null,
                'document_type_ids' => $types, 'capacity' => $data['capacity'] ?? null, 'updated_by' => $actor->id,
            ]);
            if ($id) {
                $session->version++;
            }
            $session->save();
            $this->audit->record($actor, $id ? 'physical_session_updated' : 'physical_session_created', 'physical_session', $session->id, ['version' => $session->version]);

            $after = $session->only(['scheduled_date', 'starts_at', 'ends_at', 'venue', 'document_type_ids']);
            if ($id && json_encode($before) !== json_encode($after)) {
                $pending = $assigned->whereNull('completed_at');
                $this->notifyApplicants($pending, 'physical_schedule_changed',
                    'Your original-document hand-in was updated: '.$this->when($session).'. Check the list of documents to bring.');
            }

            return $session->fresh();
        }, 3);
    }

    public function cancelSession(User $user, int $id, array $input): EnrollmentPhysicalSession
    {
        $data = Validator::make($input, ['version' => 'required|integer|min:1'])->validate();

        return DB::transaction(function () use ($user, $id, $data) {
            $actor = EnrollmentAccess::require($user, true, true);
            $session = EnrollmentPhysicalSession::lockForUpdate()->findOrFail($id);
            abort_unless($session->version === (int) $data['version'], 409, 'This schedule changed. Reload before cancelling.');
            abort_if($session->status === EnrollmentPhysicalSession::CANCELLED, 409, 'This schedule is already cancelled.');
            $checkins = EnrollmentPhysicalCheckin::where('session_id', $id)->lockForUpdate()->get();
            abort_if($checkins->contains(fn ($c) => $c->completed_at), 409, 'Applicants already completed their hand-in on this schedule, so it cannot be cancelled.');
            foreach ($checkins as $checkin) {
                $checkin->forceFill(['session_id' => null, 'version' => $checkin->version + 1])->save();
            }
            $session->forceFill(['status' => EnrollmentPhysicalSession::CANCELLED, 'version' => $session->version + 1, 'updated_by' => $actor->id])->save();
            $this->audit->record($actor, 'physical_session_cancelled', 'physical_session', $session->id, ['version' => $session->version]);
            $this->notifyApplicants($checkins, 'physical_schedule_cancelled',
                'Your original-document hand-in on '.$this->when($session).' was cancelled. The Registrar will give you a new schedule.');

            return $session;
        }, 3);
    }

    public function roster(User $user, int $id): array
    {
        EnrollmentAccess::require($user, true);
        $session = EnrollmentPhysicalSession::findOrFail($id);
        $checkins = EnrollmentPhysicalCheckin::with(['application.owner.profile', 'application.admissionApplicant', 'application.course', 'application.student', 'cabinetSlot.cabinet'])
            ->where('session_id', $id)->orderBy('id')->get();

        return [
            'session' => $this->sessionPayload($session),
            'applicants' => $checkins->map(fn ($c) => $this->applicantPayload($c->application, $c))->values(),
            'cabinet_slots' => $this->slots(),
        ];
    }

    // ---------------------------------------------------------------- Registrar: applicants

    /** Put applicants on a schedule: the given applications, or everyone still waiting in that term. */
    public function assign(User $user, int $sessionId, array $input): array
    {
        $data = Validator::make($input, [
            'application_ids' => 'required_without:all_waiting|array|max:'.self::ASSIGN_LIMIT,
            'application_ids.*' => 'integer|distinct',
            'all_waiting' => 'sometimes|boolean',
        ])->validate();

        return DB::transaction(function () use ($user, $sessionId, $data) {
            $actor = EnrollmentAccess::require($user, true, true);
            $session = EnrollmentPhysicalSession::lockForUpdate()->findOrFail($sessionId);
            abort_if($session->status === EnrollmentPhysicalSession::CANCELLED, 409, 'This schedule is cancelled.');
            abort_if($session->scheduled_date->toDateString() < CarbonImmutable::now(self::BUSINESS_TIMEZONE)->toDateString(), 409, 'This schedule has already passed. Choose or create a later one.');
            $ids = ($data['all_waiting'] ?? false)
                ? $this->waiting($session->period_id)->pluck('id')->take(self::ASSIGN_LIMIT)->all()
                : array_map('intval', $data['application_ids']);
            abort_if($ids === [], 422, 'Nobody is waiting for a hand-in schedule in this term.');

            $applications = EnrollmentApplication::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($applications->count() === count($ids), 404, 'Enrollment record not found.');
            $occupied = EnrollmentPhysicalCheckin::where('session_id', $session->id)->lockForUpdate()->pluck('application_id')->all();
            $new = $applications->reject(fn ($a) => in_array($a->id, $occupied, true));
            abort_if($session->capacity !== null && count($occupied) + $new->count() > $session->capacity, 409,
                'This schedule has room for '.max(0, $session->capacity - count($occupied)).' more applicant(s).');

            $assigned = collect();
            foreach ($new as $application) {
                abort_unless(self::applies($application) && $application->student_id === null, 422, 'Only first-time applicants hand in originals before becoming Students.');
                abort_unless($application->status === 'approved', 422, 'Approve the application and its uploads before scheduling the hand-in.');
                abort_unless($application->period_id === $session->period_id, 422, 'The schedule belongs to a different enrollment term.');
                $checkin = EnrollmentPhysicalCheckin::where('application_id', $application->id)->lockForUpdate()->first() ?? new EnrollmentPhysicalCheckin(['application_id' => $application->id]);
                abort_if($checkin->completed_at, 409, 'An applicant already completed the hand-in.');
                $checkin->session_id = $session->id;
                if ($checkin->exists) {
                    $checkin->version++;
                }
                $checkin->save();
                $this->audit->record($actor, 'physical_scheduled', 'application', $application->id, ['session_id' => $session->id, 'version' => $checkin->version]);
                $assigned->push($checkin);
            }
            $this->notifyApplicants($assigned, 'physical_scheduled',
                'Bring your original documents to the Registrar on '.$this->when($session).'. Open Enrollment to see the checklist.');

            return ['assigned' => $assigned->count(), 'already_on_schedule' => count($ids) - $new->count()];
        }, 3);
    }

    public function unassign(User $user, int $applicationId, array $input): void
    {
        $data = Validator::make($input, ['version' => 'required|integer|min:1'])->validate();
        DB::transaction(function () use ($user, $applicationId, $data): void {
            $actor = EnrollmentAccess::require($user, true, true);
            $checkin = EnrollmentPhysicalCheckin::where('application_id', $applicationId)->lockForUpdate()->firstOrFail();
            abort_unless($checkin->version === (int) $data['version'], 409, 'This hand-in changed. Reload before continuing.');
            abort_if($checkin->completed_at, 409, 'Reopen the completed hand-in before removing it from the schedule.');
            $checkin->forceFill(['session_id' => null, 'version' => $checkin->version + 1])->save();
            $this->audit->record($actor, 'physical_unscheduled', 'application', $applicationId, ['version' => $checkin->version]);
        }, 3);
    }

    /**
     * Record the originals received. With complete=true every original on the schedule must be in
     * and a cabinet slot is required; complete=false reopens a completed hand-in (before enrollment).
     */
    public function receive(User $user, int $applicationId, array $input): EnrollmentPhysicalCheckin
    {
        $data = Validator::make($input, [
            'version' => 'required|integer|min:1',
            'received_document_type_ids' => 'present|array|max:30',
            'received_document_type_ids.*' => 'integer|distinct',
            'cabinet_slot_id' => 'nullable|integer',
            'notes' => 'nullable|string|max:2000',
            'complete' => 'required|boolean',
        ])->validate();

        return DB::transaction(function () use ($user, $applicationId, $data) {
            $actor = EnrollmentAccess::require($user, true, true);
            $application = EnrollmentApplication::lockForUpdate()->findOrFail($applicationId);
            $checkin = EnrollmentPhysicalCheckin::where('application_id', $application->id)->lockForUpdate()->firstOrFail();
            abort_unless($checkin->version === (int) $data['version'], 409, 'This hand-in changed. Reload before saving.');
            abort_if($application->status === 'enrolled' || $application->student_id !== null, 409, 'This applicant is already enrolled; update the filing in Student Records.');
            $session = $checkin->session_id ? EnrollmentPhysicalSession::lockForUpdate()->find($checkin->session_id) : null;
            abort_unless($session && $session->status !== EnrollmentPhysicalSession::CANCELLED, 409, 'Put the applicant on a hand-in schedule first.');
            $expected = array_map('intval', $session->document_type_ids);
            $received = array_values(array_unique(array_map('intval', $data['received_document_type_ids'])));
            sort($received);
            abort_if(array_diff($received, $expected), 422, 'Only documents on this schedule can be marked as received.');

            $wasComplete = $checkin->completed_at !== null;
            $slotId = $data['cabinet_slot_id'] ?? null;
            abort_if($slotId && ! CabinetSlot::whereKey($slotId)->where('status', 'active')->exists(), 422, 'Choose an active cabinet slot.');
            if ($data['complete']) {
                $missing = array_diff($expected, $received);
                abort_if($missing, 422, 'Every original on the schedule must be received before completing. Missing: '
                    .DocumentType::whereIn('id', $missing)->orderBy('document_name')->pluck('document_name')->implode(', ').'.');
                abort_unless($slotId, 422, 'Choose the cabinet slot where the originals are filed.');
                $this->assertSlotHasRoom((int) $slotId, $checkin->id);
            }

            $checkin->fill([
                'received_document_type_ids' => $received,
                'cabinet_slot_id' => $slotId,
                'notes' => filled($data['notes'] ?? null) ? trim($data['notes']) : null,
                'completed_at' => $data['complete'] ? ($checkin->completed_at ?? now()) : null,
                'completed_by' => $data['complete'] ? ($checkin->completed_by ?? $actor->id) : null,
            ]);
            $checkin->version++;
            $checkin->save();

            $event = $data['complete'] ? ($wasComplete ? 'physical_received' : 'physical_completed') : ($wasComplete ? 'physical_reopened' : 'physical_received');
            $this->audit->record($actor, $event, 'application', $application->id, ['session_id' => $session->id, 'received_count' => count($received), 'version' => $checkin->version]);
            if ($event === 'physical_completed') {
                $this->notifyApplicants(collect([$checkin]), 'physical_completed', 'The Registrar received all your original documents. Your enrollment can now be finalized.');
            }

            return $checkin->fresh(['cabinetSlot.cabinet']);
        }, 3);
    }

    // ---------------------------------------------------------------- Finalization

    /** Called inside the finalize transaction before the Student is created. */
    public function assertComplete(EnrollmentApplication $application): ?EnrollmentPhysicalCheckin
    {
        if (! self::applies($application)) {
            return null;
        }
        $checkin = EnrollmentPhysicalCheckin::where('application_id', $application->id)->lockForUpdate()->first();
        abort_unless($checkin?->completed_at && $checkin->cabinet_slot_id, 422,
            'The applicant must hand in their original documents first. Complete the hand-in under Enrollment › Original Documents before finalizing.');

        return $checkin;
    }

    /** Record the received originals and the filing location on the newly created Student. */
    public function applyToStudent(User $actor, EnrollmentPhysicalCheckin $checkin, Student $student): void
    {
        $slot = CabinetSlot::lockForUpdate()->findOrFail($checkin->cabinet_slot_id);
        $location = StudentRecordLocation::where('student_id', $student->id)->lockForUpdate()->first();
        $previous = $location?->cabinet_slot_id;
        $values = ['cabinet_slot_id' => $slot->id, 'assigned_at' => now(), 'remarks' => 'Filed at the enrollment hand-in of original documents.'];
        $location ? $location->update($values) : StudentRecordLocation::create(['student_id' => $student->id, ...$values]);
        $this->studentAudit->record($actor, $student->id, 'physical_record_location_changed', ['previous_cabinet_slot_id' => $previous, 'cabinet_slot_id' => $slot->id]);

        $receivedAt = $checkin->completed_at ?? now();
        foreach (array_map('intval', $checkin->received_document_type_ids ?? []) as $typeId) {
            $document = StudentDocument::where('student_id', $student->id)->where('document_type_id', $typeId)->lockForUpdate()->first()
                ?? new StudentDocument(['student_id' => $student->id, 'document_type_id' => $typeId, 'verification_status' => 'pending']);
            $document->fill([
                'physical_copy_status' => 'submitted',
                'physical_copy_requirement_source' => null,
                'physical_copy_required_at' => $document->physical_copy_required_at ?? $receivedAt,
                'physical_copy_received_at' => $receivedAt,
                'physical_copy_received_by_user_id' => $checkin->completed_by ?? $actor->id,
                'physical_copy_instruction' => null,
            ])->save();
            $this->studentAudit->record($actor, $student->id, 'student_document_hard_copy_received', ['document_type_id' => $typeId, 'enrollment_application_id' => $checkin->application_id]);
        }
    }

    // ---------------------------------------------------------------- Payloads

    /** What the applicant may see: schedule and checklist, never the filing location. */
    public function forApplicant(EnrollmentApplication $application): ?array
    {
        if (! self::applies($application)) {
            return null;
        }
        $checkin = EnrollmentPhysicalCheckin::with('session')->where('application_id', $application->id)->first();
        $session = $checkin?->session && $checkin->session->status !== EnrollmentPhysicalSession::CANCELLED ? $checkin->session : null;
        $received = array_map('intval', $checkin?->received_document_type_ids ?? []);
        $names = $session ? DocumentType::whereIn('id', $session->document_type_ids)->orderBy('document_name')->get(['id', 'document_name']) : collect();

        return [
            'required' => true,
            'status' => $checkin?->completed_at ? 'completed' : ($session ? 'scheduled' : 'waiting'),
            'completed_at' => $checkin?->completed_at,
            'session' => $session ? [
                'title' => $session->title, 'scheduled_date' => $session->scheduled_date->toDateString(),
                'starts_at' => substr((string) $session->starts_at, 0, 5), 'ends_at' => substr((string) $session->ends_at, 0, 5),
                'venue' => $session->venue, 'instructions' => $session->instructions,
            ] : null,
            'documents' => $names->map(fn ($type) => ['id' => $type->id, 'name' => $type->document_name, 'received' => in_array($type->id, $received, true)])->values(),
        ];
    }

    /** Staff view of an application's hand-in, including the filing location. */
    public function forStaff(EnrollmentApplication $application): ?array
    {
        $public = $this->forApplicant($application);
        if (! $public) {
            return null;
        }
        $checkin = EnrollmentPhysicalCheckin::with(['session', 'cabinetSlot.cabinet'])->where('application_id', $application->id)->first();

        return $public + [
            'version' => $checkin?->version, 'session_id' => $checkin?->session_id, 'notes' => $checkin?->notes,
            'cabinet_slot' => $checkin?->cabinetSlot ? $this->slotPayload($checkin->cabinetSlot) : null,
        ];
    }

    private function applicantPayload(EnrollmentApplication $application, ?EnrollmentPhysicalCheckin $checkin = null): array
    {
        $profile = $application->owner?->profile;

        return [
            'application_id' => $application->id, 'application_status' => $application->status,
            'name' => trim(($profile?->first_name ?? '').' '.($profile?->last_name ?? '')) ?: 'Applicant',
            'applicant_number' => $application->admissionApplicant?->applicant_number,
            'student_number' => $application->student?->student_number,
            'course' => $application->course?->course_code, 'classification' => $application->classification,
            'checkin' => $checkin ? [
                'version' => $checkin->version, 'received_document_type_ids' => array_map('intval', $checkin->received_document_type_ids ?? []),
                'completed_at' => $checkin->completed_at, 'notes' => $checkin->notes,
                'cabinet_slot' => $checkin->cabinetSlot ? $this->slotPayload($checkin->cabinetSlot) : null,
            ] : null,
        ];
    }

    private function sessionPayload(EnrollmentPhysicalSession $session): array
    {
        return [
            'id' => $session->id, 'period_id' => $session->period_id, 'title' => $session->title,
            'scheduled_date' => $session->scheduled_date->toDateString(),
            'starts_at' => substr((string) $session->starts_at, 0, 5), 'ends_at' => substr((string) $session->ends_at, 0, 5),
            'venue' => $session->venue, 'instructions' => $session->instructions,
            'document_type_ids' => array_map('intval', $session->document_type_ids), 'capacity' => $session->capacity,
            'status' => $session->status, 'version' => $session->version,
        ];
    }

    /** Approved first-time applications in the term with no live hand-in schedule yet. */
    private function waiting(int $periodId): Collection
    {
        return EnrollmentApplication::with(['owner.profile', 'admissionApplicant', 'course', 'student'])
            ->where('period_id', $periodId)->where('status', 'approved')
            ->whereNotNull('admission_applicant_id')->whereNull('student_id')
            ->whereNotIn('id', EnrollmentPhysicalCheckin::query()->select('application_id')
                ->where(fn ($q) => $q->whereNotNull('completed_at')
                    ->orWhereIn('session_id', EnrollmentPhysicalSession::query()->select('id')->where('status', EnrollmentPhysicalSession::SCHEDULED))))
            ->orderBy('id')->get();
    }

    private function assertSlotHasRoom(int $slotId, int $checkinId): void
    {
        $slot = CabinetSlot::lockForUpdate()->find($slotId);
        abort_unless($slot && $slot->status === 'active', 422, 'Choose an active cabinet slot.');
        if ($slot->capacity === null) {
            return;
        }
        $filed = StudentRecordLocation::where('cabinet_slot_id', $slot->id)->count();
        $pending = EnrollmentPhysicalCheckin::where('cabinet_slot_id', $slot->id)->whereNotNull('completed_at')->whereKeyNot($checkinId)
            ->whereHas('application', fn ($q) => $q->whereNull('student_id'))->count();
        abort_if($filed + $pending >= $slot->capacity, 422, 'That cabinet slot is full. Choose another slot.');
    }

    private function documentTypes(): Collection
    {
        return DocumentType::where('status', 'active')->orderBy('document_name')->get(['id', 'document_name']);
    }

    private function slots(): Collection
    {
        return CabinetSlot::with('cabinet')->where('status', 'active')->orderBy('cabinet_id')->orderBy('slot_code')->get()
            ->map(fn (CabinetSlot $slot) => $this->slotPayload($slot));
    }

    private function slotPayload(CabinetSlot $slot): array
    {
        return ['id' => $slot->id, 'label' => trim(($slot->cabinet?->cabinet_code ?? 'Cabinet').' · '.$slot->slot_code), 'capacity' => $slot->capacity];
    }

    private function when(EnrollmentPhysicalSession $session): string
    {
        $date = CarbonImmutable::parse($session->scheduled_date->toDateString());
        $time = fn ($value) => CarbonImmutable::createFromFormat('H:i', substr((string) $value, 0, 5))->format('g:i A');

        return $date->format('l, F j, Y').', '.$time($session->starts_at).'–'.$time($session->ends_at).' at '.$session->venue;
    }

    private function notifyApplicants(Collection $checkins, string $event, string $message): void
    {
        $applications = EnrollmentApplication::with('owner')->whereIn('id', $checkins->pluck('application_id'))->get();
        foreach ($applications as $application) {
            $application->owner?->notify(new EnrollmentNotice($event, $message, $application->id));
        }
    }
}
