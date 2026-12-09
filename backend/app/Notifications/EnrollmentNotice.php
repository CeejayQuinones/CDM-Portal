<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * An account notice for the website bell (Students and Professors), also pushed to Android phones.
 * Most come from enrollment; grading returns use module "grading".
 */
class EnrollmentNotice extends Notification
{
    public function __construct(public string $event, public string $message, public int $referenceId, public string $module = 'enrollment') {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['module' => $this->module, 'event' => $this->event, 'message' => $this->message, 'reference_id' => $this->referenceId];
    }
}
