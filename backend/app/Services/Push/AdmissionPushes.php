<?php

namespace App\Services\Push;

use App\Models\Admission\AdmissionApplicant;
use App\Models\Admission\AdmissionExamResult;

/**
 * Admission updates on the applicant's phone. Applicant statuses and exam results change in several
 * services, so this listens to the models instead: every saved status change pushes once, after the
 * transaction commits (PushNotificationService dispatches after commit).
 */
class AdmissionPushes
{
    private const STATUS_MESSAGES = [
        AdmissionApplicant::UNDER_REVIEW => ['Admission application under review', 'The Registrar is now reviewing your admission application.'],
        AdmissionApplicant::ACCEPTED => ['Admission application accepted', 'Congratulations! Open CDM Portal to see your next step.'],
        AdmissionApplicant::REJECTED => ['Admission application update', 'Your admission application was not accepted. Open CDM Portal for the details.'],
        AdmissionApplicant::EXPIRED => ['Admission application expired', 'Your admission application has expired. Open CDM Portal for the details.'],
    ];

    public static function register(): void
    {
        AdmissionApplicant::updated(function (AdmissionApplicant $applicant): void {
            $message = self::STATUS_MESSAGES[$applicant->status] ?? null;
            if ($message && $applicant->wasChanged('status')) {
                app(PushNotificationService::class)->toUser($applicant->user_id, $message[0], $message[1], ['route' => 'admission']);
            }
        });

        AdmissionExamResult::saved(function (AdmissionExamResult $result): void {
            if ($result->official_status === 'published' && $result->wasChanged('official_status')) {
                $userId = $result->session()->with('applicant:id,user_id')->first()?->applicant?->user_id;
                app(PushNotificationService::class)->toUser($userId, 'Your admission exam result is out', 'Open CDM Portal to see your result.', ['route' => 'admission']);
            }
        });
    }
}
