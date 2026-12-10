<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use App\Domains\Staff\Mail\WorkspaceDeletionMail;
use Tests\TestCase;

/**
 * The deletion notice's invitation to export first. The address is a property set after construction, not a
 * constructor argument: a notice queued before the release unserializes without it and must still render.
 */
final class WorkspaceDeletionMailTest extends TestCase
{
    public function test_the_scheduled_notice_invites_the_admin_to_export_first_when_an_address_is_set(): void
    {
        $mail            = $this->mail(WorkspaceDeletionMail::SCHEDULED);
        $mail->exportUrl = 'https://acme.example.test/admin/data-export';

        $html = $mail->render();

        $this->assertStringContainsString('https://acme.example.test/admin/data-export', $html);
        $this->assertStringContainsString(trans('staff.workspace_deletion.scheduled.export_hint'), $html);
        $this->assertStringContainsString(trans('staff.workspace_deletion.scheduled.export_button'), $html);
    }

    public function test_it_says_nothing_of_exporting_without_an_address_and_in_the_cancelled_notice(): void
    {
        $this->assertStringNotContainsString('data-export', $this->mail(WorkspaceDeletionMail::SCHEDULED)->render());
        $this->assertStringNotContainsString(trans('staff.workspace_deletion.scheduled.export_hint'), $this->mail(WorkspaceDeletionMail::SCHEDULED)->render());

        $cancelled            = $this->mail(WorkspaceDeletionMail::CANCELLED);
        $cancelled->exportUrl = 'https://acme.example.test/admin/data-export';

        $this->assertStringNotContainsString('data-export', $cancelled->render());
    }

    public function test_a_notice_serialized_before_the_property_existed_still_renders_the_old_way(): void
    {
        // What the previous release put in the queue has no such property: the serializer skips a property that holds
        // its default, so a mail without an address serializes exactly as it did then.
        $payload = serialize($this->mail(WorkspaceDeletionMail::SCHEDULED));

        $this->assertStringNotContainsString('exportUrl', $payload);

        $mail = unserialize($payload);

        $this->assertInstanceOf(WorkspaceDeletionMail::class, $mail);
        $this->assertNull($mail->exportUrl);

        $html = $mail->render();

        $this->assertStringContainsString('/admin/tenant-settings', $html);
        $this->assertStringNotContainsString('data-export', $html);
    }

    public function test_an_address_survives_the_queue(): void
    {
        $mail            = $this->mail(WorkspaceDeletionMail::SCHEDULED);
        $mail->exportUrl = 'https://acme.example.test/admin/data-export';

        $this->assertSame('https://acme.example.test/admin/data-export', unserialize(serialize($mail))->exportUrl);
    }

    private function mail(string $kind): WorkspaceDeletionMail
    {
        return new WorkspaceDeletionMail(
            kind: $kind,
            recipientName: 'Ann',
            workspace: 'acme',
            requestedByName: 'Bob',
            requestedByEmail: 'bob@example.test',
            requestedAt: '2026-12-10T10:00:00+00:00',
            startsAt: '2026-12-11T10:00:00+00:00',
            cancelledByName: null,
            cancelledByEmail: null,
            settingsUrl: 'https://acme.example.test/admin/tenant-settings',
        );
    }
}
