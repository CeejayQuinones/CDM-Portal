<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\EnrollmentNotice;
use App\Services\Push\PushNotificationService;
use Illuminate\Notifications\Events\NotificationSent;

/** Every enrollment notice saved for the bell is also pushed to the user's Android phones. */
class PushInAppNotice
{
    public function __construct(private readonly PushNotificationService $push) {}

    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->notification instanceof EnrollmentNotice || ! $event->notifiable instanceof User) {
            return;
        }

        $this->push->toUser($event->notifiable, 'Enrollment update', $event->notification->message, ['route' => 'enrollment']);
    }
}
