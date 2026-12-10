<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\EnrollmentNotice;
use App\Services\ClientPlatformAccessService;
use App\Services\Push\PushNotificationService;
use App\Support\ClientPlatform;
use Illuminate\Notifications\Events\NotificationSent;

/**
 * Every notice saved for the bell (enrollment and grading) is also pushed to the user's Android phones,
 * but only for roles that may use the Android app: professors are website-only, so a phone they once
 * signed in on gets nothing.
 */
class PushInAppNotice
{
    public function __construct(
        private readonly PushNotificationService $push,
        private readonly ClientPlatformAccessService $clients,
    ) {}

    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->notification instanceof EnrollmentNotice || ! $event->notifiable instanceof User) {
            return;
        }

        $role = $event->notifiable->loadMissing('role')->role?->role_name;
        if ($role === null || ! in_array(ClientPlatform::MOBILE, $this->clients->allowedClientsForRole($role), true)) {
            return;
        }

        $grading = $event->notification->module === 'grading';
        $title = match ($event->notification->event) {
            'grade_sheet_returned' => 'Grades returned',
            'midterm_returned' => 'Midterm grades returned',
            default => 'Enrollment update',
        };

        $this->push->toUser($event->notifiable, $title, $event->notification->message, ['route' => $grading ? 'grading' : 'enrollment']);
    }
}
