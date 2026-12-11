<?php

namespace App\Services;

use App\Mail\PasswordResetCodeMail;
use App\Models\Role;
use App\Models\User;
use App\Support\ClientPlatform;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * "Forgot password?" on the website: a 6-digit code goes to the account's email on record, and the code
 * plus a new password resets it.
 *
 * - Only website-allowed accounts (Students, Professors, applicants) that are active can reset here.
 *   Registrar staff and administrators sign in on the desktop app and are reset by an administrator;
 *   a student account that was never activated uses "Activate student or alumni account" instead.
 * - The answer to a request never says whether an account exists, so the form cannot be used to find
 *   student numbers or emails.
 * - A reset signs the account out everywhere: sessions, fingerprint phones and unfinished sign-in codes.
 * - Codes live in the cache (database store), so this needs no table of its own.
 */
class PasswordResetService
{
    public const CODE_TTL_MINUTES = 10;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public const MAX_ATTEMPTS = 5;

    public const GENERIC_SENT = 'If the details match an active account, we sent a 6-digit code to the email address on record.';

    public const INVALID_CODE = 'The code is wrong or has expired. Request a new code and try again.';

    private const ROLES = [Role::STUDENT, Role::PROFESSOR, Role::GUEST];

    private const ACCOUNT_SEND_LIMIT = 5;

    private const IP_SEND_LIMIT = 60;

    private const IP_VERIFY_LIMIT = 120;

    private const DECAY_SECONDS = 600;

    public function __construct(
        private readonly AuthenticationService $authentication,
        private readonly LoginOtpService $loginOtp,
    ) {}

    /** Send a code when the identifier names an eligible account. The answer is the same either way. */
    public function request(string $identifier, string $client, string $ipAddress): void
    {
        $this->ensureWebsite($client);
        abort_unless($this->loginOtp->deliveryIsConfigured(), 503, 'Email delivery is not available right now. Please contact the Office of the Registrar.');
        $this->hitOrRefuse('password-reset:send:ip:'.hash('sha256', $ipAddress), self::IP_SEND_LIMIT, 'Too many password reset requests from this network. Please try again later.');

        $user = $this->eligibleUser($identifier);
        $email = $user ? $this->emailFor($user) : null;
        if ($user === null || $email === null) {
            return;
        }

        $accountKey = 'password-reset:send:account:'.$user->id;
        if (RateLimiter::tooManyAttempts($accountKey, self::ACCOUNT_SEND_LIMIT)) {
            return;
        }

        Cache::lock($this->lockKey($user), 10)->block(5, function () use ($user, $email, $accountKey): void {
            $entry = Cache::get($this->cacheKey($user));
            if (is_array($entry) && now()->timestamp < ($entry['resend_at'] ?? 0)) {
                return;
            }

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            Cache::put($this->cacheKey($user), [
                'hash' => Hash::make($code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES)->timestamp,
                'resend_at' => now()->addSeconds(self::RESEND_COOLDOWN_SECONDS)->timestamp,
            ], now()->addMinutes(self::CODE_TTL_MINUTES));
            RateLimiter::hit($accountKey, self::DECAY_SECONDS);

            try {
                Mail::to($email)->send(new PasswordResetCodeMail($code));
            } catch (\Throwable $exception) {
                Cache::forget($this->cacheKey($user));
                Log::warning('password_reset_delivery_failed', ['exception' => $exception::class]);
                abort(503, 'Email delivery is not available right now. Please try again later.');
            }
        });
    }

    /** Check the code and set the new password; on success the account is signed out everywhere. */
    public function reset(string $identifier, string $code, string $password, string $client, string $ipAddress): void
    {
        $this->ensureWebsite($client);
        $this->hitOrRefuse('password-reset:verify:ip:'.hash('sha256', $ipAddress), self::IP_VERIFY_LIMIT, 'Too many attempts from this network. Please try again later.');

        $user = $this->eligibleUser($identifier);
        if ($user === null) {
            throw ValidationException::withMessages(['code' => [self::INVALID_CODE]]);
        }

        $ok = Cache::lock($this->lockKey($user), 10)->block(5, function () use ($user, $code): bool {
            $entry = Cache::get($this->cacheKey($user));
            if (! is_array($entry) || now()->timestamp >= ($entry['expires_at'] ?? 0) || ($entry['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
                return false;
            }
            if (! Hash::check($code, $entry['hash'])) {
                $entry['attempts'] = ($entry['attempts'] ?? 0) + 1;
                $entry['attempts'] >= self::MAX_ATTEMPTS
                    ? Cache::forget($this->cacheKey($user))
                    : Cache::put($this->cacheKey($user), $entry, now()->setTimestamp($entry['expires_at']));

                return false;
            }
            Cache::forget($this->cacheKey($user));

            return true;
        });

        if (! $ok) {
            throw ValidationException::withMessages(['code' => [self::INVALID_CODE]]);
        }

        DB::transaction(function () use ($user, $password): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $locked->forceFill(['password' => Hash::make($password)])->save();
            $locked->tokens()->delete();
            TrustedDeviceService::revokeAll($locked);
            $locked->loginOtpChallenges()
                ->whereNull('consumed_at')
                ->whereNull('superseded_at')
                ->update(['superseded_at' => now()]);
        });
    }

    private function eligibleUser(string $identifier): ?User
    {
        $user = $this->authentication->findByIdentifier($identifier);

        return $user !== null && $user->status === 'active' && in_array($user->role?->role_name, self::ROLES, true) ? $user : null;
    }

    private function emailFor(User $user): ?string
    {
        $email = mb_strtolower(trim((string) $user->profile?->email));

        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    private function ensureWebsite(string $client): void
    {
        abort_unless($client === ClientPlatform::WEB, 403, 'Reset your password on the CDM Portal website.');
    }

    private function hitOrRefuse(string $key, int $limit, string $message): void
    {
        abort_if(RateLimiter::tooManyAttempts($key, $limit), 429, $message);
        RateLimiter::hit($key, self::DECAY_SECONDS);
    }

    private function cacheKey(User $user): string
    {
        return 'password-reset:code:'.$user->id;
    }

    private function lockKey(User $user): string
    {
        return 'password-reset:lock:'.$user->id;
    }
}
