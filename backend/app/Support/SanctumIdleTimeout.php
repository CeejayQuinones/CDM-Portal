<?php

namespace App\Support;

use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Website sign-ins end after a period without use, so a browser left signed in
 * does not stay signed in for the token's whole lifetime. Desktop tokens keep
 * only the absolute SANCTUM_TOKEN_EXPIRATION limit.
 */
final class SanctumIdleTimeout
{
    public static function minutes(): int
    {
        $value = config('sanctum.web_idle_timeout', 60);
        $minutes = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($minutes === false) {
            throw new InvalidArgumentException('SANCTUM_WEB_IDLE_TIMEOUT must be a positive integer number of minutes.');
        }

        return $minutes;
    }

    /** The idle limit for a token issued to this client, or null when none applies. */
    public static function minutesFor(string $client): ?int
    {
        return $client === ClientPlatform::WEB ? self::minutes() : null;
    }

    public static function appliesTo(PersonalAccessToken $token): bool
    {
        return in_array(ClientPlatform::ability(ClientPlatform::WEB), (array) $token->abilities, true);
    }

    public static function isIdle(PersonalAccessToken $token): bool
    {
        if (! self::appliesTo($token)) {
            return false;
        }
        $lastUse = $token->last_used_at ?? $token->created_at;

        return $lastUse === null || $lastUse->lte(now()->subMinutes(self::minutes()));
    }
}
