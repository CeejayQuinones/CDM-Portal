<?php

namespace App\Jobs;

use App\Models\LegacyMigrationBatch;
use App\Services\StudentRecords\LegacyUploadService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Re-runs matching and preflight on an unapproved batch. Creates no student or grade records. */
class RecheckLegacyBatch implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public int $batchId) {}

    public function handle(LegacyUploadService $uploads): void
    {
        $batch = LegacyMigrationBatch::find($this->batchId);
        if (! $batch || $batch->job_state !== 'recheck_queued') {
            return;
        }
        $batch->update(['job_state' => 'rechecking', 'job_error' => null]);
        try {
            $uploads->recheck($batch);
            $batch->update(['job_state' => null]);
        } catch (Throwable $exception) {
            $batch->update(['job_state' => 'failed', 'job_error' => LegacyMigrationJobError::message($exception)]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        LegacyMigrationBatch::whereKey($this->batchId)->whereIn('job_state', ['recheck_queued', 'rechecking'])
            ->update(['job_state' => 'failed', 'job_error' => 'The re-check took too long or stopped. Try again.']);
    }
}
