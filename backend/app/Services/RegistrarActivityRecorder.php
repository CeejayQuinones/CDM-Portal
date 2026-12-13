<?php

namespace App\Services;

use App\Models\RegistrarActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RegistrarActivityRecorder
{
    private const SAFE_AUDIT_FIELDS = [
        'status', 'previous_status', 'old_status', 'new_status', 'period', 'category',
        'weight_percentage', 'version', 'max_score', 'display_order', 'grade_point',
        'remark', 'score', 'old', 'new', 'release_at', 'attempt_number', 'revision',
        'academic_year_id', 'semester_id', 'subject_id', 'section_subject_id',
        'professor_id', 'previous_professor_id', 'year_level', 'previous_year_level',
        'received_count', 'scope', 'format', 'extension_id',
    ];

    public function record(Request $request, User $actor, int $status, Carbon $startedAt): void
    {
        $route = $request->route();
        $pattern = $route?->uri() ?? $request->path();
        $module = $this->moduleFor($pattern);
        $method = strtoupper($request->method());
        $routeAction = $route?->getActionMethod() ?? strtolower($method);

        RegistrarActivityLog::query()->create([
            'actor_user_id' => $actor->id,
            'module' => $module,
            'action' => $routeAction,
            'method' => $method,
            'route_pattern' => Str::limit($pattern, 255, ''),
            'target' => $this->safeTargets($route?->parameters() ?? []),
            'changed_fields' => in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)
                ? $this->safeFieldNames($request->all()) : [],
            'audit_events' => $status < 400 && $method !== 'GET'
                ? $this->recentAuditEvents($module, $actor->id, $startedAt) : [],
            'response_status' => $status,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 255, ''),
            'occurred_at' => now(),
        ]);
    }

    public function moduleFor(string $path): string
    {
        $path = strtolower($path);

        return match (true) {
            str_contains($path, 'legacy-migration') => 'Legacy Migration',
            str_contains($path, 'registrar/dashboard') => 'Dashboard',
            str_contains($path, 'admission') => 'Admission',
            str_contains($path, 'enrollment'), str_contains($path, 'ovrf') => 'Enrollment',
            str_contains($path, 'grading'), str_contains($path, 'grade') => 'Grading',
            str_contains($path, 'professor'), str_contains($path, 'account') => 'Account Management',
            str_contains($path, 'campus-notice'), str_contains($path, 'portal-notice') => 'Campus Notices',
            str_contains($path, 'document-request'), str_contains($path, 'appointment'), str_contains($path, 'document-type') => 'Document Requests',
            str_contains($path, 'event') => 'Events',
            str_contains($path, 'student'), str_contains($path, 'record'), str_contains($path, 'physical'), str_contains($path, 'cabinet') => 'Student Records',
            str_contains($path, 'setting'), str_contains($path, 'password'), str_contains($path, 'device') => 'Settings',
            default => 'Other',
        };
    }

    private function safeTargets(array $parameters): array
    {
        $safe = [];
        foreach ($parameters as $key => $value) {
            if (! is_string($key)) {
                continue;
            }
            $identifier = $value instanceof \Illuminate\Database\Eloquent\Model ? $value->getKey() : $value;
            if ((is_int($identifier) || is_string($identifier)) && preg_match('/^(?:[0-9]{1,20}|[0-9a-f-]{36})$/i', (string) $identifier)) {
                $safe[$key] = (string) $identifier;
            }
        }

        return $safe;
    }

    private function safeFieldNames(array $input): array
    {
        $names = [];
        foreach (array_keys($input) as $name) {
            if (! is_string($name) || preg_match('/password|token|secret|otp|code|credential|authorization|file|image|photo/i', $name)) {
                continue;
            }
            $names[] = Str::limit($name, 80, '');
        }

        return array_slice($names, 0, 40);
    }

    private function recentAuditEvents(string $module, int $actorId, Carbon $startedAt): array
    {
        $table = match ($module) {
            'Admission' => 'admission_workflow_events',
            'Enrollment' => 'enrollment_workflow_events',
            'Grading' => 'grade_audit_events',
            'Account Management' => 'account_audit_events',
            'Campus Notices' => 'campus_notice_audit_events',
            'Events' => 'event_audit_events',
            'Student Records' => 'student_record_audit_events',
            default => null,
        };
        if ($table === null) {
            return [];
        }

        return DB::table($table)->where('actor_user_id', $actorId)
            ->where('created_at', '>=', $startedAt->copy()->startOfSecond())
            ->orderByDesc('id')->limit(10)->get(['id', 'action', 'metadata'])
            ->map(fn ($event) => [
                'id' => $event->id,
                'action' => $event->action,
                'changes' => $this->safeAuditMetadata(json_decode($event->metadata ?? '{}', true) ?: []),
            ])->all();
    }

    private function safeAuditMetadata(array $metadata, int $depth = 0): array
    {
        if ($depth > 2) {
            return [];
        }
        $safe = [];
        foreach ($metadata as $key => $value) {
            if (! is_string($key) || ! in_array($key, self::SAFE_AUDIT_FIELDS, true)) {
                continue;
            }
            if (is_array($value)) {
                $nested = $this->safeAuditMetadata($value, $depth + 1);
                if ($nested !== []) {
                    $safe[$key] = $nested;
                }
            } elseif (is_bool($value) || is_int($value) || is_float($value) || (is_string($value) && mb_strlen($value) <= 80)) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }
}
