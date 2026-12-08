<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ClientPlatformAccessService;
use App\Services\Monitoring\ErrorMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Website, Desktop and Android app report their own crashes here (services/errorReporting.js).
 * Open to signed-out pages too (the sign-in screen can fail), so it is tightly rate limited and only
 * counts into existing groups once 500 open errors are stored.
 */
class ClientErrorController extends Controller
{
    public function __construct(
        private readonly ErrorMonitor $monitor,
        private readonly ClientPlatformAccessService $clientAccess,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $client = $this->clientAccess->clientFrom($request);
        $report = $request->validate([
            'name' => ['nullable', 'string', 'max:190'],
            'message' => ['required', 'string', 'max:2000'],
            'stack' => ['nullable', 'string', 'max:8000'],
            'path' => ['nullable', 'string', 'max:500'],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);

        if (config('services.error_monitor.enabled')) {
            $userId = $request->user('sanctum')?->getAuthIdentifier();
            $this->monitor->recordClientError($client, $report, is_int($userId) ? $userId : null);
        }

        return response()->json(['success' => true, 'message' => 'Thanks, the error was reported.', 'data' => (object) []], 202);
    }
}
