<?php

namespace App\Services\Monitoring;

use App\Mail\NewErrorAlertMail;
use App\Models\ErrorEvent;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Built-in error monitoring. Server exceptions (bootstrap/app.php) and errors reported by the
 * Website, Desktop and Android app (ClientErrorController) are grouped by fingerprint and counted.
 * Admins see them on the System health page and get one e-mail the first time a new kind of error
 * appears (or a resolved one comes back). Nothing is sent to a third party.
 *
 * Messages are scrubbed: SQL is stored without its values, and e-mail addresses, long numbers,
 * tokens and query strings are masked, so student data does not end up in the error log.
 */
class ErrorMonitor
{
    public const MAX_OPEN_EVENTS = 500;

    private const MAX_ALERTS_PER_HOUR = 10;

    private static bool $recording = false;

    public function recordServerException(Throwable $exception, ?int $userId = null, ?string $path = null): void
    {
        $message = $exception instanceof QueryException
            ? 'SQL error '.$exception->getCode().' in: '.$exception->getSql()
            : $exception->getMessage();
        $location = $this->relativePath($exception->getFile()).':'.$exception->getLine();

        $this->record([
            'source' => 'server',
            'kind' => $exception::class,
            'message' => $message,
            'location' => $location,
            'path' => $path,
            'trace' => $this->serverTrace($exception),
            'fingerprint_basis' => $exception::class.'|'.$location,
        ], $userId);
    }

    /** @param array{name?: string|null, message?: string|null, stack?: string|null, path?: string|null, app_version?: string|null} $report */
    public function recordClientError(string $client, array $report, ?int $userId = null): void
    {
        $stack = $this->scrub((string) ($report['stack'] ?? ''), 4000);
        $firstFrame = collect(preg_split('/\R/', $stack) ?: [])->map(fn (string $line): string => trim($line))
            ->first(fn (string $line): bool => str_starts_with($line, 'at ') || str_contains($line, '.js'));
        $message = (string) ($report['message'] ?? '');

        $this->record([
            'source' => $client,
            'kind' => mb_substr(trim((string) ($report['name'] ?? '')) ?: 'Error', 0, 190),
            'message' => $message,
            'location' => $firstFrame ? mb_substr(preg_replace('/\?[^\s:)]*/', '', $firstFrame) ?? '', 0, 255) : null,
            'path' => $report['path'] ?? null,
            'app_version' => isset($report['app_version']) ? mb_substr((string) $report['app_version'], 0, 40) : null,
            'trace' => $stack !== '' ? $stack : null,
            // Asset hashes change on every build; group by the message shape and the code location.
            'fingerprint_basis' => $client.'|'.($report['name'] ?? '').'|'.$this->normalise($message).'|'.preg_replace('/-[A-Za-z0-9_]{6,}\.js/', '.js', (string) $firstFrame),
        ], $userId);
    }

