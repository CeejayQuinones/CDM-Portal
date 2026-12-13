<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RegistrarActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RegistrarActivityLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'module' => ['nullable', 'string', 'max:80'],
            'actor_user_id' => ['nullable', 'integer', 'min:1'],
            'method' => ['nullable', 'in:GET,POST,PUT,PATCH,DELETE'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = RegistrarActivityLog::query()->with('actor.profile');
        if (! empty($filters['module'])) {
            $query->where('module', $filters['module']);
        }
        if (! empty($filters['actor_user_id'])) {
            $query->where('actor_user_id', $filters['actor_user_id']);
        }
        if (! empty($filters['method'])) {
            $query->where('method', $filters['method']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('occurred_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('occurred_at', '<=', $filters['to']);
        }

        $logs = $query->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 25));
        $logs->getCollection()->transform(static function (RegistrarActivityLog $log): array {
            $profile = $log->actor?->profile;
            $name = trim(implode(' ', array_filter([$profile?->first_name, $profile?->last_name])));

            return [
                'id' => $log->id,
                'occurred_at' => $log->occurred_at,
                'actor' => ['id' => $log->actor_user_id, 'name' => $name ?: $log->actor?->username],
                'module' => $log->module,
                'action' => $log->action,
                'method' => $log->method,
                'route_pattern' => $log->route_pattern,
                'target' => $log->target ?? [],
                'changed_fields' => $log->changed_fields ?? [],
                'audit_events' => $log->audit_events ?? [],
                'response_status' => $log->response_status,
                'ip_address' => $log->ip_address,
                'user_agent' => $log->user_agent,
            ];
        });

        return response()->json(['data' => $logs])->header('Cache-Control', 'private, no-store');
    }
}
