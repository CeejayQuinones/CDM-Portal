<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('section_subjects', function (Blueprint $table): void {
            $table->json('published_snapshot')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
        });

        // Existing complete schedules were already visible to students. Preserve that release.
        DB::table('section_subjects')->orderBy('id')->chunkById(200, function ($assignments): void {
            foreach ($assignments as $assignment) {
                $meetings = DB::table('section_subject_meetings')
                    ->where('section_subject_id', $assignment->id)->orderBy('id')
                    ->get(['day', 'start_time', 'end_time', 'room'])
                    ->map(fn ($meeting): array => [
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
                if (! $assignment->professor_id || collect($meetings)->contains(fn (array $meeting): bool =>
                    ! filled($meeting['day']) || ! filled($meeting['start_time'])
                    || ! filled($meeting['end_time']) || trim((string) $meeting['room']) === ''
                )) {
                    continue;
                }
                DB::table('section_subjects')->where('id', $assignment->id)->update([
                    'published_snapshot' => json_encode([
                        'professor_id' => (int) $assignment->professor_id,
                        'meetings' => $meetings,
                    ], JSON_THROW_ON_ERROR),
                    'published_at' => $assignment->updated_at ?? $assignment->created_at ?? now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('section_subjects', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('published_by');
            $table->dropColumn(['published_snapshot', 'published_at']);
        });
    }
};
