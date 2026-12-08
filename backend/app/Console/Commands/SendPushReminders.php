<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use App\Models\Enrollment\EnrollmentPhysicalCheckin;
use App\Services\Push\PushNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Phone reminders for Registrar appointments and original-document hand-in sessions: the evening
 * before, and again on the morning of the day (--today). Scheduled in routes/console.php; does
 * nothing while push is off.
 */
class SendPushReminders extends Command
{
    protected $signature = 'push:send-reminders
        {--today : Remind about today\'s appointments (the morning reminder)}
        {--date= : Remind about this date (Y-m-d) instead of tomorrow}';

    protected $description = 'Push reminders for tomorrow\'s (or today\'s) document claims and hand-in sessions.';

    public function handle(PushNotificationService $push): int
    {
        if (! $push->enabled()) {
            $this->info('Push notifications are not configured; nothing sent.');

            return self::SUCCESS;
        }

        $today = (bool) $this->option('today');
        $date = match (true) {
            (bool) $this->option('date') => CarbonImmutable::parse((string) $this->option('date')),
            $today => CarbonImmutable::now('Asia/Manila'),
            default => CarbonImmutable::now('Asia/Manila')->addDay(),
        };
        $when = $today ? 'today' : 'tomorrow';
        $day = $date->toDateString();
        $sent = 0;

        Appointment::query()->with(['student:id,user_id', 'documentRequest.documentType:id,document_name'])
            ->where('status', 'confirmed')->whereDate('appointment_date', $day)
            ->each(function (Appointment $appointment) use ($push, $date, $when, &$sent): void {
                $document = $appointment->documentRequest?->documentType?->document_name ?? 'document';
                $window = $appointment->service_window ? ' at '.$appointment->service_window : '';
                $push->toUser($appointment->student?->user_id, "Claim reminder: {$when}", "Bring your claim code to get your {$document} on {$date->format('l, F j')}{$window}.", ['route' => 'student-document-appointments'], PushNotificationService::APPOINTMENT_REMINDERS);
                $sent++;
            });

        EnrollmentPhysicalCheckin::query()->with(['application:id,owner_user_id', 'session'])
            ->whereNull('completed_at')
            ->whereHas('session', fn ($session) => $session->where('status', 'scheduled')->whereDate('scheduled_date', $day))
            ->each(function (EnrollmentPhysicalCheckin $checkin) use ($push, $date, $when, &$sent): void {
                $session = $checkin->session;
                $push->toUser($checkin->application?->owner_user_id, "Bring your original documents {$when}", "{$date->format('l, F j')}, ".CarbonImmutable::parse((string) $session->starts_at)->format('g:i A')." at {$session->venue}.", ['route' => 'enrollment'], PushNotificationService::APPOINTMENT_REMINDERS);
                $sent++;
            });

        $this->info("Queued {$sent} reminder(s) for {$day}.");

        return self::SUCCESS;
    }
}
