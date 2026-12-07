<?php

namespace App\Services\Enrollment;

use App\Models\Professor;
use App\Models\SectionSubject;

class EnrollmentSchedulePublication
{
    public function draftSnapshot(SectionSubject $assignment): ?array
    {
        $assignment->loadMissing('meetings');
        $meetings = $assignment->meetings->map(fn ($meeting): array => [
            'day' => $meeting->day,
            'start_time' => substr((string) $meeting->start_time, 0, 8),
            'end_time' => substr((string) $meeting->end_time, 0, 8),
            'room' => trim((string) $meeting->room),
        ])->all();
        if ($meetings === []) {
            $meetings = [[
                'day' => $assignment->day,
                'start_time' => substr((string) $assignment->start_time, 0, 8),
                'end_time' => substr((string) $assignment->end_time, 0, 8),
                'room' => trim((string) $assignment->room),
            ]];
        }
        $professorId = $assignment->pending_professor_id ?? $assignment->professor_id;
        if (! $professorId || collect($meetings)->contains(fn (array $meeting): bool =>
            ! filled($meeting['day']) || ! filled($meeting['start_time'])
            || ! filled($meeting['end_time']) || $meeting['room'] === ''
        )) {
            return null;
        }

        return ['professor_id' => (int) $professorId, 'meetings' => array_values($meetings)];
    }

    /** Staff edit the draft; Professor and Grading access continue to use the effective assignment. */
    public function staffView(SectionSubject $assignment): array
    {
        $assignment->loadMissing(['professor.user.profile', 'pendingProfessor.user.profile', 'meetings']);
        $data = $assignment->toArray();
        $data['active_professor_id'] = $assignment->professor_id;
        $data['professor_id'] = $assignment->pending_professor_id ?? $assignment->professor_id;
        $data['professor'] = ($assignment->pending_professor_id
            ? $assignment->pendingProfessor : $assignment->professor)?->toArray();
        $data['publication_state'] = $this->state($assignment);

        return $data;
    }

    public function state(SectionSubject $assignment): string
    {
        $published = $assignment->published_snapshot;
        if (! $published) {
            return 'draft';
        }

        return $this->draftSnapshot($assignment) === $published ? 'published' : 'changes_pending';
    }

    public function present(?SectionSubject $assignment): ?array
    {
        if (! $assignment || ! $assignment->published_snapshot) {
            return null;
        }
        $assignment->loadMissing(['section', 'subject']);
        $snapshot = $assignment->published_snapshot;
        $meetings = $snapshot['meetings'] ?? [];
        if ($meetings === []) {
            return null;
        }
        $professor = Professor::with('user.profile')->find($snapshot['professor_id'] ?? null);
        $first = $meetings[0];

        return [
            'id' => $assignment->id,
            'section_id' => $assignment->section_id,
            'subject_id' => $assignment->subject_id,
            'professor_id' => $snapshot['professor_id'] ?? null,
            'day' => $first['day'],
            'start_time' => $first['start_time'],
            'end_time' => $first['end_time'],
            'room' => $first['room'],
            'meetings' => $meetings,
            'section' => $assignment->section?->toArray(),
            'subject' => $assignment->subject?->toArray(),
            'professor' => $professor?->toArray(),
            'published_at' => $assignment->published_at?->toIso8601String(),
        ];
    }

    public function professorView(SectionSubject $assignment, int $professorId): array
    {
        $data = $assignment->toArray();
        unset($data['published_snapshot']);
        $published = (int) ($assignment->published_snapshot['professor_id'] ?? 0) === $professorId
            ? $this->present($assignment) : null;
        foreach (['day', 'start_time', 'end_time', 'room'] as $field) {
            $data[$field] = $published[$field] ?? null;
        }
        $data['meetings'] = $published['meetings'] ?? [];
        $data['schedule_status'] = $published ? 'scheduled' : 'pending';
        if ($published) {
            $data['professor'] = $published['professor'];
        }

        return $data;
    }
}
