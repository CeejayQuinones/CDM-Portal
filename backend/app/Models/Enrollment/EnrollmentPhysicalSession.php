<?php

namespace App\Models\Enrollment;

use Illuminate\Database\Eloquent\Model;

/** A Registrar schedule for first-time applicants to hand in their original documents. */
class EnrollmentPhysicalSession extends Model
{
    public const SCHEDULED = 'scheduled';

    public const CANCELLED = 'cancelled';

    protected $guarded = ['id'];

    protected $attributes = ['version' => 1, 'status' => self::SCHEDULED];

    protected function casts(): array
    {
        return ['scheduled_date' => 'date', 'document_type_ids' => 'array', 'capacity' => 'integer', 'version' => 'integer'];
    }

    public function period()
    {
        return $this->belongsTo(EnrollmentPeriod::class);
    }

    public function checkins()
    {
        return $this->hasMany(EnrollmentPhysicalCheckin::class, 'session_id');
    }
}
