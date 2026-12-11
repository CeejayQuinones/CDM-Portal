<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ClientPlatformAccessService;
use App\Services\PasswordResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** "Forgot password?" on the website sign-in page. See PasswordResetService for the rules. */
class PasswordResetController extends Controller
{
    public function __construct(
        private readonly PasswordResetService $resets,
        private readonly ClientPlatformAccessService $clientAccess,
    ) {}

    public function request(Request $request): JsonResponse
    {
        $client = $this->clientAccess->clientFrom($request);
        $data = $request->validate(['identifier' => ['required', 'string', 'max:255']]);
        $this->resets->request($data['identifier'], $client, (string) $request->ip());

        return response()->json([
            'success' => true,
            'message' => PasswordResetService::GENERIC_SENT,
            'data' => [
                'expires_in_minutes' => PasswordResetService::CODE_TTL_MINUTES,
                'resend_after_seconds' => PasswordResetService::RESEND_COOLDOWN_SECONDS,
            ],
        ], 202);
    }

    public function reset(Request $request): JsonResponse
    {
        $client = $this->clientAccess->clientFrom($request);
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);
        $this->resets->reset($data['identifier'], $data['code'], $data['password'], $client, (string) $request->ip());

        return response()->json(['success' => true, 'message' => 'Your password was changed. Sign in with your new password.']);
    }
}
