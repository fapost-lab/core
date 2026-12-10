<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use App\Domains\Staff\Jobs\SendWorkspaceExportNoticeJob;
use App\Domains\Staff\Mail\WorkspaceExportFailedMail;
use App\Domains\Staff\Mail\WorkspaceExportReadyMail;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\DataExport\DataExportTestCase;

/**
 * The two mails of an export: ready (with the time it is available until, in UTC) and failed. Both link to the export
 * page and never to the file, in the recipient's language.
 */
final class WorkspaceExportMailTest extends DataExportTestCase
{
    public function test_the_ready_mail_links_to_the_page_and_states_the_expiry_in_utc(): void
    {
        $html = (new WorkspaceExportReadyMail('Ann', 'acme', 'https://acme.example.test/admin/data-export', '2026-12-17T10:30:00+00:00'))->render();

        $this->assertStringContainsString('https://acme.example.test/admin/data-export', $html);
        $this->assertStringContainsString('17 December 2026, 10:30 UTC', $html);
        $this->assertStringNotContainsString('.zip', $html);
        $this->assertStringNotContainsString('/download', $html);
    }

    public function test_the_failed_mail_names_a_too_large_workspace_and_nothing_else_about_the_failure(): void
    {
        $large = (new WorkspaceExportFailedMail('Ann', 'acme', 'https://acme.example.test/admin/data-export', true))->render();
        $other = (new WorkspaceExportFailedMail('Ann', 'acme', 'https://acme.example.test/admin/data-export', false))->render();

        $this->assertStringContainsString(trans('staff.workspace_export.failed.too_large'), $large);
        $this->assertStringContainsString(trans('staff.workspace_export.failed.try_again'), $other);
        $this->assertStringNotContainsString(trans('staff.workspace_export.failed.too_large'), $other);
    }

    public function test_every_string_of_the_mails_exists_in_every_language_alike(): void
    {
        $keys = static fn (string $locale): array => array_keys(\Illuminate\Support\Arr::dot((array) (require lang_path("{$locale}/staff.php"))['workspace_export']));

        foreach (['ru', 'uk'] as $locale) {
            $this->assertEqualsCanonicalizing($keys('en'), $keys($locale), "staff.workspace_export in {$locale}");
        }

        foreach (['en', 'ru', 'uk'] as $locale) {
            $deletion = (array) (require lang_path("{$locale}/staff.php"))['workspace_deletion']['scheduled'];

            $this->assertArrayHasKey('export_hint', $deletion, $locale);
            $this->assertArrayHasKey('export_button', $deletion, $locale);
        }
    }

    public function test_the_job_sends_the_ready_mail_to_the_requester_in_their_language_for_a_served_tenant(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $admin->forceFill(['locale' => 'ru'])->save();

        $this->job(SendWorkspaceExportNoticeJob::READY, $admin)->handle(
            $this->app->make(TenantRepositoryInterface::class),
            $this->app->make(TenantSwitcher::class),
            $this->app->make(\Illuminate\Contracts\Mail\Mailer::class),
            $this->app->make(\Psr\Log\LoggerInterface::class),
        );

        Mail::assertSent(WorkspaceExportReadyMail::class, static fn (WorkspaceExportReadyMail $mail): bool => $mail->hasTo($admin->email)
            && str_contains($mail->render(), '/admin/data-export')
            && 'ru' === $mail->locale);
    }

    public function test_the_job_sends_nothing_for_a_tenant_that_does_not_exist(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $job   = new SendWorkspaceExportNoticeJob('00000000-0000-0000-0000-0000000000ee', SendWorkspaceExportNoticeJob::FAILED, (string) $admin->getKey(), $admin->email);

        $job->handle(
            $this->app->make(TenantRepositoryInterface::class),
            $this->app->make(TenantSwitcher::class),
            $this->app->make(\Illuminate\Contracts\Mail\Mailer::class),
            $this->app->make(\Psr\Log\LoggerInterface::class),
        );

        Mail::assertNothingSent();
    }

    private function job(string $kind, User $admin): SendWorkspaceExportNoticeJob
    {
        return new SendWorkspaceExportNoticeJob(self::TENANT_ID, $kind, (string) $admin->getKey(), $admin->email, '2026-12-17T10:30:00+00:00');
    }
}
