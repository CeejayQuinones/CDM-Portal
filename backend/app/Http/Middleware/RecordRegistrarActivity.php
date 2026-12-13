<?php

namespace App\Http\Middleware;

use App\Models\Role;
use App\Services\RegistrarActivityRecorder;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class RecordRegistrarActivity
{
    public function __construct(private readonly RegistrarActivityRecorder $recorder) {}

    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        if ($actor?->role?->role_name !== Role::REGISTRAR_STAFF || $request->is('api/registrar/activity-logs*')) {
            return $next($request);
        }

        $startedAt = now();
        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $status = match (true) {
                $exception instanceof HttpResponseException => $exception->getResponse()->getStatusCode(),
                $exception instanceof ValidationException => $exception->status,
                $exception instanceof AuthorizationException => $exception->status() ?? 403,
                $exception instanceof AuthenticationException => 401,
                $exception instanceof ModelNotFoundException => 404,
                $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
                default => 500,
            };
            $this->recordSafely($request, $actor, $status, $startedAt);
            throw $exception;
        }

        $this->recordSafely($request, $actor, $response->getStatusCode(), $startedAt);

        return $response;
    }

    private function recordSafely(Request $request, $actor, int $status, Carbon $startedAt): void
    {
        try {
            $this->recorder->record($request, $actor, $status, $startedAt);
        } catch (Throwable $exception) {
            // An audit write must never turn a committed Registrar action into a misleading error response.
            Log::error('Registrar activity log could not be recorded.', ['exception' => $exception]);
        }
    }
}
