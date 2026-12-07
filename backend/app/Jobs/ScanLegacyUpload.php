<?php

namespace App\Jobs;

use App\Models\LegacyMigrationUpload;
use App\Services\StudentRecords\LegacyUploadService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ScanLegacyUpload implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $uploadId) {}

    public function handle(LegacyUploadService $uploads): void
    {
        $upload = LegacyMigrationUpload::find($this->uploadId);
        if (! $upload || $upload->state !== 'uploaded') {
            return;
        }
        try {
            $uploads->scan($upload);
        } catch (Throwable $exception) {
            $upload->update(['state' => 'failed', 'error' => LegacyMigrationJobError::message($exception)]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        LegacyMigrationUpload::whereKey($this->uploadId)->whereIn('state', ['uploaded', 'scanning'])
            ->update(['state' => 'failed', 'error' => 'Reading the file took too long or stopped. Upload a smaller export or try again.']);
    }
}
