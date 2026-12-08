<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use App\Models\Enrollment\EnrollmentPhysicalCheckin;
use App\Services\Push\PushNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Evening reminders on the user's phone for tomorrow's Registrar appointments and original-document
 * hand-in sessions. Scheduled once a day (routes/console.php); does nothing while push is off.
 */
class SendPushReminders extends Command
{
    protected $signature = 'push:send-reminders {--date= : Remind about this date (Y-m-d) instead of tomorrow}';

    protected $description = 'Push reminders for tomorrow\'s document claims and hand-in sessions.';

    public function handle(PushNotificationService $push): int
    {
        if (! $push->enabled()) {
            $this->info('Push notifications are not configured; nothing sent.');

            return self::SUCCESS;
        }

        $date = $this->option('date')
            ? CarbonImmutable::parse((string) $this->option('date'))
            : CarbonImmutable::now('Asia/Manila')->addDay();
        $day = $date->toDateString();
        $sent = 0;

        Appointment::query()->with(['student:id,user_id', 'documentRequest.documentType:id,document_name'])
            ->where('status', 'confirmed')->whereDate('appointment_date', $day)
            ->each(function (Appointment $appointment) use ($push, $date, &$sent): void {
                $document = $appointment->documentRequest?->documentType?->document_name ?? 'document';
                $window = $appointment->service_window ? ' at '.$appointment->service_window : '';
                $push->toUser($appointment->student?->user_id, 'Claim reminder: tomorrow', "Bring your claim code to get your {$document} on {$date->format('l, F j')}{$window}.", ['route' => 'student-document-appointments'], PushNotificationService::APPOINTMENT_REMINDERS);
                $sent++;
            });

        EnrollmentPhysicalCheckin::query()->with(['application:id,owner_user_id', 'session'])
            ->whereNull('completed_at')
            ->whereHas('session', fn ($session) => $session->where('status', 'scheduled')->whereDate('scheduled_date', $day))
            ->each(function (EnrollmentPhysicalCheckin $checkin) use ($push, $date, &$sent): void {
                $session = $checkin->session;
                $push->toUser($checkin->application?->owner_user_id, 'Bring your original documents tomorrow', "{$date->format('l, F j')}, ".CarbonImmutable::parse((string) $session->starts_at)->format('g:i A')." at {$session->venue}.", ['route' => 'enrollment'], PushNotificationService::APPOINTMENT_REMINDERS);
                $sent++;
            });

        $this->info("Queued {$sent} reminder(s) for {$day}.");

        return self::SUCCESS;
    }
}
