<?php

namespace App\Services;

use App\Mail\DocumentRequestApprovedMail;
use App\Models\Appointment;
use App\Models\AppointmentAvailabilitySetting;
use App\Models\AppointmentDateCapacity;
use App\Models\AppointmentWindowCapacity;
use App\Models\AppointmentWindowDefault;
use App\Models\DocumentRequest;
use App\Models\RegistrarStaff;
use App\Services\Push\PushNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class DocumentRequestWorkflowService
{
    public const BUSINESS_TIMEZONE = 'Asia/Manila';

    public const DEFAULT_CAPACITY = 5;

    // Leave existing booking behavior unchanged until the registrar configures a window.
    public const DEFAULT_WINDOW_CAPACITY = 100;

    public function __construct(
        private readonly AppointmentAvailabilityService $availability,
        private readonly RegistrarWindowService $windows,
        private readonly PushNotificationService $push,
    ) {}

    public function assignDate(DocumentRequest $request, RegistrarStaff $staff, string $date, ?string $serviceWindow = null): DocumentRequest
    {
        $businessDate = CarbonImmutable::createFromFormat('Y-m-d', $date, self::BUSINESS_TIMEZONE)->startOfDay();
        abort_if($businessDate->lessThan(CarbonImmutable::now(self::BUSINESS_TIMEZONE)->startOfDay()), 422, 'Past appointment dates are unavailable.');
        return DB::transaction(function () use ($date, $request, $staff, $serviceWindow): DocumentRequest {
            $locked = DocumentRequest::query()->lockForUpdate()->findOrFail($request->id);
            abort_unless($locked->status === 'pending', 422, 'Only pending requests can be assigned an appointment date.');
            $options = $this->windows->optionsForDocument($locked->documentType->document_name, $locked->documentType->registrar_window);
            $existing = Appointment::query()->where('document_request_id', $locked->id)->whereIn('status', ['pending', 'confirmed'])->lockForUpdate()->first();
            $window = $serviceWindow ?: ($existing?->service_window ?: (count($options) === 1 ? $options[0] : null));
            abort_unless($window && in_array($window, $options, true), 422, 'Select a valid registrar window for this document.');

            // Serialize booking with changes to weekend rules and closures.
            AppointmentAvailabilitySetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            AppointmentDateCapacity::query()->insertOrIgnore(['appointment_date' => $date, 'capacity' => self::DEFAULT_CAPACITY, 'created_at' => now(), 'updated_at' => now()]);
            $capacity = AppointmentDateCapacity::query()->whereDate('appointment_date', $date)->lockForUpdate()->firstOrFail()->capacity;
            $windowCapacity = AppointmentWindowCapacity::query()->whereDate('appointment_date', $date)->where('service_window', $window)->whereNotNull('updated_by')->value('capacity')
                ?? AppointmentWindowDefault::query()->where('service_window', $window)->value('capacity')
                ?? self::DEFAULT_WINDOW_CAPACITY;
            abort_if($message = $this->availability->unavailableMessage($date), 422, $message);
            $booked = Appointment::query()->whereDate('appointment_date', $date)->where(fn ($query) => $query->where('document_request_id', '!=', $locked->id)->orWhereNull('document_request_id'))->whereIn('status', ['pending', 'confirmed'])->lockForUpdate()->count();
            abort_if($booked >= $capacity, 422, 'This appointment date is full.');
            // Older bookings have no stored window. Count them against every window until reviewed.
            $windowBooked = Appointment::query()->whereDate('appointment_date', $date)
                ->where(fn ($query) => $query->where('document_request_id', '!=', $locked->id)->orWhereNull('document_request_id'))
                ->whereIn('status', ['pending', 'confirmed'])
                ->where(fn ($query) => $query->where('service_window', $window)->orWhereNull('service_window'))
                ->lockForUpdate()->count();
            abort_if($windowBooked >= $windowCapacity, 422, "{$window} is full on this date.");

            if ($existing) {
                $existing->update(['appointment_date' => $date, 'service_window' => $window, 'registrar_staff_id' => $staff->id, 'status' => 'pending', 'active_slot_key' => null]);
            } else {
                Appointment::create([
                    'student_id' => $locked->student_id,
                    'document_request_id' => $locked->id,
                    'registrar_staff_id' => $staff->id,
                    'appointment_date' => $date,
                    'appointment_time' => '09:00',
                    'service_window' => $window,
                    'purpose' => $locked->purpose ?: 'Document request claim',
                    'status' => 'pending',
                    'active_slot_key' => null,
                ]);
            }
            $locked->update(['registrar_staff_id' => $staff->id]);

            return $locked->fresh(['documentType', 'activeAppointment']);
        });
    }

    /** @return array{request: DocumentRequest, email_delivered: bool} */
    public function approve(DocumentRequest $request, RegistrarStaff $staff): array
    {
        $code = (string) random_int(100000, 999999);
        $approved = DB::transaction(function () use ($code, $request, $staff): DocumentRequest {
            $locked = DocumentRequest::query()->lockForUpdate()->findOrFail($request->id);
            abort_unless($locked->status === 'pending', 422, 'Only pending requests can be approved.');
            $appointment = Appointment::query()->where('document_request_id', $locked->id)->where('status', 'pending')->lockForUpdate()->first();
            abort_unless($appointment, 422, 'Assign a valid appointment date before approving this request.');
            abort_if($appointment->appointment_date->lt(CarbonImmutable::now(self::BUSINESS_TIMEZONE)->startOfDay()), 422, 'The assigned appointment date has already passed.');
            abort_if($this->availability->unavailableMessage($appointment->appointment_date->toDateString()), 422, 'The assigned appointment date is no longer available.');

            $locked->update([
                'status' => 'approved', 'registrar_staff_id' => $staff->id, 'approved_at' => now(),
                'verification_code_lookup' => $this->lookup($code), 'verification_code_hash' => Hash::make($code),
                'code_verified_at' => null,
            ]);
            $appointment->update(['status' => 'confirmed', 'registrar_staff_id' => $staff->id]);
            $this->audit($locked, $staff, 'pending', 'approved', 'approved');

            return $locked->fresh(['documentType', 'student.user.profile', 'activeAppointment']);
        });

        $delivered = false;
        try {
            $email = $approved->student?->user?->profile?->email;
            if ($email) {
                Mail::to($email)->send(new DocumentRequestApprovedMail($approved, $code, $approved->activeAppointment?->service_window ?: ($approved->documentType->registrar_window ?: $this->windows->forDocument($approved->documentType->document_name))));
                $delivered = true;
            }
        } catch (\Throwable $exception) {
            Log::warning('Document approval email delivery failed.', ['document_request_id' => $approved->id, 'exception' => $exception::class]);
        }
        $this->push->toUser(
            $approved->student?->user_id,
            $approved->documentType->document_name.' approved',
            'Claim it on '.$approved->activeAppointment?->appointment_date?->format('l, F j').'. Open CDM Portal for the details.',
            ['route' => 'student-document-requests'],
            PushNotificationService::DOCUMENT_UPDATES,
        );

        return ['request' => $approved, 'email_delivered' => $delivered];
    }

    public function verify(string $code, RegistrarStaff $staff, bool $earlyReleaseConfirmed = false, bool $documentReadyConfirmed = false): DocumentRequest
    {
        return DB::transaction(function () use ($code, $staff, $earlyReleaseConfirmed, $documentReadyConfirmed): DocumentRequest {
            $request = DocumentRequest::query()->where('verification_code_lookup', $this->lookup($code))->lockForUpdate()->first();
            abort_unless($request && $request->status === 'approved' && Hash::check($code, $request->verification_code_hash), 422, 'The verification code is invalid.');
            abort_if($request->code_verified_at, 422, 'This verification code has already been used.');
            $appointment = Appointment::query()->where('document_request_id', $request->id)->where('status', 'confirmed')->lockForUpdate()->first();
            abort_unless($appointment, 422, 'This code has no confirmed appointment.');
            $today = CarbonImmutable::now(self::BUSINESS_TIMEZONE)->toDateString();
            $appointmentDate = $appointment->appointment_date->toDateString();
            abort_if($appointmentDate < $today, 422, 'This appointment date has passed. Reschedule the request before release.');
            $earlyRelease = $appointmentDate > $today;
            if ($earlyRelease && ! ($earlyReleaseConfirmed && $documentReadyConfirmed)) {
                // A valid future code can be inspected, but is not consumed until
                // the registrar explicitly confirms both the date exception and readiness.
                return $request->fresh(['student.user.profile', 'documentType', 'activeAppointment'])
                    ->setAttribute('requires_early_release_confirmation', true);
            }
            $request->update(['code_verified_at' => now(), 'registrar_staff_id' => $staff->id]);
            $this->audit(
                $request, $staff, 'approved', 'approved', $earlyRelease ? 'code_verified_early' : 'code_verified',
                $earlyRelease ? 'Registrar confirmed document ready and early release before the scheduled appointment on '.$appointmentDate.'.' : null,
            );

            return $request->fresh(['student.user.profile', 'documentType', 'activeAppointment']);
        });
    }

    /** @return array{request: DocumentRequest, email_delivered: bool} */
    public function resendClaimCode(DocumentRequest $request, RegistrarStaff $staff): array
    {
        $code = (string) random_int(100000, 999999);
        $updated = DB::transaction(function () use ($code, $request, $staff): DocumentRequest {
            $locked = DocumentRequest::query()->lockForUpdate()->findOrFail($request->id);
            abort_unless($locked->status === 'approved' && $locked->code_verified_at === null, 422, 'A new claim code cannot be issued for this request.');
            $appointment = Appointment::query()->where('document_request_id', $locked->id)->where('status', 'confirmed')->lockForUpdate()->first();
            abort_unless($appointment, 422, 'A valid confirmed appointment is required before resending a claim code.');
            abort_if($appointment->appointment_date->lt(CarbonImmutable::now(self::BUSINESS_TIMEZONE)->startOfDay()), 422, 'The confirmed appointment has already passed.');
            abort_if($this->availability->unavailableMessage($appointment->appointment_date->toDateString()), 422, 'The confirmed appointment is no longer valid.');

            $locked->update([
                'verification_code_lookup' => $this->lookup($code),
                'verification_code_hash' => Hash::make($code),
                'code_verified_at' => null,
                'registrar_staff_id' => $staff->id,
            ]);
            $this->audit($locked, $staff, 'approved', 'approved', 'claim_code_regenerated');

            return $locked->fresh(['documentType', 'student.user.profile', 'activeAppointment']);
        });

        $delivered = false;
        try {
            $email = $updated->student?->user?->profile?->email;
            if ($email) {
                Mail::to($email)->send(new DocumentRequestApprovedMail($updated, $code, $updated->activeAppointment?->service_window ?: ($updated->documentType->registrar_window ?: $this->windows->forDocument($updated->documentType->document_name))));
                $delivered = true;
            }
        } catch (\Throwable $exception) {
            Log::warning('Claim-code resend email delivery failed.', ['document_request_id' => $updated->id, 'exception' => $exception::class]);
        }

        return ['request' => $updated, 'email_delivered' => $delivered];
    }

    public function finalize(DocumentRequest $request, RegistrarStaff $staff, string $action, ?string $reason = null): DocumentRequest
    {
        return DB::transaction(function () use ($action, $reason, $request, $staff): DocumentRequest {
            $locked = DocumentRequest::query()->lockForUpdate()->findOrFail($request->id);
            abort_unless($locked->status === 'approved', 422, 'Only approved requests can be completed or cancelled.');
            abort_unless($locked->code_verified_at, 422, 'Verify the claim code before completing or cancelling this request.');
            $appointment = Appointment::query()->where('document_request_id', $locked->id)->where('status', 'confirmed')->lockForUpdate()->firstOrFail();
            $status = $action === 'complete' ? 'completed' : 'cancelled';
            $locked->update(['status' => $status, 'registrar_staff_id' => $staff->id, $status.'_at' => now(), 'cancellation_reason' => $status === 'cancelled' ? $reason : $locked->cancellation_reason, 'verification_code_lookup' => null, 'verification_code_hash' => null]);
            $appointment->update(['status' => $status, $status.'_at' => now(), 'remarks' => $reason ?: $appointment->remarks, 'active_slot_key' => null]);
            $this->audit($locked, $staff, 'approved', $status, $status, $reason);
            $document = $locked->documentType()->value('document_name');
            $this->push->toUser(
                $locked->student()->value('user_id'),
                $status === 'completed' ? $document.' released' : $document.' request cancelled',
                $status === 'completed' ? 'You have claimed your document. Thank you!' : ($reason ?: 'The Registrar cancelled this request.'),
                ['route' => 'student-document-requests'],
                PushNotificationService::DOCUMENT_UPDATES,
            );

            return $locked->fresh(['documentType', 'student.user.profile', 'latestAppointment']);
        });
    }

    public function reject(DocumentRequest $request, RegistrarStaff $staff, string $reason): DocumentRequest
    {
        return DB::transaction(function () use ($reason, $request, $staff): DocumentRequest {
            $locked = DocumentRequest::query()->lockForUpdate()->findOrFail($request->id);
            abort_unless($locked->status === 'pending', 422, 'Only pending requests can be rejected.');
            Appointment::query()->where('document_request_id', $locked->id)->whereIn('status', ['pending', 'confirmed'])->lockForUpdate()->get()->each->update(['status' => 'cancelled', 'cancelled_at' => now(), 'active_slot_key' => null, 'remarks' => $reason]);
            $locked->update(['status' => 'rejected', 'registrar_staff_id' => $staff->id, 'rejected_at' => now(), 'remarks' => $reason, 'verification_code_lookup' => null, 'verification_code_hash' => null]);
            $this->audit($locked, $staff, 'pending', 'rejected', 'rejected', $reason);
            $this->push->toUser($locked->student()->value('user_id'), $locked->documentType()->value('document_name').' request not approved', $reason, ['route' => 'student-document-requests'], PushNotificationService::DOCUMENT_UPDATES);

            return $locked->fresh(['documentType', 'student.user.profile', 'latestAppointment']);
        });
    }

    public function lookup(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function audit(DocumentRequest $request, ?RegistrarStaff $staff, string $from, string $to, string $action, ?string $reason = null): void
    {
        $request->statusChanges()->create(['registrar_staff_id' => $staff?->id, 'actor_type' => $staff ? 'registrar' : 'system', 'from_status' => $from, 'to_status' => $to, 'action' => $action, 'reason' => $reason]);
    }
}
