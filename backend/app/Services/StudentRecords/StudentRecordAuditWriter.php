<?php

namespace App\Services\StudentRecords;

use App\Models\StudentRecordAuditEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class StudentRecordAuditWriter
{
    private const ACTIONS = [
        'student_profile_updated',
        'student_status_changed',
        'student_status_auto_changed',
        'student_year_level_promoted',
        'student_academic_information_corrected',
        'student_account_activation_prepared',
        'student_account_activation_email_corrected',
        'student_account_activated',
        'student_roster_record_imported',
        'physical_record_location_changed',
        'document_availability_changed',
        'document_file_uploaded',
        'document_file_replaced',
        'document_file_deleted',
        'enrollment_document_linked',
        'enrollment_document_verified',
        'student_document_submitted',
        'student_document_resubmitted',
        'student_document_verified',
        'student_document_resubmission_requested',
        'student_document_hard_copy_required',
        'student_document_hard_copy_received',
        'student_document_hard_copy_reopened',
        'student_document_hard_copy_required_by_type',
        'student_document_hard_copy_released_by_type',
    ];

    /**
     * The same event for many Students at once (a Document Type setting), inserted in one statement.
     *
     * @param  list<int>  $studentIds
     * @param  array<string, mixed>  $metadata
     */
    public function recordMany(User $actor, array $studentIds, string $action, array $metadata = []): void
    {
        if (DB::transactionLevel() < 1 || ! in_array($action, self::ACTIONS, true)) {
            throw new \LogicException('Invalid Student Records audit event.');
        }
        if ($studentIds === []) {
            return;
        }
        $now = now();
        StudentRecordAuditEvent::query()->insert(array_map(fn (int $studentId): array => [
            'student_id' => $studentId,
            'actor_user_id' => $actor->id,
            'action' => $action,
            'metadata' => json_encode($metadata),
            'created_at' => $now,
        ], $studentIds));
    }

    /** @param array<string, mixed> $metadata */
    public function record(User $actor, int $studentId, string $action, array $metadata = []): void
    {
        if (DB::transactionLevel() < 1 || ! in_array($action, self::ACTIONS, true)) {
            throw new \LogicException('Invalid Student Records audit event.');
        }

        StudentRecordAuditEvent::query()->create([
            'student_id' => $studentId,
            'actor_user_id' => $actor->id,
            'action' => $action,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
