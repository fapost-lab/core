<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Jobs;

use App\Domains\Conversation\Contracts\ConversationStoreInterface;
use App\Domains\Conversation\Enums\DeliveryStatus;
use App\Domains\Conversation\Live\ConversationActivityNotifier;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Applies a provider delivery receipt (sent/delivered/read/failed) to a
 * previously-logged outbound message of one channel, in the owning tenant's schema. Low-priority
 * alongside message persistence. A status that moved is announced to a watching inbox on the same channel as a new
 * message, so the delivery mark updates in an open conversation; a receipt that moved nothing announces nothing.
 */
final class UpdateConversationDeliveryStatusJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $channelId,
        public readonly string $providerMessageId,
        public readonly DeliveryStatus $status,
    ) {
        $this->onQueue('messaging.logging');
    }

    public function handle(
        ConversationStoreInterface $store,
        TenantRepositoryInterface $tenants,
        TenantSwitcher $switcher,
        ConversationActivityNotifier $activity,
    ): void {
        $tenant = $tenants->getById($this->tenantId);

        $switcher->runForTenant($tenant, function () use ($store, $activity): void {
            $assistantId = $store->updateStatus($this->channelId, $this->providerMessageId, $this->status);

            if (null !== $assistantId) {
                $activity->touched($this->tenantId, $assistantId);
            }
        });
    }
}
