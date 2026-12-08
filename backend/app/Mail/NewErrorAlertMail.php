<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;

/** Sent to Admins the first time a new kind of error appears (see Services/Monitoring/ErrorMonitor). */
class NewErrorAlertMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $eventId,
        public readonly string $source,
        public readonly string $kind,
        public readonly string $errorMessage,
        public readonly ?string $location,
        public readonly ?string $path,
    ) {}

    public function build(): self
    {
        $where = match ($this->source) {
            'server' => 'the server',
            'web' => 'the Website',
            'desktop' => 'the Desktop app',
            'mobile' => 'the Android app',
            default => $this->source,
        };

        return $this->subject("CDM Portal: new error on {$where}")
            ->view('emails.new-error-alert', ['where' => $where]);
    }
}
