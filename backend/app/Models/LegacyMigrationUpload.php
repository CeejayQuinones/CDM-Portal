<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegacyMigrationUpload extends Model
{
    /** Background work is running or waiting for the queue worker. */
    public const BUSY_STATES = ['uploaded', 'scanning', 'queued', 'processing'];

    protected $fillable = [
        'uuid', 'uploaded_by', 'entity', 'original_name', 'original_sha256', 'extension', 'storage_path',
        'row_count', 'skipped_count', 'scan', 'settings', 'state', 'error', 'batch_id',
    ];

    protected function casts(): array
    {
        return ['scan' => 'encrypted:array', 'settings' => 'array'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(LegacyMigrationBatch::class, 'batch_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
