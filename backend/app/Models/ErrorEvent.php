<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $fingerprint
 * @property string $source
 * @property string $kind
 * @property string $message
 * @property string|null $location
 * @property string|null $path
 * @property string|null $app_version
 * @property string|null $trace
 * @property int $occurrences
 * @property int $affected_users
 * @property list<int>|null $recent_user_ids
 * @property \Illuminate\Support\Carbon $first_seen_at
 * @property \Illuminate\Support\Carbon $last_seen_at
 * @property \Illuminate\Support\Carbon|null $resolved_at
 * @property int|null $resolved_by
 */
class ErrorEvent extends Model
{
    protected $fillable = [
        'fingerprint', 'source', 'kind', 'message', 'location', 'path', 'app_version', 'trace',
        'occurrences', 'affected_users', 'recent_user_ids', 'first_seen_at', 'last_seen_at', 'resolved_at', 'resolved_by',
    ];

    protected $hidden = ['recent_user_ids'];

    protected function casts(): array
    {
        return [
            'recent_user_ids' => 'array',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
            'occurrences' => 'integer',
            'affected_users' => 'integer',
        ];
    }
}
