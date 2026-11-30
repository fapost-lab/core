<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Webhook;

use App\Domains\Assistant\Contracts\AssistantRepositoryInterface;
use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Channels\Contracts\ChannelRegistryInterface;
use App\Domains\Contact\Contracts\ContactServiceInterface;
use App\Domains\Contact\Services\InboundContactGate;
use App\Domains\Conversation\Capture\ConversationCaptureFactory;
use App\Domains\Conversation\Contracts\ConversationLoggerInterface;
use App\Domains\Conversation\Enums\DeliveryStatus;
use App\Domains\Flow\Routing\MessageRouter;
use App\Domains\Tenancy\Contracts\TenantDatabaseManagerInterface;
use App\Domains\Tenancy\Services\TenantContext;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Domains\Webhook\Jobs\IncomingMessageJob;
use App\Domains\Webhook\Services\ChannelAdapterResolver;
use Fapost\Foundation\Channel\ChannelInboundAdapterInterface;
use Fapost\Foundation\Channel\InboundEventIgnoredException;
use Fapost\Foundation\Channel\Ingress\IngressSpec;
use Fapost\Foundation\Channel\ReportsDeliveryReceiptsInterface;
use Fapost\Foundation\DTO\InboundWebhookPayload;
use Fapost\Foundation\DTO\IncomingMessage;
use Fapost\Foundation\Messaging\DeliveryReceipt;
use Fapost\Foundation\Messaging\DeliveryReceiptStatus;
use Illuminate\Support\Facades\Bus;
use LogicException;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Smoke tests for the webhook ingress job. The full message routing
 * pipeline (commands, typing, lock, session state, execution) is tested
 * separately in {@see \Tests\Unit\Domains\Flow\Routing\MessageRouterTest}.
 */
final class IncomingMessageJobTest extends TestCase
{
    public function test_dispatch_carries_payload_and_uses_expected_retry_settings(): void
    {
        Bus::fake();

        IncomingMessageJob::dispatch($this->payload());

        Bus::assertDispatched(
            IncomingMessageJob::class,
            static fn (IncomingMessageJob $job): bool => 5 === $job->tries
                && 'tenant-1' === $job->payload->tenantId
                && 'assistant-1' === $job->payload->assistantId
                && 'channel-1' === $job->payload->channelId
                && 'main' === $job->payload->schema
                && 'tg:channel-1:up-1' === $job->payload->idempotencyKey
        );
    }

    public function test_a_receipt_only_delivery_updates_the_status_of_its_channel_and_ends_the_job(): void
    {
        $adapter = new class () implements ChannelInboundAdapterInterface, ReportsDeliveryReceiptsInterface {
            public function deliveryReceipts(array $payload): array
            {
                return [
                    new DeliveryReceipt('pm-1', DeliveryReceiptStatus::Delivered),
                    new DeliveryReceipt('pm-2', DeliveryReceiptStatus::Failed),
                ];
            }

            public function normalize(array $payload): IncomingMessage
            {
                throw new InboundEventIgnoredException('receipt only');
            }

            public function ingressSpec(): IngressSpec
            {
                throw new LogicException('not used');
            }
        };

        $logger = Mockery::mock(ConversationLoggerInterface::class);
        $logger->shouldReceive('updateDeliveryStatus')->once()->with('channel-1', 'pm-1', DeliveryStatus::Delivered);
        $logger->shouldReceive('updateDeliveryStatus')->once()->with('channel-1', 'pm-2', DeliveryStatus::Failed);
        $logger->shouldNotReceive('log');

        $this->runJob($adapter, $logger);
    }

    public function test_a_receipt_that_cannot_be_read_does_not_stop_the_message_in_the_same_body(): void
    {
        $adapter = new class () implements ChannelInboundAdapterInterface, ReportsDeliveryReceiptsInterface {
            public bool $normalized = false;

            public function deliveryReceipts(array $payload): array
            {
                return [new DeliveryReceipt('', DeliveryReceiptStatus::Read)];
            }

            public function normalize(array $payload): IncomingMessage
            {
                $this->normalized = true;

                throw new InboundEventIgnoredException('ignored');
            }

            public function ingressSpec(): IngressSpec
            {
                throw new LogicException('not used');
            }
        };

        $logger = Mockery::mock(ConversationLoggerInterface::class);
        $logger->shouldNotReceive('updateDeliveryStatus');
        $logger->shouldNotReceive('log');

        $this->runJob($adapter, $logger);

        $this->assertTrue($adapter->normalized);
    }

    public function test_an_adapter_without_receipts_does_not_touch_delivery_status(): void
    {
        $adapter = new class () implements ChannelInboundAdapterInterface {
            public function normalize(array $payload): IncomingMessage
            {
                throw new InboundEventIgnoredException('ignored');
            }

            public function ingressSpec(): IngressSpec
            {
                throw new LogicException('not used');
            }
        };

        $logger = Mockery::mock(ConversationLoggerInterface::class);
        $logger->shouldNotReceive('updateDeliveryStatus');
        $logger->shouldNotReceive('log');

        $this->runJob($adapter, $logger);
    }

    private function runJob(ChannelInboundAdapterInterface $adapter, ConversationLoggerInterface $logger): void
    {
        $registry = Mockery::mock(ChannelRegistryInterface::class);
        $registry->shouldReceive('adapter')->andReturn($adapter);

        $database = Mockery::mock(TenantDatabaseManagerInterface::class);
        $database->shouldReceive('switchTo');
        $database->shouldReceive('restore');

        $permissions = Mockery::mock(PermissionRegistrar::class);
        $permissions->shouldReceive('clearPermissionsCollection');

        (new IncomingMessageJob($this->payload()))->handle(
            new TenantSwitcher(new TenantContext(), $database, $permissions),
            new ChannelAdapterResolver($registry),
            Mockery::mock(CurrentAssistantInterface::class),
            Mockery::mock(AssistantRepositoryInterface::class),
            Mockery::mock(ContactServiceInterface::class),
            $this->app->make(MessageRouter::class),
            $logger,
            $this->app->make(ConversationCaptureFactory::class),
            $this->app->make(InboundContactGate::class),
        );
    }

    private function payload(): InboundWebhookPayload
    {
        return new InboundWebhookPayload(
            tenantId: 'tenant-1',
            schema: 'main',
            assistantId: 'assistant-1',
            channelId: 'channel-1',
            platform: 'telegram',
            rawPayload: ['update_id' => 1],
            idempotencyKey: 'tg:channel-1:up-1',
            receivedAt: 1_700_000_000,
        );
    }
}
