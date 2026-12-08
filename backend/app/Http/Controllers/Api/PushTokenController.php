<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ClientPlatformAccessService;
use App\Services\Push\PushNotificationService;
use App\Support\ClientPlatform;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The Android app registers its Firebase token after sign-in and removes it when signing out. */
class PushTokenController extends Controller
{
    public function __construct(
        private readonly PushNotificationService $push,
        private readonly ClientPlatformAccessService $clientAccess,
    ) {}

    public function store(Request $request): JsonResponse
    {
        abort_unless($this->clientAccess->clientFrom($request) === ClientPlatform::MOBILE, 403, 'Push notifications are available only in the Android app.');
        $validated = $request->validate(['token' => ['required', 'string', 'max:255']]);
        /** @var User $user */
        $user = $request->user();
        $this->push->register($user, $validated['token']);

        return response()->json(['success' => true, 'message' => 'Push notifications are on for this phone.', 'data' => ['enabled' => $this->push->enabled()]]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['token' => ['required', 'string', 'max:255']]);
        /** @var User $user */
        $user = $request->user();
        $this->push->unregister($user, $validated['token']);

        return response()->json(['success' => true, 'message' => 'Push notifications are off for this phone.', 'data' => (object) []]);
    }
}
