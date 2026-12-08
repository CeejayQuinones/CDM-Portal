<?php

namespace App\Services\Push;

use App\Jobs\SendPushNotification;
use App\Models\PushDeviceToken;
use App\Models\User;

/**
 * Sends short notices to a user's Android phones through Firebase Cloud Messaging.
 *
 * Nothing happens until FCM_PROJECT_ID and FCM_CREDENTIALS are configured, and a phone only gets
 * pushes while its owner is signed in to the app there. Students' "Document updates" and
 * "Appointment reminders" switches in Settings > Notifications are respected. Sending is queued,
 * so a slow or unreachable Firebase never delays the Registrar's request.
 */
class PushNotificationService
{
    public const DOCUMENT_UPDATES = 'document_updates';

    public const APPOINTMENT_REMINDERS = 'appointment_reminders';

    public function enabled(): bool
    {
        $credentials = (string) config('services.fcm.credentials');

        return filled(config('services.fcm.project_id')) && $credentials !== '' && is_readable($credentials);
    }

    public function register(User $user, string $token): void
    {
        // A phone that changes account moves its token to the newly signed-in user.
        PushDeviceToken::query()->updateOrCreate(['token' => $token], ['user_id' => $user->id, 'platform' => 'android', 'last_seen_at' => now()]);
    }

    public function unregister(User $user, string $token): void
    {
        PushDeviceToken::query()->where('user_id', $user->id)->where('token', $token)->delete();
    }

    /**
     * @param  array<string, string>  $data  e.g. ['route' => 'student-document-requests']
     */
    public function toUser(User|int|null $user, string $title, string $body, array $data = [], ?string $preference = null): void
    {
        $userId = $user instanceof User ? $user->id : $user;
        if ($userId === null || ! $this->enabled() || ! $this->wants($userId, $preference)) {
            return;
        }
        if (! PushDeviceToken::query()->where('user_id', $userId)->exists()) {
            return;
        }

        SendPushNotification::dispatch($userId, mb_substr($title, 0, 80), mb_substr($body, 0, 240), array_map('strval', $data))->afterCommit();
    }

    private function wants(int $userId, ?string $preference): bool
    {
        if ($preference === null) {
            return true;
        }
        $preferences = User::query()->with('student.settings')->find($userId)?->student?->settings?->notification_preferences ?? [];

        return ($preferences[$preference] ?? true) !== false;
    }
}