    /** @param array<string, string|null> $event */
    private function record(array $event, ?int $userId): void
    {
        // An error while recording an error must never take the request down or loop.
        if (self::$recording) {
            return;
        }
        self::$recording = true;

        try {
            $fingerprint = sha1($event['fingerprint_basis']);
            $message = $this->scrub($event['message'] ?? '', 1000);
            $path = $event['path'] ? mb_substr($this->scrub(strtok($event['path'], '?') ?: '', 255), 0, 255) : null;
            $alert = false;

            $saved = DB::transaction(function () use ($fingerprint, $event, $message, $path, $userId, &$alert): ?ErrorEvent {
                $existing = ErrorEvent::query()->where('fingerprint', $fingerprint)->lockForUpdate()->first();
                if ($existing === null) {
                    if (ErrorEvent::query()->whereNull('resolved_at')->count() >= self::MAX_OPEN_EVENTS) {
                        return null;
                    }
                    $alert = true;

                    return ErrorEvent::query()->create([
                        'fingerprint' => $fingerprint,
                        'source' => $event['source'],
                        'kind' => mb_substr((string) $event['kind'], 0, 190),
                        'message' => $message !== '' ? $message : '(no message)',
                        'location' => $event['location'] ? mb_substr($event['location'], 0, 255) : null,
                        'path' => $path,
                        'app_version' => $event['app_version'] ?? null,
                        'trace' => $event['trace'] ? $this->scrub($event['trace'], 8000) : null,
                        'occurrences' => 1,
                        'affected_users' => $userId ? 1 : 0,
                        'recent_user_ids' => $userId ? [$userId] : [],
                        'first_seen_at' => now(),
                        'last_seen_at' => now(),
                    ]);
                }

                $recent = $existing->recent_user_ids ?? [];
                $newUser = $userId !== null && ! in_array($userId, $recent, true);
                // A resolved error that comes back is open again and alerts again.
                $alert = $existing->resolved_at !== null;
                $existing->forceFill([
                    'occurrences' => $existing->occurrences + 1,
                    'affected_users' => $existing->affected_users + ($newUser ? 1 : 0),
                    'recent_user_ids' => $newUser ? array_slice([...$recent, $userId], -50) : $recent,
                    'last_seen_at' => now(),
                    'path' => $path ?? $existing->path,
                    'app_version' => $event['app_version'] ?? $existing->app_version,
                    'resolved_at' => null,
                    'resolved_by' => null,
                ])->save();

                return $existing;
            });

            if ($saved && $alert) {
                $this->alertAdmins($saved);
            }
        } catch (Throwable) {
            // The database itself may be what failed; the normal log still has the exception.
        } finally {
            self::$recording = false;
        }
    }

    private function alertAdmins(ErrorEvent $event): void
    {
        $hourKey = 'error-monitor-alerts|'.now()->format('YmdH');
        Cache::add($hourKey, 0, now()->addHours(2));
        if (Cache::increment($hourKey) > self::MAX_ALERTS_PER_HOUR) {
            return;
        }

        $emails = User::query()->where('status', 'active')
            ->whereHas('role', fn ($role) => $role->where('role_name', Role::ADMIN))
            ->with('profile:id,user_id,email')->get()
            ->map(fn (User $admin) => $admin->profile?->email)->filter()->unique()->values();
        if ($emails->isEmpty()) {
            return;
        }

        Mail::to($emails->all())->queue(new NewErrorAlertMail($event->id, $event->source, $event->kind, $event->message, $event->location, $event->path));
    }

    /** Mask personal data and secrets that error messages often carry. */
    public function scrub(string $text, int $limit): string
    {
        $patterns = [
            '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i' => '[email]',
            '/\b(?:Bearer|token|key|password|secret)\s*[:=]?\s*[^\s,;]{6,}/i' => '[secret]',
            '/\b[A-Za-z0-9_\-]{32,}\b/' => '[token]',
            '/\?[^\s"\']+/' => '?[query]',
            '/\d{4,}/' => '[number]',
        ];
        $clean = preg_replace(array_keys($patterns), array_values($patterns), $text) ?? '';

        return mb_substr(trim($clean), 0, $limit);
    }

    private function normalise(string $message): string
    {
        return mb_substr(preg_replace(['/\d+/', '/"[^"]*"|\'[^\']*\'/'], ['#', '"…"'], $message) ?? '', 0, 300);
    }

    private function serverTrace(Throwable $exception): string
    {
        return collect($exception->getTrace())->take(20)->map(function (array $frame, int $index): string {
            $where = isset($frame['file']) ? $this->relativePath($frame['file']).':'.($frame['line'] ?? '?') : '[internal]';

            return "#{$index} {$where} ".($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? '').'()';
        })->implode("\n");
    }

    private function relativePath(string $file): string
    {
        return ltrim(str_replace([base_path(), '\\'], ['', '/'], $file), '/');
    }
}
