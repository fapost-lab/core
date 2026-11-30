<?php

declare(strict_types=1);

namespace App\Domains\Webhook\Jobs;

use App\Domains\Assistant\Contracts\AssistantRepositoryInterface;
use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Contracts\ContactServiceInterface;
use App\Domains\Contact\Services\InboundContactGate;
use App\Domains\Conversation\Capture\ConversationCaptureFactory;
use App\Domains\Conversation\Contracts\ConversationLoggerInterface;
use App\Domains\Conversation\Enums\DeliveryStatus;
use App\Domains\Flow\Routing\MessageRouter;
use App\Domains\Flow\Routing\RoutingOutcome;
use App\Domains\Tenancy\Queue\RespectsTenantAccessMode;
use App\Domains\Tenancy\Queue\StoppedTenantAction;
use App\Domains\Tenancy\Queue\TenantAccessGatedJob;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Domains\Tenancy\ValueObjects\RuntimeTenant;
use App\Domains\Webhook\Exceptions\AdapterNotFoundException;
use App\Domains\Webhook\Services\ChannelAdapterResolver;
use Carbon\CarbonImmutable;
use Fapost\Foundation\Channel\ChannelInboundAdapterInterface;
use Fapost\Foundation\Channel\InboundEventIgnoredException;
use Fapost\Foundation\Channel\ReportsDeliveryReceiptsInterface;
use Fapost\Foundation\DTO\InboundWebhookPayload;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Webhook ingress job. Performs only transport-level work and then hands
 * off to the {@see MessageRouter}, which owns the full message routing
 * pipeline (commands, typing, lock, session state, execution, cleanup).
 *
 * Execution order (must be strictly preserved):
 *   1. Switch to tenant schema.
 *   2. Resolve the channel adapter; no adapter for the type ends the job (logged, not retried). Apply the delivery
 *      receipts the body carries, when the adapter reports them (ReportsDeliveryReceiptsInterface); a body may
 *      carry a message as well.
 *   3. Normalize raw payload → IncomingMessage via the adapter. An adapter that throws InboundEventIgnoredException
 *      ends the job quietly (debug log only).
 *   4. Resolve the assistant.
 *   5. Ask the active-contact gate; a refused sender is recorded and the job ends
 *      before anything about them is stored.
 *   6. Resolve contact + channel.
 *   7. Delegate to MessageRouter::route().
 *   8. Release-with-delay if the router signalled a transient lock miss
 *      that warrants retrying this job (vs the user-facing busy notice).
 */
final class IncomingMessageJob implements ShouldQueue, TenantAccessGatedJob
{
    use Queueable;

    public int $tries = 5;

    public function __construct(
        public readonly InboundWebhookPayload $payload,
    ) {
    }

