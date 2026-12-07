<?php

namespace App\Models\Enrollment;

use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnrollmentSubjectPetition extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ENDORSED = 'endorsed';

    public const STATUS_DECLINED = 'declined';

    /** The Student took the request back before it was reviewed. */
    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_ENDORSED, self::STATUS_DECLINED, self::STATUS_WITHDRAWN];

    /** Closed without a class; the Student may send the same request again in that term. */
    public const RESUBMITTABLE = [self::STATUS_DECLINED, self::STATUS_WITHDRAWN];

    /** Requests that still hold the subject for this Student and term. */
    public const ACTIVE = [self::STATUS_PENDING, self::STATUS_ENDORSED];

    /** Decisions Registrar staff can record on a pending petition. */
    public const DECISIONS = [self::STATUS_ENDORSED, self::STATUS_DECLINED];

    /** Request to open a curriculum subject that has no section this term. */
    public const TYPE_OPENING = 'opening';

    /** Request to retake a subject with an official failed result from a prior term. */
    public const TYPE_RETAKE = 'retake';

    public const TYPES = [self::TYPE_OPENING, self::TYPE_RETAKE];

    /** Failure evidence: a completed enrollment subject marked Failed. */
    public const SOURCE_ENROLLMENT_RESULT = 'enrollment_result';

    /** Failure evidence: a Registrar-verified historical grade record. */
    public const SOURCE_VERIFIED_HISTORICAL = 'verified_historical';

    protected $fillable = ['student_id', 'subject_id', 'enrollment_period_id', 'petition_type', 'failure_source_type', 'failure_source_id', 'status', 'reason', 'submitted_at', 'resubmissions', 'review_note', 'reviewed_by', 'reviewed_at'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'submitted_at' => 'datetime', 'resubmissions' => 'integer'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(EnrollmentPeriod::class, 'enrollment_period_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isOpening(): bool
    {
        return $this->petition_type === self::TYPE_OPENING;
    }

    public function isRetake(): bool
    {
        return $this->petition_type === self::TYPE_RETAKE;
    }
}
