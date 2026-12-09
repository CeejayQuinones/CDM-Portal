<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\EnrollmentNotice;
use App\Services\Push\PushNotificationService;
use Illuminate\Notifications\Events\NotificationSent;

/** Every notice saved for the bell (enrollment and grading) is also pushed to the user's Android phones. */
class PushInAppNotice
{
    public function __construct(private readonly PushNotificationService $push) {}

    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->notification instanceof EnrollmentNotice || ! $event->notifiable instanceof User) {
            return;
        }

        $grading = $event->notification->module === 'grading';
        $title = match ($event->notification->event) {
            'grade_sheet_returned' => 'Final grades returned',
            'midterm_returned' => 'Midterm grades returned',
            default => 'Enrollment update',
        };

        $this->push->toUser($event->notifiable, $title, $event->notification->message, ['route' => $grading ? 'grading' : 'enrollment']);
    }
}
