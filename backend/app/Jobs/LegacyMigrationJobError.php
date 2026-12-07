<?php

namespace App\Jobs;

use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/** Turns a migration failure into a message safe to show the Registrar (never row data). */
final class LegacyMigrationJobError
{
    public static function message(Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            return mb_substr(collect($exception->errors())->flatten()->first() ?? 'A record no longer passes validation.', 0, 480);
        }
        if ($exception instanceof InvalidArgumentException) {
            return mb_substr($exception->getMessage(), 0, 480);
        }
        Log::error('Legacy migration job failed', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

        return 'The migration step stopped unexpectedly. Nothing from the unfinished step was saved; try again or contact the system administrator.';
    }
}
