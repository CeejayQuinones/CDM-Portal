<?php

namespace App\Jobs;

use App\Models\LegacyMigrationBatch;
use App\Models\User;
use App\Services\StudentRecords\LegacyMigrationCommitService;
use App\Services\StudentRecords\LegacyUploadService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Creates the official records of an approved batch through the resumable commit service.
 * Each 100-row chunk is its own transaction, so a stopped commit can simply be started again.
 */
class CommitLegacyMigrationBatch implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    /** Each job commits for about this long, then queues the next slice. */
    public const SLICE_SECONDS = 600;

    public function __construct(public int $batchId, public int $actorId) {}

    public function handle(LegacyMigrationCommitService $commits, LegacyUploadService $uploads): void
    {
        $batch = LegacyMigrationBatch::find($this->batchId);
        if (! $batch || $batch->job_state !== 'commit_queued') {
            return;
        }
        $batch->update(['job_state' => 'committing', 'job_error' => null]);
        try {
            $commits->commit($batch, User::findOrFail($this->actorId), self::SLICE_SECONDS);
            if ($batch->fresh()->status !== 'imported') {
                // Hand the rest to a fresh job so no single job runs long enough to be cut off.
                $batch->update(['job_state' => 'commit_queued']);
                self::dispatch($this->batchId, $this->actorId);

                return;
            }
            $batch->update(['job_state' => null]);
            if ($upload = $batch->upload) {
                $uploads->deleteFile($upload);
                $upload->update(['state' => 'imported', 'scan' => null]);
            }
        } catch (Throwable $exception) {
            $batch->update(['job_state' => 'failed', 'job_error' => LegacyMigrationJobError::message($exception)]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        LegacyMigrationBatch::whereKey($this->batchId)->whereIn('job_state', ['commit_queued', 'committing'])
            ->update(['job_state' => 'failed', 'job_error' => 'The import stopped before finishing. Completed chunks are saved; start the import again to continue.']);
    }
}
