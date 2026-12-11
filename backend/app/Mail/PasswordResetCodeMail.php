<?php

namespace App\Mail;

use App\Services\PasswordResetService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class PasswordResetCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $code) {}

    public function build(): self
    {
        return $this
            ->subject('Your CDM Portal password reset code')
            ->view('emails.password-reset-code', [
                'expiresInMinutes' => PasswordResetService::CODE_TTL_MINUTES,
            ]);
    }
}
