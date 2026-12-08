<?php

namespace Tests\Support;

use App\Models\Cabinet;
use App\Models\CabinetSlot;
use App\Models\DocumentType;
use App\Models\Enrollment\EnrollmentApplication;
use App\Models\Enrollment\EnrollmentPhysicalCheckin;
use App\Models\User;
use App\Services\Enrollment\EnrollmentPhysicalDocumentService;

/** First-time applicants hand in their originals before finalization; tests that finalize them do so here. */
final class OriginalDocumentHandIn
{
    public static function complete(User $registrar, int $applicationId, ?array $documentTypeIds = null): EnrollmentPhysicalCheckin
    {
        $service = app(EnrollmentPhysicalDocumentService::class);
        $application = EnrollmentApplication::findOrFail($applicationId);
        $types = $documentTypeIds ?? [DocumentType::firstOrCreate(['document_name' => 'Original PSA Birth Certificate'], [
            'status' => 'active', 'processing_fee' => 0, 'processing_days' => 1, 'requires_appointment' => false,
        ])->id];
        $cabinet = Cabinet::firstOrCreate(['cabinet_code' => 'HAND-IN'], ['rows' => 1, 'columns' => 1]);
        $slot = CabinetSlot::firstOrCreate(['cabinet_id' => $cabinet->id, 'slot_code' => 'H1'], ['status' => 'active']);

        $session = $service->saveSession($registrar, [
            'period_id' => $application->period_id, 'title' => 'Original documents', 'scheduled_date' => now('Asia/Manila')->toDateString(),
            'starts_at' => '08:00', 'ends_at' => '17:00', 'venue' => 'Registrar Office', 'document_type_ids' => $types,
        ]);
        $service->assign($registrar, $session->id, ['application_ids' => [$application->id]]);
        $checkin = EnrollmentPhysicalCheckin::where('application_id', $application->id)->firstOrFail();

        return $service->receive($registrar, $application->id, [
            'version' => $checkin->version, 'received_document_type_ids' => $types, 'cabinet_slot_id' => $slot->id, 'complete' => true,
        ]);
    }
}
