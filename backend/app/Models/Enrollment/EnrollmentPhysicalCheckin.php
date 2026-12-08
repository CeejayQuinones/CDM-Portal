<?php

namespace App\Models\Enrollment;

use App\Models\CabinetSlot;
use Illuminate\Database\Eloquent\Model;

/**
 * One first-time applicant's original-document hand-in. Holds the filing cabinet slot, so it is
 * staff data: applicants only ever receive EnrollmentPhysicalDocumentService::forApplicant().
 */
class EnrollmentPhysicalCheckin extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['version' => 1, 'received_document_type_ids' => '[]'];

    protected function casts(): array
    {
        return ['received_document_type_ids' => 'array', 'completed_at' => 'immutable_datetime', 'version' => 'integer'];
    }

    public function application()
    {
        return $this->belongsTo(EnrollmentApplication::class, 'application_id');
    }

    public function session()
    {
        return $this->belongsTo(EnrollmentPhysicalSession::class, 'session_id');
    }

    public function cabinetSlot()
    {
        return $this->belongsTo(CabinetSlot::class);
    }
}
