<?php

namespace App\Console\Commands;

use App\Models\CampusNotice;
use App\Models\Enrollment\EnrollmentPeriod;
use App\Models\PushDeviceToken;
use App\Models\Role;
use App\Services\Push\PushNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Sends Registrar announcements (class suspensions included) and "enrollment is open" to phones,
 * each one once: when it is published, or when its scheduled start time arrives. Runs every minute
 * (routes/console.php); does nothing while push is off.
 */
class SendPushAnnouncements extends Command
{
    protected $signature = 'push:send-announcements';

    protected $description = 'Push newly visible announcements and newly opened enrollment periods to phones.';

    public function handle(PushNotificationService $push): int
    {
        if (! $push->enabled()) {
            return self::SUCCESS;
        }

        $sent = 0;
        $now = now();

        CampusNotice::query()
            ->where('status', CampusNotice::STATUS_PUBLISHED)->whereNull('push_sent_at')
            ->where(fn ($query) => $query->whereNull('publication_start_at')->orWhere('publication_start_at', '<=', $now))
            ->where(fn ($query) => $query->whereNull('publication_end_at')->orWhere('publication_end_at', '>', $now))
            ->orderBy('id')->get()
            ->each(function (CampusNotice $notice) use ($push, &$sent): void {
                // Claim the notice first so two overlapping runs can never push it twice.
                if (! CampusNotice::query()->whereKey($notice->id)->whereNull('push_sent_at')->update(['push_sent_at' => now()])) {
                    return;
                }
                $title = $notice->category === 'class_suspension' ? 'Class suspension: '.$notice->title : $notice->title;
                foreach ($this->recipients((array) $notice->audiences) as $userId => $role) {
                    $push->toUser($userId, Str::limit($title, 80), Str::limit((string) $notice->message, 180), ['route' => $role === Role::GUEST ? 'guest-dashboard' : 'student-dashboard']);
                    $sent++;
                }
            });

        EnrollmentPeriod::query()->with(['academicYear:id,school_year', 'semester:id,semester_name'])
            ->where('enabled', true)->whereNull('opening_push_sent_at')
            ->where('opens_at', '<=', $now)->where('closes_at', '>', $now)
            ->orderBy('id')->get()
            ->each(function (EnrollmentPeriod $period) use ($push, &$sent): void {
                if (! EnrollmentPeriod::query()->whereKey($period->id)->whereNull('opening_push_sent_at')->update(['opening_push_sent_at' => now()])) {
                    return;
                }
                $term = trim(($period->semester?->semester_name ?? '').' '.($period->academicYear?->school_year ?? ''));
                $closes = $period->closes_at->setTimezone('Asia/Manila')->format('F j, g:i A');
                foreach ($this->recipients([Role::STUDENT, Role::GUEST]) as $userId => $role) {
                    $push->toUser($userId, 'Enrollment is open'.($term !== '' ? ' for '.$term : ''), "Apply in CDM Portal before {$closes}.", ['route' => 'enrollment']);
                    $sent++;
                }
            });

        if ($sent > 0) {
            $this->info("Queued {$sent} push notification(s).");
        }

        return self::SUCCESS;
    }

    /**
     * Users with these roles who have the app with notifications on, as user id => role name.
     *
     * @param  array<int, string>  $roles
     * @return array<int, string>
     */
    private function recipients(array $roles): array
    {
        $roles = array_values(array_intersect($roles, [Role::STUDENT, Role::GUEST]));
        if ($roles === []) {
            return [];
        }

        return PushDeviceToken::query()
            ->join('users', 'users.id', '=', 'push_device_tokens.user_id')
            ->join('roles', 'roles.id', '=', 'users.role_id')
            ->whereIn('roles.role_name', $roles)
            ->where('users.status', 'active')
            ->distinct()->pluck('roles.role_name', 'push_device_tokens.user_id')->all();
    }
}
