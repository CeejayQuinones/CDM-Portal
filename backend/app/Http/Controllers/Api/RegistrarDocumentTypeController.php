<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDocumentTypeRequest;
use App\Http\Requests\UpdateDocumentTypeRequest;
use App\Models\DocumentType;
use App\Models\Enrollment\EnrollmentDocument;
use App\Models\Enrollment\EnrollmentPeriod;
use App\Services\StudentRecords\HardCopyDefaultService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RegistrarDocumentTypeController extends Controller
{
    public function index(): JsonResponse
    {
        return $this->ok(DocumentType::query()->orderBy('document_name')->get([
            'id', 'document_name', 'description', 'workflow_category', 'processing_fee', 'processing_days',
            'requires_appointment', 'requires_physical_retrieval', 'student_requestable', 'student_uploadable', 'physical_copy_required', 'registrar_window', 'status', 'created_at', 'updated_at',
        ]), 'Document types retrieved successfully.');
    }

    public function store(StoreDocumentTypeRequest $request, HardCopyDefaultService $hardCopies): JsonResponse
    {
        [$documentType, $students] = DB::transaction(function () use ($request, $hardCopies): array {
            $documentType = DocumentType::create([
                ...$request->validated(),
                'processing_fee' => $request->input('processing_fee', 0),
                'processing_days' => $request->input('processing_days', 1),
                'status' => $request->input('status', 'active'),
            ]);

            return [$documentType, $this->applyHardCopyDefault($request, $documentType, false, $hardCopies)];
        });

        return $this->ok($documentType->fresh(), $this->message('Document type created successfully.', $documentType, $students), 201);
    }

    public function update(UpdateDocumentTypeRequest $request, DocumentType $documentType, HardCopyDefaultService $hardCopies): JsonResponse
    {
        [$documentType, $students] = DB::transaction(function () use ($request, $documentType, $hardCopies): array {
            $locked = DocumentType::query()->lockForUpdate()->findOrFail($documentType->id);
            $before = (bool) $locked->physical_copy_required;
            $attributes = $request->validated();
            if (($attributes['workflow_category'] ?? null) === 'official_issuance') {
                $attributes['student_uploadable'] = false;
            }
            $locked->update($attributes);

            return [$locked, $this->applyHardCopyDefault($request, $locked, $before, $hardCopies)];
        });

        return $this->ok($documentType->fresh(), $this->message('Document type updated successfully.', $documentType, $students));
    }

    /**
     * "Hard copy required from every student" holds only for an active, Student-uploaded supporting
     * record; disabling the type or its uploads turns it off. Returns how many Students changed, or
     * null when the setting did not change.
     */
    private function applyHardCopyDefault(Request $request, DocumentType $type, bool $before, HardCopyDefaultService $hardCopies): ?int
    {
        if ($type->physical_copy_required && ! HardCopyDefaultService::eligible($type)) {
            abort_if($request->boolean('physical_copy_required') && ! $before, 422, 'Only an active supporting record that Students upload can require a hard copy from every Student.');
            $type->update(['physical_copy_required' => false]);
        }

        return $before === (bool) $type->physical_copy_required ? null : $hardCopies->apply($request->user(), $type);
    }

    private function message(string $base, DocumentType $type, ?int $students): string
    {
        if ($students === null) {
            return $base;
        }
        $count = $students.' '.($students === 1 ? 'Student' : 'Students');

        return $type->physical_copy_required
            ? "{$base} The hard copy is now required from {$count}."
            : "{$base} The hard-copy requirement was removed for {$count} still awaiting it.";
    }

    public function destroy(DocumentType $documentType): JsonResponse
    {
        try {
            $deleted = DB::transaction(function () use ($documentType): array {
                $locked = DocumentType::query()->lockForUpdate()->findOrFail($documentType->id);
                $usedByEnrollmentConfiguration = EnrollmentPeriod::query()
                    ->get(['document_requirements'])
                    ->contains(fn (EnrollmentPeriod $period): bool => collect($period->document_requirements ?? [])
                        ->flatten()
                        ->contains(fn (mixed $id): bool => (int) $id === $locked->id));
                $inUse = $locked->documentRequests()->exists()
                    || $locked->studentDocuments()->exists()
                    || EnrollmentDocument::query()->where('document_type_id', $locked->id)->exists()
                    || $usedByEnrollmentConfiguration;

                abort_if(
                    $inUse,
                    409,
                    'This document type is already used by student or Enrollment records. Disable it instead so historical records remain intact.',
                );

                $snapshot = $locked->only([
                    'document_name', 'description', 'workflow_category', 'processing_fee', 'processing_days',
                    'requires_appointment', 'requires_physical_retrieval', 'student_requestable', 'student_uploadable', 'registrar_window', 'status',
                ]);
                $locked->delete();

                return $snapshot;
            });
        } catch (QueryException) {
            return response()->json([
                'success' => false,
                'message' => 'This document type became linked to another record and cannot be deleted. Disable it instead.',
            ], 409);
        }

        return $this->ok($deleted, 'Document type deleted successfully.');
    }

    private function ok(mixed $data, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
