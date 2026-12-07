<?php

namespace App\Mail;

use App\Models\StudentAccountVisitRequest;
use Illuminate\Mail\Mailable;

/** Sent to the requester's contact email at each step of an account recovery visit. */
class StudentAccountVisitMail extends Mailable
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public readonly StudentAccountVisitRequest $visit,
        public readonly string $event,
        public readonly array $details,
        public readonly string $checkUrl,
    ) {}

    public function build(): self
    {
        return $this->subject(match ($this->event) {
            'scheduled' => 'Your Registrar visit is scheduled',
            'resolved' => 'Your enrollment email was updated',
            'declined' => 'Your Registrar visit request was declined',
            default => 'Your Registrar visit request',
        })->view('emails.student-account-visit');
    }
}
