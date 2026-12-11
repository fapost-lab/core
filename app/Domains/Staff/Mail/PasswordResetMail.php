<?php

declare(strict_types=1);

namespace App\Domains\Staff\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The link to choose a new password, for the person who asked for it on the sign-in page. The link expires after
 * `auth.passwords.users.expire` minutes and works once.
 */
final class PasswordResetMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public string $recipientName,
        public string $resetUrl,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('staff.password_reset.subject', ['app' => (string) config('app.name')]));
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.staff.password-reset',
            with: [
                'recipientName' => $this->recipientName,
                'resetUrl'      => $this->resetUrl,
                'minutes'       => (int) config('auth.passwords.users.expire'),
            ],
        );
    }
}
