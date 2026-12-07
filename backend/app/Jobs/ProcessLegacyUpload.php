<?php

namespace App\Jobs;

use App\Models\LegacyMigrationUpload;
use App\Services\StudentRecords\LegacyUploadService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Converts, stages, matches and preflights an upload. Creates no student or grade records. */
class ProcessLegacyUpload implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public int $uploadId) {}

    public function handle(LegacyUploadService $uploads): void
    {
        $upload = LegacyMigrationUpload::find($this->uploadId);
        if (! $upload || $upload->state !== 'queued') {
            return;
        }
        try {
            $uploads->process($upload);
        } catch (Throwable $exception) {
            $upload->update(['state' => 'failed', 'error' => LegacyMigrationJobError::message($exception)]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        LegacyMigrationUpload::whereKey($this->uploadId)->whereIn('state', ['queued', 'processing'])
            ->update(['state' => 'failed', 'error' => 'Checking the records took too long or stopped. Discard this check and try again.']);
    }
}
