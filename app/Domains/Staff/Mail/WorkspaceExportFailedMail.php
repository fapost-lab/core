<?php

declare(strict_types=1);

namespace App\Domains\Staff\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the administrator who asked that the export of the workspace's data could not be built. It names the one
 * cause a person can act on (the workspace is too large for one export) and says nothing of the failure's details.
 */
final class WorkspaceExportFailedMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public string $recipientName,
        public string $workspace,
        public string $pageUrl,
        public bool $tooLarge,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('staff.workspace_export.failed.subject', ['workspace' => $this->workspace]));
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.staff.workspace-export-failed',
            with: [
                'recipientName' => $this->recipientName,
                'workspace'     => $this->workspace,
                'pageUrl'       => $this->pageUrl,
                'tooLarge'      => $this->tooLarge,
            ],
        );
    }
}
