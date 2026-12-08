<?php

namespace App\Services\Enrollment;

use App\Models\Enrollment\EnrollmentWorkflowEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EnrollmentAuditWriter
{
    public function record(User $actor, string $action, string $type, int $id, array $metadata): void
    {
        if (DB::transactionLevel() < 1 || ! in_array($action, ['draft_created', 'draft_saved', 'submitted', 'review_started', 'approved', 'rejected', 'cancelled', 'document_attached', 'document_replaced', 'period_created', 'period_updated', 'academic_year_created', 'academic_year_updated', 'subjects_prepared', 'subjects_updated', 'section_assigned', 'finalized', 'section_created', 'section_updated', 'schedule_created', 'schedule_updated', 'schedule_published', 'schedule_deleted', 'subject_created', 'subject_updated', 'subject_archived', 'subject_reactivated', 'subject_curriculum_assigned', 'back_subject_added', 'back_subject_dropped', 'petition_filed', 'petition_resubmitted', 'petition_withdrawn', 'petition_endorsed', 'petition_declined', 'petition_reopened', 'physical_session_created', 'physical_session_updated', 'physical_session_cancelled', 'physical_scheduled', 'physical_unscheduled', 'physical_received', 'physical_completed', 'physical_reopened'], true) || ! in_array($type, ['application', 'period', 'academic_year', 'section', 'schedule', 'subject', 'enrollment', 'petition', 'physical_session'], true) || array_diff(array_keys($metadata), ['status', 'version', 'previous_professor_id', 'professor_id', 'curriculum_id', 'previous_curriculum_id', 'previous_year_level', 'year_level', 'petition_id', 'subject_id', 'section_subject_id', 'previous_status', 'petition_type', 'session_id', 'received_count'])) {
            throw new \LogicException('Invalid Enrollment audit.');
        }
        EnrollmentWorkflowEvent::create(['event_uuid' => (string) Str::uuid(), 'actor_user_id' => $actor->id, 'actor_role' => $actor->role->role_name, 'action' => 'enrollment.'.$action, 'subject_type' => $type, 'subject_id' => $id, 'metadata' => $metadata, 'created_at' => now()]);
    }
}
