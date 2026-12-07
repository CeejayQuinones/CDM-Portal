<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class LegacyMigrationBatch extends Model
{
    protected $fillable = ['entity', 'source_sha256', 'operator_reference', 'row_count', 'status', 'approved_by', 'approved_at', 'approval_reference', 'backup_reference',
        'job_state', 'job_error', 'committed_by', 'committed_at'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'committed_at' => 'datetime'];
    }

    public function upload(): HasOne
    {
        return $this->hasOne(LegacyMigrationUpload::class, 'batch_id');
    }

    public function rows(): HasMany
    {
        return $this->hasMany(LegacyMigrationRow::class, 'batch_id');
    }
}
