<?php

namespace App\Services;

use App\Exceptions\ClientPlatformException;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Support\ClientPlatform;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fingerprint sign-in for the Android app.
 *
 * After a normal, fully verified sign-in the app asks for a device key. The phone stores it in its
 * secure storage and hands it back only after the owner's fingerprint (or face) unlock succeeds;
 * the fingerprint itself never leaves the phone. The key stands in for "password + email code":
 * it proves this phone, and the phone's biometric check proves its owner.
 *
 * Keys are revoked when the password changes, the account is reset or (de)activated, the role
 * changes at enrollment, the user removes the phone, or the phone is unused for IDLE_DAYS.
 */
class TrustedDeviceService
{
    public const IDLE_DAYS = 90;

    public const MAX_ACTIVE_PER_USER = 5;

    private const INVALID_MESSAGE = 'Fingerprint sign-in is no longer set up for this phone. Sign in with your password.';

    public function __construct(private readonly AuthenticationService $authentication) {}

    /** @return array{device: TrustedDevice, device_key: string} */
    public function register(User $user, string $name, string $client): array
    {
        $this->ensureMobile($client);

        return DB::transaction(function () use ($user, $name, $client): array {
            // Keep the newest few phones; the oldest are dropped so the list cannot grow forever.
            $user->trustedDevices()->active()->orderByDesc('id')
                ->skip(self::MAX_ACTIVE_PER_USER - 1)->take(PHP_INT_MAX)->get()
                ->each(fn (TrustedDevice $device) => $device->forceFill(['revoked_at' => now()])->save());

            $secret = Str::random(64);
            $device = $user->trustedDevices()->create([
                'public_id' => (string) Str::uuid(),
                'name' => Str::limit(trim($name) !== '' ? trim($name) : 'Android phone', 80, ''),
                'client' => $client,
                'secret_hash' => hash('sha256', $secret),
                'expires_at' => now()->addDays(self::IDLE_DAYS),
            ]);

            return ['device' => $device, 'device_key' => $device->public_id.'.'.$secret];
        });
    }

    /** @return array{user: User, token: string, idle_timeout_minutes: int|null} */
    public function signIn(string $deviceKey, string $client, string $ip): array
    {
        $this->ensureMobile($client);
        [$publicId, $secret] = array_pad(explode('.', $deviceKey, 2), 2, '');

        if (! Str::isUuid($publicId) || strlen($secret) !== 64) {
            throw new AuthenticationException(self::INVALID_MESSAGE);
        }

        // Returns null (and keeps the revocation) when the key is refused; the exception comes after
        // the transaction so its writes are not rolled back.
        $authenticated = DB::transaction(function () use ($publicId, $secret, $client, $ip): ?array {
            $device = TrustedDevice::query()->with('user.role')->where('public_id', $publicId)->lockForUpdate()->first();

            if ($device === null
                || $device->revoked_at !== null
                || $device->expires_at->isPast()
                || $device->client !== $client
                || ! hash_equals($device->secret_hash, hash('sha256', $secret))) {
                return null;
            }

            if ($device->user->status !== 'active') {
                $device->forceFill(['revoked_at' => now()])->save();

                return null;
            }

            $device->forceFill([
                'last_used_at' => now(),
                'last_used_ip' => $ip,
                'expires_at' => now()->addDays(self::IDLE_DAYS),
            ])->save();

            return $this->authentication->issueToken($device->user, $client);
        });

        return $authenticated ?? throw new AuthenticationException(self::INVALID_MESSAGE);
    }

    /** @return Collection<int, TrustedDevice> */
    public function list(User $user): Collection
    {
        return $user->trustedDevices()->active()->orderByDesc('last_used_at')->orderByDesc('id')->get();
    }

    public function revoke(User $user, string $publicId): void
    {
        $user->trustedDevices()->whereNull('revoked_at')->where('public_id', $publicId)
            ->update(['revoked_at' => now()]);
    }

    public static function revokeAll(User $user): void
    {
        $user->trustedDevices()->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    private function ensureMobile(string $client): void
    {
        if ($client !== ClientPlatform::MOBILE) {
            throw new ClientPlatformException(403, 'Fingerprint sign-in is available only in the CDM Portal Android app.');
        }
    }
}
