<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RegistrarActivityLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'actor_user_id', 'module', 'action', 'method', 'route_pattern', 'target',
        'changed_fields', 'audit_events', 'response_status', 'ip_address', 'user_agent', 'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'target' => 'array',
            'changed_fields' => 'array',
            'audit_events' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Registrar activity logs are append-only.'));
        static::deleting(fn () => throw new LogicException('Registrar activity logs are append-only.'));
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
