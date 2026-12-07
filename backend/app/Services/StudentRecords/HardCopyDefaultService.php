<?php

namespace App\Services\StudentRecords;

use App\Models\DocumentType;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Notifications\EnrollmentNotice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Hard copy required from every student" on a Document Type.
 *
 * The setting writes the same per-Student hard-copy status the Registrar sets by hand, so Student
 * Documents, Record Requirements, attention counts and the dashboard need no second rule. Rows it
 * writes are marked with source 'document_type'; turning the setting off clears only those that are
 * still awaiting the hard copy. Received copies and staff-set requirements are never touched.
 */
class HardCopyDefaultService
{
    /** Students still at the school. Graduated, transferred and dropped records are left as they are. */
    public const CURRENT_STATUSES = ['regular', 'irregular', 'leave_of_absence'];

    public const SOURCE = 'document_type';

    private const CHUNK = 500;

    public function __construct(private readonly StudentRecordAuditWriter $audit) {}

    /** Whether this type can carry the setting: an active supporting record that Students upload. */
    public static function eligible(DocumentType $type): bool
    {
        return $type->status === 'active' && $type->workflow_category === 'supporting_record' && (bool) $type->student_uploadable;
    }

    /** Apply a changed setting inside the caller's transaction. Returns how many Students changed. */
    public function apply(User $actor, DocumentType $type): int
    {
        return $type->physical_copy_required ? $this->requireFromCurrentStudents($actor, $type) : $this->release($actor, $type);
    }

    /** A Student created while the setting is on starts with the hard copy required. */
    public function forNewStudent(Student $student): void
    {
        if (! in_array($student->student_status ?? 'regular', self::CURRENT_STATUSES, true)) {
            return;
        }
        $types = DocumentType::query()->where('physical_copy_required', true)->get();
        foreach ($types->filter(fn (DocumentType $type): bool => self::eligible($type)) as $type) {
            StudentDocument::query()->firstOrCreate(
                ['student_id' => $student->id, 'document_type_id' => $type->id],
                $this->requiredAttributes($type, null),
            );
        }
    }

    private function requireFromCurrentStudents(User $actor, DocumentType $type): int
    {
        $studentIds = Student::query()->whereIn('student_status', self::CURRENT_STATUSES)
            ->whereDoesntHave('documents', fn ($documents) => $documents->where('document_type_id', $type->id)
                ->whereIn('physical_copy_status', ['required', 'submitted']))
            ->orderBy('id')->pluck('id');
        $attributes = $this->requiredAttributes($type, $actor->id);
        $now = now();

        foreach ($studentIds->chunk(self::CHUNK) as $chunk) {
            $ids = $chunk->values()->all();
            StudentDocument::query()->where('document_type_id', $type->id)->whereIn('student_id', $ids)
                ->update([...$attributes, 'updated_at' => $now]);
            $existing = StudentDocument::query()->where('document_type_id', $type->id)->whereIn('student_id', $ids)->pluck('student_id')->all();
            $missing = array_values(array_diff($ids, $existing));
            if ($missing !== []) {
                StudentDocument::query()->insert(array_map(fn (int $id): array => [
                    'student_id' => $id, 'document_type_id' => $type->id, ...$attributes, 'created_at' => $now, 'updated_at' => $now,
                ], $missing));
            }
        }

        $this->record($actor, $type, $studentIds, 'student_document_hard_copy_required_by_type', 'hard_copy_required',
            "Please bring the hard copy of your {$type->document_name} to the Registrar Office. ".$attributes['physical_copy_instruction']);

        return $studentIds->count();
    }

    private function release(User $actor, DocumentType $type): int
    {
        $rows = StudentDocument::query()->where('document_type_id', $type->id)
            ->where('physical_copy_requirement_source', self::SOURCE)->where('physical_copy_status', 'required')
            ->orderBy('id')->get(['id', 'student_id']);

        foreach ($rows->pluck('id')->chunk(self::CHUNK) as $chunk) {
            StudentDocument::query()->whereIn('id', $chunk->all())->update([
                'physical_copy_status' => 'not_required',
                'physical_copy_requirement_source' => null,
                'physical_copy_required_at' => null,
                'physical_copy_required_by_user_id' => null,
                'physical_copy_instruction' => null,
                'updated_at' => now(),
            ]);
        }

        $this->record($actor, $type, $rows->pluck('student_id'), 'student_document_hard_copy_released_by_type', 'hard_copy_cancelled',
            "The Registrar no longer needs the hard copy of your {$type->document_name}.");

        return $rows->count();
    }

    /** @return array<string, mixed> */
    private function requiredAttributes(DocumentType $type, ?int $actorId): array
    {
        return [
            'physical_copy_status' => 'required',
            'physical_copy_requirement_source' => self::SOURCE,
            'physical_copy_required_at' => now(),
            'physical_copy_required_by_user_id' => $actorId,
            'physical_copy_received_at' => null,
            'physical_copy_received_by_user_id' => null,
            'physical_copy_instruction' => 'Please submit the physical/original copy to the Registrar Office.',
        ];
    }

    /** One audit event and one bell notice per Student, written in bulk. */
    private function record(User $actor, DocumentType $type, Collection $studentIds, string $action, string $event, string $message): void
    {
        $now = now();
        $morph = (new User)->getMorphClass();
        foreach ($studentIds->chunk(self::CHUNK) as $chunk) {
            $this->audit->recordMany($actor, $chunk->values()->all(), $action, [
                'document_type_id' => $type->id,
                'changed_fields' => ['physical_copy_status', 'physical_copy_required_at'],
            ]);
            $students = Student::query()->whereIn('id', $chunk->all())->whereNotNull('user_id')->get(['id', 'user_id']);
            $notices = $students->map(fn (Student $student): array => [
                'id' => (string) Str::uuid(),
                'type' => EnrollmentNotice::class,
                'notifiable_type' => $morph,
                'notifiable_id' => $student->user_id,
                'data' => json_encode((new EnrollmentNotice($event, trim($message), (int) $type->id))->toArray($student)),
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            if ($notices !== []) {
                DB::table('notifications')->insert($notices);
            }
        }
    }
}