    public function accessModeTenantId(): string
    {
        return $this->payload->tenantId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RespectsTenantAccessMode(StoppedTenantAction::Drop)];
    }

    public function handle(
        TenantSwitcher $switcher,
        ChannelAdapterResolver $adapterResolver,
        CurrentAssistantInterface $currentAssistant,
        AssistantRepositoryInterface $assistants,
        ContactServiceInterface $contactService,
        MessageRouter $router,
        ConversationLoggerInterface $conversationLogger,
        ConversationCaptureFactory $captureFactory,
        InboundContactGate $contactGate,
    ): void {
        $tenant = new RuntimeTenant(
            id: $this->payload->tenantId,
            schemaName: $this->payload->schema,
        );

        $switcher->runForTenant(
            $tenant,
            function () use (
                $adapterResolver,
                $currentAssistant,
                $assistants,
                $contactService,
                $router,
                $conversationLogger,
                $captureFactory,
                $contactGate,
            ): void {
                $platform = $this->payload->platform;

                // The channel's integration may be gone since the webhook was accepted (a removed connector): the
                // message is dropped, and a retry would fail the same way.
                try {
                    $adapter = $adapterResolver->resolve($platform);
                } catch (AdapterNotFoundException $exception) {
                    Log::warning('Inbound message dropped: no integration serves the channel type.', [
                        'tenant_id'  => $this->payload->tenantId,
                        'channel_id' => $this->payload->channelId,
                        'platform'   => $platform,
                    ]);

                    return;
                }

                $this->applyDeliveryReceipts($adapter, $conversationLogger);

                // A delivery that is no user's message for the flow (the bot's own message, an edit, a system event)
                // leaves nothing behind: no contact, no transcript, no retry.
                try {
                    $inboundMessage = $adapter->normalize($this->payload->rawPayload);
                } catch (InboundEventIgnoredException $exception) {
                    Log::debug('Inbound delivery ignored by the channel adapter.', [
                        'tenant_id'  => $this->payload->tenantId,
                        'channel_id' => $this->payload->channelId,
                        'platform'   => $platform,
                        'reason'     => $exception->getMessage(),
                    ]);

                    return;
                }

                $assistant = $assistants->findById($this->payload->assistantId);
                $currentAssistant->set($assistant);

                // Stable across retries (ingress receive time), like the transcript's timestamp.
                $receivedAt = CarbonImmutable::createFromTimestamp($this->payload->receivedAt, 'UTC');

                // Before the contact exists: a refused sender leaves no trace but the refusal record.
                if (! $contactGate->admit(
                    tenantId: $this->payload->tenantId,
                    platform: $platform,
                    externalUserId: $inboundMessage->externalUserId,
                    channelId: $this->payload->channelId,
                    occurredAt: $receivedAt,
                )) {
                    return;
                }

                $contact = $contactService->findOrCreate(
                    tenantId: $this->payload->tenantId,
                    platform: $platform,
                    externalId: $inboundMessage->externalUserId,
                    meta: $inboundMessage->payload,
                    defaultLanguage: $assistant->default_language,
                );

                // Meta is written only when the contact is created, so a phone shared later is stored here.
                $sharedPhone = $inboundMessage->payload['phone'] ?? null;

                if (is_string($sharedPhone) && '' !== $sharedPhone) {
                    $contactService->rememberPhone($contact, $sharedPhone);
                }

                $contactService->findOrCreateChannelContact(
                    contact: $contact,
                    channelId: $this->payload->channelId,
                );

                $channel = Channel::query()->findOrFail($this->payload->channelId);

                // Capture the inbound message BEFORE routing: messages the
                // drop-policy discards under concurrency are still real user
                // messages and must land in the transcript regardless of whether
                // a flow ran (spec §7.1).
                $conversationLogger->log(
                    $captureFactory->forInbound(
                        tenantId: $this->payload->tenantId,
                        assistantId: (string) $assistant->getKey(),
                        contactId: (string) $contact->getKey(),
                        channelId: $this->payload->channelId,
                        message: $inboundMessage,
                        idempotencyKey: $this->payload->idempotencyKey,
                        // Stable across retries so a retried delivery dedups on the
                        // transcript unique index instead of inserting a duplicate row.
                        occurredAt: $receivedAt,
                    ),
                );

                $outcome = $router->route(
                    contact: $contact,
                    message: $inboundMessage,
                    assistant: $assistant,
                    channel: $channel,
                );

                if ($this->shouldRetry($outcome)) {
                    $this->release($this->lockMissDelay($this->attempts()));
                }
            }
        );
    }

    private function applyDeliveryReceipts(ChannelInboundAdapterInterface $adapter, ConversationLoggerInterface $conversationLogger): void
    {
        if (! $adapter instanceof ReportsDeliveryReceiptsInterface) {
            return;
        }

        // A receipt only updates the transcript: whatever goes wrong reading it must not stop a message the same body
        // carries, nor retry the job.
        try {
            foreach ($adapter->deliveryReceipts($this->payload->rawPayload) as $receipt) {
                $conversationLogger->updateDeliveryStatus(
                    $this->payload->channelId,
                    $receipt->providerMessageId,
                    DeliveryStatus::fromReceipt($receipt->status),
                );
            }
        } catch (Throwable $exception) {
            Log::warning('Delivery receipts of an inbound delivery could not be read.', [
                'tenant_id'  => $this->payload->tenantId,
                'channel_id' => $this->payload->channelId,
                'platform'   => $this->payload->platform,
                'error'      => $exception->getMessage(),
            ]);
        }
    }

    private function shouldRetry(RoutingOutcome $outcome): bool
    {
        // Retry only on engine-level lock contention so the worker doesn't
        // spin on a stuck session. User-facing busy drop ('lock_timeout')
        // already informed the contact — no retry needed.
        return $outcome->wasDropped() && 'engine_lock_timeout' === $outcome->reason;
    }

    private function lockMissDelay(int $attempt): int
    {
        return match ($attempt) {
            1       => 1,
            2       => 2,
            3       => 5,
            default => 10,
        };
    }
}
