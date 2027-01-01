<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use SensitiveParameter;

class PasswordResetLink extends Mailable
{
    public function __construct(private readonly string $email, #[SensitiveParameter] private readonly string $token) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Set a new password for InvoiceDesk');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.password-reset-link', with: [
            // From the settings and not from the request, which could name another server. Browsers keep the part after the
            // # to themselves, so the token is in no server log. The page reads the email last, because it can have an "&".
            'link' => rtrim((string) config('app.url'), '/')."/reset-password#token={$this->token}&email=".rawurlencode($this->email),
            'minutes' => config('auth.passwords.users.expire'),
        ]);
    }
}
