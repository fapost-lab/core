<?php

declare(strict_types=1);

namespace App\Domains\Staff\Jobs;

use App\Domains\Staff\Mail\PasswordResetMail;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Mails the person who forgot their password the link to choose a new one. Runs on the platform service queue
 * (`messaging.system`) inside the tenant's switch.
 *
 * The link arrives ready-made: a worker has no request, so it cannot know the host the visitor used (in `host` mode, the
 * tenant's own), and the request that asked for the reset builds it. The account is read again here and checked once
 * more, because it may have been deactivated between the request and the delivery; then nothing is sent. The mail is
 * written in the account's language, or in the one of the request when the account has none.
 *
 * The payload is encrypted ({@see ShouldBeEncrypted}): the link is a working credential for its 60 minutes, and the
 * queue, Horizon and the failed-jobs table must not hold it in the clear (the token table keeps only its hash).
 */
final class SendPasswordResetEmailJob implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public function __construct(
        public string $tenantId,
        public string $userId,
        public string $resetUrl,
        public string $locale,
    ) {
        $this->onQueue('messaging.system');
    }

    public function handle(TenantRepositoryInterface $tenants, TenantSwitcher $switcher, Mailer $mailer): void
    {
        $tenant = $tenants->findById($this->tenantId);

        if (null === $tenant) {
            return;
        }

        $switcher->runForTenant($tenant, function () use ($mailer): void {
            $user = User::query()->find($this->userId);

            if (! $user instanceof User || ! $user->canAccessConsole() || $user->isPlatformSupport()) {
                return;
            }

            $mailer->to($user->email)
                ->locale($user->preferredLocale($this->locale))
                ->send(new PasswordResetMail($user->name, $this->resetUrl));
        });
    }
}
