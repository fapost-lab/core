<?php

declare(strict_types=1);

namespace App\Domains\Staff\Jobs;

use App\Domains\Staff\Mail\WorkspaceExportFailedMail;
use App\Domains\Staff\Mail\WorkspaceExportReadyMail;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use Fapost\Foundation\Tenancy\Contracts\TenantDataExportInterface;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Mails the administrator who asked for an export of the workspace's data that it is ready or could not be built, in
 * their own language. Runs on the platform service queue (`messaging.system`) inside the tenant's switch, and keeps
 * running in a stopped tenant: the message is about the tenant's own state. Nothing is sent for a tenant that no longer
 * exists or is no longer served. The mail links to the export page, never to the file.
 */
final class SendWorkspaceExportNoticeJob implements ShouldQueue
{
    use Queueable;

    public const string READY = 'ready';

    public const string FAILED = 'failed';

    public function __construct(
        public string $tenantId,
        public string $kind,
        public ?string $userId,
        public string $email,
        public ?string $expiresAt = null,
        public bool $tooLarge = false,
    ) {
        $this->onQueue('messaging.system');
    }

    public function handle(TenantRepositoryInterface $tenants, TenantSwitcher $switcher, Mailer $mailer, LoggerInterface $logger): void
    {
        $tenant = $tenants->findById($this->tenantId);

        if (null === $tenant || ! $tenant->isActive()) {
            return;
        }

        // The page's address comes from the contract that owns it, so moving the page never leaves this mail behind.
        $pageUrl = app(TenantDataExportInterface::class)->pageUrl($this->tenantId);

        if (null === $pageUrl) {
            return;
        }

        $switcher->runForTenant($tenant, function () use ($mailer, $logger, $tenant, $pageUrl): void {
            $user = null === $this->userId ? null : User::query()->find($this->userId);

            $name    = $user instanceof User ? $user->name : $this->email;
            $pending = $mailer->to($this->email);

            if ($user instanceof User) {
                $pending = $pending->locale($user->preferredLocale());
            }

            try {
                $pending->send(self::READY === $this->kind
                    ? new WorkspaceExportReadyMail($name, $tenant->getSlug(), $pageUrl, (string) $this->expiresAt)
                    : new WorkspaceExportFailedMail($name, $tenant->getSlug(), $pageUrl, $this->tooLarge));
            } catch (Throwable $exception) {
                $logger->warning('workspace export notice not delivered', ['tenant_id' => $tenant->getId(), 'exception' => $exception::class]);
            }
        });
    }
}
