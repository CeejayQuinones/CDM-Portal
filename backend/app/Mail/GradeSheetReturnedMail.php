<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

/** Sent to a Professor when the Registrar returns (rejects) their final grades or Midterm. */
class GradeSheetReturnedMail extends Mailable
{
    public function __construct(
        public readonly string $professorName,
        public readonly string $what,
        public readonly string $subjectLabel,
        public readonly string $section,
        public readonly string $reason,
        public readonly string $link,
    ) {}

    public function build(): self
    {
        return $this->subject('Grades returned: '.implode(' · ', array_filter([$this->subjectLabel, $this->section])))
            ->view('emails.grade-sheet-returned');
    }
}
