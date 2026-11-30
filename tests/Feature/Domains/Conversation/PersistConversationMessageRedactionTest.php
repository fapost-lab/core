<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Conversation;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Channels\Enums\ChannelTypeEnum;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\ChannelContact;
use App\Domains\Contact\Models\Contact;
use App\Domains\Conversation\Capture\ConversationCaptureFactory;
use App\Domains\Conversation\Contracts\ConversationLoggerInterface;
use App\Domains\Conversation\Contracts\ConversationReplyServiceInterface;
use App\Domains\Conversation\Contracts\ConversationStoreInterface;
use App\Domains\Conversation\Contracts\MessageRedactorInterface;
use App\Domains\Conversation\DTO\ConversationRef;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\Enums\DeliveryStatus;
use App\Domains\Conversation\Enums\MessageContentType;
use App\Domains\Conversation\Enums\MessageDirection;
use App\Domains\Conversation\Enums\MessageOrigin;
use App\Domains\Conversation\Enums\MessageSenderType;
use App\Domains\Conversation\Jobs\PersistConversationMessageJob;
use App\Domains\Conversation\Models\Conversation;
use App\Domains\Tenancy\Settings\TenantSettings;
use Carbon\CarbonImmutable;
use Fapost\Foundation\Messaging\DeliveryResult;
use Fapost\Foundation\Messaging\MessageSenderInterface as OutboundMessageSenderInterface;
use Fapost\Foundation\Messaging\OutboundMessage;
use Illuminate\Support\Facades\Bus;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Feature\FeatureTestCase;
use Tests\Support\MarkingMessageRedactor;
use Tests\Support\MaskingMessageRedactor;
use Tests\Support\ThrowingMessageRedactor;

/**
 * The persist job runs the tagged redactors over a message's text and payload before the store sees it; nothing
 * registered means nothing changes, and what was sent to the channel is never touched.
 */
final class PersistConversationMessageRedactionTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $settings                       = new TenantSettings();
        $settings->conversation_logging = true;
        $settings->save();
        $this->app->forgetScopedInstances();
    }

    public function test_without_a_redactor_the_store_gets_the_message_as_it_was(): void
    {
        $original = $this->entry();
        $stored   = $this->persist($original);

        $this->assertSame($original->text, $stored->text);
        $this->assertSame($original->payload, $stored->payload);
    }

    public function test_a_tagged_redactor_rewrites_text_and_payload_and_leaves_the_rest(): void
    {
        $this->app->tag([MaskingMessageRedactor::class], MessageRedactorInterface::TAG);

        $original = $this->entry();
        $ref      = null;
        $stored   = $this->persist($original, $ref);

        $this->assertSame('call me on ###-####', $stored->text);
        $this->assertSame(['phone' => '[phone]', 'keep' => 'value'], $stored->payload);
        $this->assertSame($original->idempotencyKey, $stored->idempotencyKey);
        $this->assertSame($original->occurredAt, $stored->occurredAt);
        $this->assertSame($original->direction, $stored->direction);
        $this->assertEquals($original->ref(), $ref);
        $this->assertEquals($original->ref(), $stored->ref());
        $this->assertSame($original->media, $stored->media);
    }

    public function test_redactors_run_in_registration_order(): void
    {
        $this->app->bind('redactor.a', fn (): MarkingMessageRedactor => new MarkingMessageRedactor('A'));
        $this->app->bind('redactor.b', fn (): MarkingMessageRedactor => new MarkingMessageRedactor('B'));
        $this->app->tag(['redactor.a', 'redactor.b'], MessageRedactorInterface::TAG);

        $stored = $this->persist($this->entry());

        $this->assertSame('call me on 555-1234AB', $stored->text);
    }

    public function test_a_throwing_redactor_fails_the_job_and_nothing_is_stored(): void
    {
        $this->app->tag([ThrowingMessageRedactor::class], MessageRedactorInterface::TAG);

        $store = Mockery::mock(ConversationStoreInterface::class);
        $store->shouldNotReceive('ensureConversation');
        $store->shouldNotReceive('appendMessage');
        $this->app->instance(ConversationStoreInterface::class, $store);

        $this->expectException(RuntimeException::class);

        $this->app->call([new PersistConversationMessageJob($this->entry()), 'handle']);
    }

    public function test_an_operator_reply_is_sent_raw_and_stored_redacted(): void
    {
        Bus::fake([PersistConversationMessageJob::class]);
        $this->app->tag([MaskingMessageRedactor::class], MessageRedactorInterface::TAG);

        [$conversation, $contact, $channel] = $this->threadWithLinkedContact();

        $sent = null;
        $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('send')->once()->andReturnUsing(function (OutboundMessage $message) use (&$sent): DeliveryResult {
                $sent = $message;

                return new DeliveryResult(sent: true, providerMessageId: 'provider-1');
            });
        });

        $result = app(ConversationReplyServiceInterface::class)->send($conversation, 'my card is 4111', 'staff-1');

        // The real MessageSender's single capture site, replayed: it hands the delivered message to the logger.
        $logEntry = app(ConversationCaptureFactory::class)->forOutbound($sent, $result);
        $this->assertInstanceOf(MessageLogEntry::class, $logEntry);
        app(ConversationLoggerInterface::class)->log($logEntry);

        $this->assertSame('my card is 4111', $sent->payload->text);

        $job = null;
        Bus::assertDispatched(PersistConversationMessageJob::class, function (PersistConversationMessageJob $dispatched) use (&$job): bool {
            $job = $dispatched;

            return true;
        });

        $stored = null;
        $store  = Mockery::mock(ConversationStoreInterface::class);
        $store->shouldReceive('ensureConversation')->once()->andReturn('conv-1');
        $store->shouldReceive('appendMessage')->once()->andReturnUsing(function (string $id, MessageLogEntry $entry) use (&$stored): string {
            $stored = $entry;

            return 'msg-1';
        });
        $this->app->instance(ConversationStoreInterface::class, $store);

        $this->app->call([$job, 'handle']);

        $this->assertSame('my card is ####', $stored->text);
    }

    private function persist(MessageLogEntry $entry, ?ConversationRef &$ref = null): MessageLogEntry
    {
        $stored = null;
        $store  = Mockery::mock(ConversationStoreInterface::class);
        $store->shouldReceive('ensureConversation')->once()->andReturnUsing(function (ConversationRef $given) use (&$ref): string {
            $ref = $given;

            return 'conv-1';
        });
        $store->shouldReceive('appendMessage')->once()->andReturnUsing(function (string $id, MessageLogEntry $given) use (&$stored): string {
            $stored = $given;

            return 'msg-1';
        });
        $this->app->instance(ConversationStoreInterface::class, $store);

        $this->app->call([new PersistConversationMessageJob($entry), 'handle']);

        $this->assertInstanceOf(MessageLogEntry::class, $stored);

        return $stored;
    }

    private function entry(): MessageLogEntry
    {
        return new MessageLogEntry(
            tenantId: self::TENANT_ID,
            assistantId: 'assistant-1',
            contactId: 'contact-1',
            channelId: 'channel-1',
            platform: 'telegram',
            direction: MessageDirection::Inbound,
            senderType: MessageSenderType::Contact,
            contentType: MessageContentType::Text,
            text: 'call me on 555-1234',
            payload: ['phone' => '555-1234', 'keep' => 'value'],
            media: [],
            providerMessageId: 'p-1',
            replyToProviderMessageId: null,
            origin: MessageOrigin::Flow,
            originRef: [],
            idempotencyKey: 'update-1',
            status: DeliveryStatus::Received,
            occurredAt: CarbonImmutable::parse('2026-06-15 10:00:00', 'UTC'),
        );
    }

    /**
     * @return array{0: Conversation, 1: Contact, 2: Channel}
     */
    private function threadWithLinkedContact(): array
    {
        $assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
        $contact   = Contact::factory()->forTenant(self::TENANT_ID)->create(['external_id' => 'chat-123']);
        $channel   = Channel::withoutEvents(fn (): Channel => Channel::factory()->create([
            'assistant_id' => $assistant->getKey(),
            'tenant_id'    => self::TENANT_ID,
            'type'         => ChannelTypeEnum::Telegram,
            'token'        => 'bot-token',
            'is_active'    => true,
        ]));

        ChannelContact::query()->create([
            'contact_id'          => $contact->getKey(),
            'channel_id'          => $channel->getKey(),
            'last_interaction_at' => now(),
        ]);

        $conversation = Conversation::query()->create([
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $assistant->getKey(),
            'contact_id'   => $contact->getKey(),
            'channel_id'   => $channel->getKey(),
            'platform'     => 'telegram',
        ]);

        return [$conversation, $contact, $channel];
    }
}
