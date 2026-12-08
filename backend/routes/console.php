<?php

use App\Models\Student;
use App\Services\Demo\StudentDocumentDemoFixtureService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Symfony\Component\Console\Command\Command;

// Cancels requests whose appointment day has passed. Morning, not midnight: it also sends a phone notice.
Schedule::command('document-requests:cancel-no-shows')
    ->dailyAt('07:30')
    ->timezone('Asia/Manila')
    ->withoutOverlapping();

// Evening phone reminders for tomorrow's document claims and hand-in sessions (no-op while push is off).
Schedule::command('push:send-reminders')
    ->dailyAt('17:00')
    ->timezone('Asia/Manila')
    ->withoutOverlapping();

// Morning-of reminders for today's document claims and hand-in sessions.
Schedule::command('push:send-reminders --today')
    ->dailyAt('07:00')
    ->timezone('Asia/Manila')
    ->withoutOverlapping();

// Registrar announcements (class suspensions included) and enrollment openings, sent once each.
Schedule::command('push:send-announcements')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (app()->environment('local')) {
    Artisan::command(
        'demo:student-documents
            {studentId : Student database ID}
            {sample=psa : psa, certificate-of-enrollment, registration-form, school-certificate, form-137, or good-moral}
            {--document-type= : Explicit target document type for mismatch testing}
            {--replace : Replace an existing stored file for that document type}',
        function (): int {
            $student = Student::query()->find($this->argument('studentId'));

            if (! $student) {
                $this->error('Student not found.');

                return Command::FAILURE;
            }

            try {
                $result = app(StudentDocumentDemoFixtureService::class)->install(
                    $student,
                    (string) $this->argument('sample'),
                    $this->option('document-type') ?: null,
                    (bool) $this->option('replace'),
                );
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return Command::FAILURE;
            }

            $document = $result['document'];
            $this->info('Local demo document installed in private storage.');
            $this->line('Sample: '.$result['sample']['description']);
            $this->line('Student document type: '.$result['expected_document_type']);
            $this->warn('Demo fixture only. This is not an authenticated student record.');

            return Command::SUCCESS;
        },
    )->purpose('Install a local-only sample student document file');
}

Schedule::command('admission:finalize-expired')->everyMinute()->withoutOverlapping();

Schedule::command('grading:release-due')->everyMinute()->withoutOverlapping();
