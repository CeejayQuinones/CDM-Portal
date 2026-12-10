<?php

namespace App\Services\Grading;

use App\Mail\GradeSheetReturnedMail;
use App\Models\GradeSheet;
use App\Notifications\EnrollmentNotice;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Tells the Professor that the Registrar returned (rejected) their final grades or their Midterm:
 * a notice in the website bell (also pushed to their Android phone by PushInAppNotice) and an email.
 * Called after the return is committed; a failed email never undoes the return.
 */
class GradeSheetReturnNotifier
{
    public const FINAL_EVENT = 'grade_sheet_returned';

    public const MIDTERM_EVENT = 'midterm_returned';

    public function returned(GradeSheet $sheet, string $track, string $reason): void
    {
        $sheet->loadMissing('sectionSubject.subject', 'sectionSubject.section', 'professor.user.profile');
        $user = $sheet->professor?->user;
        if (! $user) {
            return;
        }

        $what = $track === 'midterm' ? 'Midterm grades' : 'Midterm and Final grades';
        $code = (string) ($sheet->sectionSubject?->subject?->subject_code ?? '');
        $section = (string) ($sheet->sectionSubject?->section?->section_name ?? '');
        $class = implode(' · ', array_filter([$code, $section])) ?: 'your class';
        $reason = trim($reason);
        $message = "The Registrar returned your {$what} for {$class}. Reason: {$reason} Correct them and submit again.";

        $user->notify(new EnrollmentNotice(
            $track === 'midterm' ? self::MIDTERM_EVENT : self::FINAL_EVENT,
            $message,
            (int) $sheet->section_subject_id,
            'grading',
        ));

        $email = $user->profile?->email;
        if (! $email) {
            return;
        }
        try {
            Mail::to($email)->send(new GradeSheetReturnedMail(
                professorName: trim(($user->profile?->first_name ?? '').' '.($user->profile?->last_name ?? '')),
                what: $what,
                subjectLabel: implode(' — ', array_filter([$code, (string) ($sheet->sectionSubject?->subject?->subject_name ?? '')])),
                section: $section,
                reason: $reason,
                link: rtrim((string) config('app.frontend_url', config('app.url')), '/').'/#/grading?class='.$sheet->section_subject_id,
            ));
        } catch (\Throwable $exception) {
            Log::warning('Grade sheet return email delivery failed.', ['grade_sheet_id' => $sheet->id, 'exception' => $exception::class]);
        }
    }
}
