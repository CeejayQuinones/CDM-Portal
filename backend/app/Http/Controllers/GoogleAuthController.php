<?php

namespace App\Http\Controllers;

use App\Exceptions\GoogleIdentityException;
use App\Http\Resources\AuthResource;
use App\Models\Role;
use App\Models\User;
use App\Services\AuthenticationService;
use App\Services\ClientPlatformAccessService;
use App\Services\GoogleIdentityService;
use App\Services\LoginOtpService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpFoundation\RedirectResponse;

class GoogleAuthController extends Controller
{
    // The Android app cannot receive a browser popup message, so Google's result returns to it
    // through this app link. Only a code that also matches the app's secret can be exchanged.
    public const MOBILE_RETURN_URL = 'edu.cdm.portal://google-auth';

    public function __construct(
        private readonly GoogleIdentityService $identities,
        private readonly ClientPlatformAccessService $clientAccess,
        private readonly LoginOtpService $loginOtp,
        private readonly AuthenticationService $authentication,
    ) {}

    public function redirect(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'client' => 'required|in:web,mobile',
            // base64url(SHA-256(verifier)): the app keeps the verifier and proves it on exchange.
            'challenge' => ['required_if:client,mobile', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{43}$/'],
        ]);
        $client = $validated['client'];
        $request->session()->put('google_auth_client', $client);
        $request->session()->put('google_auth_challenge', $client === 'mobile' ? $validated['challenge'] : null);

        return Socialite::driver('google')
            ->scopes(['openid', 'email'])
            ->with(['prompt' => 'select_account'])
            ->redirect();
    }

    public function callback(Request $request)
    {
        $client = (string) $request->session()->pull('google_auth_client', '');
        $challenge = $request->session()->pull('google_auth_challenge');
        try {
            if (! in_array($client, ['web', 'mobile'], true) || ($client === 'mobile' && ! is_string($challenge))) {
                throw new InvalidStateException;
            }
            $google = Socialite::driver('google')->user();
            $raw = $google->user;
            $user = $this->identities->authenticate(
                (string) $google->getId(),
                (string) $google->getEmail(),
                filter_var($raw['email_verified'] ?? false, FILTER_VALIDATE_BOOL),
                $client,
            );
            $code = Str::random(64);
            Cache::put('google-auth-handoff:'.hash('sha256', $code), ['user_id' => $user->id, 'client' => $client, 'challenge' => $client === 'mobile' ? $challenge : null], now()->addMinutes(2));
            Log::info('google_login_succeeded', ['user_id' => $user->id, 'client' => $client]);

            return $this->callbackResponse($client, $code, null);
        } catch (InvalidStateException) {
            Log::warning('google_login_failed', ['reason' => 'state_session_mismatch', 'client' => $client]);

            return $this->callbackResponse($client, null, 'The Google sign-in session expired. Please try again.', 401);
        } catch (GoogleIdentityException $exception) {
            Log::warning('google_login_failed', ['reason' => $exception->reason, 'client' => $client]);

            return $this->callbackResponse($client, null, $exception->getMessage(), 401);
        } catch (\Throwable $exception) {
            report($exception);
            Log::warning('google_login_failed', ['reason' => 'oauth_failure', 'client' => $client]);

            return $this->callbackResponse($client, null, 'Google sign-in could not be completed. Please try again.', 401);
        }
    }

    private function callbackResponse(string $client, ?string $code, ?string $error, int $status = 200)
    {
        if ($client === 'mobile') {
            $returnUrl = self::MOBILE_RETURN_URL.'?'.http_build_query(array_filter(['code' => $code, 'error' => $error]));

            return response()->view('auth.google-callback-app', ['returnUrl' => $returnUrl, 'error' => $error], $status);
        }

        return response()->view('auth.google-callback', ['code' => $code, 'error' => $error, 'origin' => config('app.frontend_url')], $status);
    }

    public function exchange(Request $request): JsonResponse
    {
        $client = $this->clientAccess->clientFrom($request);
        $validated = $request->validate([
            'code' => ['required', 'string', 'size:64'],
            'verifier' => ['nullable', 'string', 'min:43', 'max:128'],
        ]);
        $code = $validated['code'];
        $handoff = Cache::pull('google-auth-handoff:'.hash('sha256', $code));
        if (! is_array($handoff) || ! hash_equals((string) ($handoff['client'] ?? ''), $client)) {
            throw new AuthenticationException('The Google sign-in session expired. Please try again.');
        }
        // An app-link code is only usable by the app that started the sign-in.
        if (is_string($handoff['challenge'] ?? null)) {
            $proof = rtrim(strtr(base64_encode(hash('sha256', (string) ($validated['verifier'] ?? ''), true)), '+/', '-_'), '=');
            if (! hash_equals($handoff['challenge'], $proof)) {
                throw new AuthenticationException('The Google sign-in session expired. Please try again.');
            }
        }

        $user = User::query()->with(['role', 'profile'])->findOrFail($handoff['user_id']);
        $this->clientAccess->ensureUserMayUse($user, $client);
        if ($user->role?->role_name === Role::PROFESSOR) {
            $authenticated = $this->authentication->issueToken($user, $client);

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
        $challenge = $this->loginOtp->create($user, $client, (string) $request->ip());

        return response()->json([
            'success' => true,
            'message' => 'A verification code was sent to your registered email address.',
            'data' => $challenge,
        ], 202);
    }
}
