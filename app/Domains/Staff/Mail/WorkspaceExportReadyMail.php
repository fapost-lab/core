<?php

declare(strict_types=1);

namespace App\Domains\Staff\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the administrator who asked that the export of the workspace's data is ready, and until when it can be
 * downloaded (UTC, written out). It links to the export page and never to the file: only an administrator signed in on
 * the workspace's host may download it.
 */
final class WorkspaceExportReadyMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public string $recipientName,
        public string $workspace,
        public string $pageUrl,
        public string $expiresAt,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('staff.workspace_export.ready.subject', ['workspace' => $this->workspace]));
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.staff.workspace-export-ready',
            with: [
                'recipientName'  => $this->recipientName,
                'workspace'      => $this->workspace,
                'pageUrl'        => $this->pageUrl,
                'expiresAtLabel' => CarbonImmutable::parse($this->expiresAt)->utc()->translatedFormat('j F Y, H:i') . ' UTC',
            ],
        );
    }
}
