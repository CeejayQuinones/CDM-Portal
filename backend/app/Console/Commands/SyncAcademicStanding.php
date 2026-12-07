<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentRecords\AcademicStandingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-time (or occasional) alignment of Regular/Irregular with back subjects for records that
 * existed before the automatic rule. Shows the changes unless --apply is given.
 */
class SyncAcademicStanding extends Command
{
    protected $signature = 'students:sync-academic-standing
        {--apply : Save the changes (otherwise only list them)}
        {--actor= : Username of the active Registrar Staff or Admin account recorded in the audit log (required with --apply)}
        {--notify : Also send each changed Student an in-portal notice}';

    protected $description = 'Set Regular/Irregular from outstanding back subjects for existing student records';

    public function handle(AcademicStandingService $standing): int
    {
        $apply = (bool) $this->option('apply');
        $actor = null;
        if ($apply) {
            $actor = User::with('role')->where('username', (string) $this->option('actor'))->where('status', 'active')->first();
            if (! $actor || ! in_array($actor->role?->role_name, [Role::REGISTRAR_STAFF, Role::ADMIN], true)) {
                $this->error('With --apply, give --actor=<username> of an active Registrar Staff or Admin account.');

                return self::FAILURE;
            }
        }

        $changes = ['regular_to_irregular' => 0, 'irregular_to_regular' => 0];
        Student::query()->whereIn('student_status', ['regular', 'irregular'])->orderBy('id')
            ->chunkById(500, function ($students) use ($standing, $apply, $actor, &$changes): void {
                foreach ($students as $student) {
                    $change = $apply
                        ? DB::transaction(fn () => $standing->refresh($student->id, $actor, 'standing_sync', (bool) $this->option('notify')))
                        : $standing->evaluate($student);
                    if ($change) {
                        $changes[$change['from'].'_to_'.$change['to']]++;
                        $this->line(sprintf('%s  %s -> %s', $student->student_number, ucfirst($change['from']), ucfirst($change['to'])));
                    }
                }
            });

        $this->info(sprintf('%s: %d Regular -> Irregular, %d Irregular -> Regular.', $apply ? 'Applied' : 'Preview only (nothing saved)',
            $changes['regular_to_irregular'], $changes['irregular_to_regular']));

        return self::SUCCESS;
    }
}
