<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ErrorEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin "System health": errors recorded by the built-in monitor, newest first. */
class SystemHealthController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'in:open,resolved,all'],
            'source' => ['nullable', 'in:server,web,desktop,mobile'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $status = $validated['status'] ?? 'open';

        $events = ErrorEvent::query()
            ->when($status === 'open', fn ($query) => $query->whereNull('resolved_at'))
            ->when($status === 'resolved', fn ($query) => $query->whereNotNull('resolved_at'))
            ->when($validated['source'] ?? null, fn ($query, string $source) => $query->where('source', $source))
            ->orderByDesc('last_seen_at')
            ->paginate(25);

        $since = now()->subDay();

        return response()->json([
            'success' => true,
            'message' => 'Errors retrieved.',
            'data' => [
                'summary' => [
                    'open' => ErrorEvent::query()->whereNull('resolved_at')->count(),
                    'new_today' => ErrorEvent::query()->where('first_seen_at', '>=', $since)->count(),
                    'seen_today' => ErrorEvent::query()->where('last_seen_at', '>=', $since)->count(),
                    'by_source' => ErrorEvent::query()->whereNull('resolved_at')->selectRaw('source, count(*) as total')->groupBy('source')->pluck('total', 'source'),
                ],
                'items' => collect($events->items())->map(fn (ErrorEvent $event) => $this->present($event))->values(),
                'meta' => ['current_page' => $events->currentPage(), 'last_page' => $events->lastPage(), 'total' => $events->total()],
            ],
        ]);
    }

    public function resolve(Request $request, ErrorEvent $event): JsonResponse
    {
        $event->forceFill(['resolved_at' => now(), 'resolved_by' => $request->user()->id])->save();

        return response()->json(['success' => true, 'message' => 'Marked as fixed. You will be told if it happens again.', 'data' => $this->present($event)]);
    }

    public function reopen(ErrorEvent $event): JsonResponse
    {
        $event->forceFill(['resolved_at' => null, 'resolved_by' => null])->save();

        return response()->json(['success' => true, 'message' => 'Reopened.', 'data' => $this->present($event)]);
    }

    /** @return array<string, mixed> */
    private function present(ErrorEvent $event): array
    {
        return [
            'id' => $event->id,
            'source' => $event->source,
            'kind' => $event->kind,
            'message' => $event->message,
            'location' => $event->location,
            'path' => $event->path,
            'app_version' => $event->app_version,
            'trace' => $event->trace,
            'occurrences' => $event->occurrences,
            'affected_users' => $event->affected_users,
            'first_seen_at' => $event->first_seen_at->toIso8601String(),
            'last_seen_at' => $event->last_seen_at->toIso8601String(),
            'resolved_at' => $event->resolved_at?->toIso8601String(),
        ];
    }
}
