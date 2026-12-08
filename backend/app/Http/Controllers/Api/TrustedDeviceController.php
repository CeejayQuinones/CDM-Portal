<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuthResource;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\ClientPlatformAccessService;
use App\Services\TrustedDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Fingerprint sign-in: trust this phone, sign in with it, list and remove trusted phones. */
class TrustedDeviceController extends Controller
{
    public function __construct(
        private readonly TrustedDeviceService $devices,
        private readonly ClientPlatformAccessService $clientAccess,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'success' => true,
            'message' => 'Trusted phones retrieved.',
            'data' => $this->devices->list($user)->map(fn (TrustedDevice $device) => $this->present($device))->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate(['name' => ['nullable', 'string', 'max:80']]);
        $registered = $this->devices->register($user, (string) ($validated['name'] ?? ''), $this->clientAccess->clientFrom($request));

        return response()->json([
            'success' => true,
            'message' => 'Fingerprint sign-in is on for this phone.',
            'data' => [
                'device' => $this->present($registered['device']),
                // Shown once; the app keeps it in the phone's secure storage.
                'device_key' => $registered['device_key'],
            ],
        ], 201);
    }

    public function destroy(Request $request, string $device): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->devices->revoke($user, $device);

        return response()->json(['success' => true, 'message' => 'The phone was removed.', 'data' => (object) []]);
    }

    public function signIn(Request $request): JsonResponse
    {
        $validated = $request->validate(['device_key' => ['required', 'string', 'max:200']]);
        $authenticated = $this->devices->signIn(
            $validated['device_key'],
            $this->clientAccess->clientFrom($request),
            (string) $request->ip(),
        );

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data' => [
                'user' => new AuthResource($authenticated['user']),
                'token' => $authenticated['token'],
                'token_type' => 'Bearer',
                'idle_timeout_minutes' => $authenticated['idle_timeout_minutes'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function present(TrustedDevice $device): array
    {
        return [
            'id' => $device->public_id,
            'name' => $device->name,
            'created_at' => $device->created_at?->toIso8601String(),
            'last_used_at' => $device->last_used_at?->toIso8601String(),
            'expires_at' => $device->expires_at->toIso8601String(),
        ];
    }
}
