<?php

namespace App\Services\Enrollment;

use App\Models\Enrollment\EnrollmentApplication;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentDocumentSubmission;
use App\Models\User;
use App\Services\StudentRecords\StudentRecordAuditWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class EnrollmentDocumentBoundary
{
    public function __construct(private StudentRecordAuditWriter $audit) {}

    /** An approval checkbox attests every new application upload, not reused official records. */
    public function attestUploads(User $reviewer, EnrollmentApplication $application, bool $confirmed): void
    {
        $this->assertTransaction();
        $uploads = $application->documents()->whereNull('student_document_id')
            ->whereNotNull('file_path')->lockForUpdate()->get();
        if ($uploads->isEmpty()) {
            return;
        }

        abort_unless($confirmed, 422, 'Confirm that you reviewed the submitted documents before approving.');
        foreach ($uploads as $source) {
            $this->assertPrivateFileAvailable($application, $source->file_path);
        }
        $application->documents_verified_at = now();
        $application->documents_verified_by = $reviewer->id;
    }

    public function assertLinkedDocumentsBelongToStudent(EnrollmentApplication $application, Student $student): void
    {
        $this->assertTransaction();

        $documents = $application->documents()
            ->whereNotNull('student_document_id')
            ->lockForUpdate()
            ->get();

        foreach ($documents as $source) {
            $linked = StudentDocument::query()->lockForUpdate()->findOrFail($source->student_document_id);
            if ($linked->student_id !== $student->id || $linked->document_type_id !== $source->document_type_id) {
                throw new \LogicException('Enrollment document linkage does not match the Student identity.');
            }
        }

        // Unlinked uploads remain private to the Enrollment application. Student
        // Records until the approval attestation is applied to the Student identity.
    }

    public function verifyForStudentRecords(EnrollmentApplication $application, Student $student): void
    {
        $this->assertLinkedDocumentsBelongToStudent($application, $student);
        // Older approvals have no explicit attestation and must never be promoted
        // merely because a staff member retries academic finalization.
        if (! $application->documents_verified_at || ! $application->documents_verified_by) {
            return;
        }

        $reviewer = User::query()->findOrFail($application->documents_verified_by);
        $uploads = $application->documents()->whereNull('student_document_id')
            ->whereNotNull('file_path')->lockForUpdate()->get();
        foreach ($uploads as $source) {
            $this->assertPrivateFileAvailable($application, $source->file_path);
            $destination = StudentDocument::query()->where('student_id', $student->id)
                ->where('document_type_id', $source->document_type_id)->lockForUpdate()->first();
            if ($destination?->verification_status === 'verified' && $destination->file_path
                && Storage::disk('local')->exists($destination->file_path)) {
                continue;
            }

            $version = $destination ? $destination->verification_version + 1 : 1;
            if ($destination?->file_path) {
                StudentDocumentSubmission::query()->firstOrCreate(
                    ['student_document_id' => $destination->id, 'version' => $destination->verification_version],
                    [
                        'file_path' => $destination->file_path,
                        'submitted_by_user_id' => null,
                        'submitted_at' => $destination->submitted_date ?? $destination->created_at ?? now(),
                        'verification_status' => $destination->verification_status,
                        'reviewed_at' => $destination->verification_status === 'pending' ? null : $destination->updated_at,
                        'review_remark' => $destination->remarks,
                    ],
                );
            }
            $values = [
                'file_path' => $source->file_path,
                'availability_status' => 'available',
                'verification_status' => 'verified',
                'verification_version' => $version,
                'submitted_date' => $source->created_at?->toDateString() ?? now()->toDateString(),
                'verified_at' => $application->documents_verified_at,
                'verified_by_user_id' => $reviewer->id,
                'remarks' => null,
            ];
            if ($destination) {
                $destination->fill($values)->save();
            } else {
                $destination = StudentDocument::query()->create($values + [
                    'student_id' => $student->id,
                    'document_type_id' => $source->document_type_id,
                ]);
            }
            StudentDocumentSubmission::query()->create([
                'student_document_id' => $destination->id,
                'version' => $version,
                'file_path' => $source->file_path,
                'submitted_by_user_id' => $application->owner_user_id,
                'submitted_at' => $source->created_at ?? now(),
                'verification_status' => 'verified',
                'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at' => $application->documents_verified_at,
            ]);
            $source->student_document_id = $destination->id;
            $source->save();
            $this->audit->record($reviewer, $student->id, 'enrollment_document_verified', [
                'enrollment_application_id' => $application->id,
                'enrollment_document_id' => $source->id,
                'student_document_id' => $destination->id,
                'document_type_id' => $source->document_type_id,
                'version' => $version,
            ]);
        }
    }

    private function assertPrivateFileAvailable(EnrollmentApplication $application, ?string $path): void
    {
        abort_unless($path && str_starts_with($path, 'enrollment/'.$application->id.'/')
            && ! str_contains($path, '..') && ! str_contains($path, '\\')
            && Storage::disk('local')->exists($path), 422,
            'A submitted enrollment document is unavailable. Restore the file before approving or finalizing.');
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Enrollment document validation requires a transaction.');
        }
    }
}
