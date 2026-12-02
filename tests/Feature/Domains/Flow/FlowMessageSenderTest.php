<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Flow;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Channels\Enums\ChannelTypeEnum;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\ChannelContact;
use App\Domains\Contact\Models\Contact;
use App\Domains\Conversation\Capture\ConversationCaptureFactory;
use App\Domains\Conversation\Contracts\ConversationLoggerInterface;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\Enums\DeliveryStatus;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Services\FlowMessageSender;
use App\Domains\Flow\Support\CallbackDataCodec;
use App\Domains\Media\Contracts\MediaDispatcherInterface;
use App\Domains\Media\DTO\DispatchResult;
use App\Domains\Media\DTO\PublicMediaLink;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaBlob;
use App\Domains\Media\Models\MediaFile;
use Carbon\CarbonImmutable;
use Fapost\Foundation\Media\Enums\MediaKind;
use Fapost\Foundation\Messaging\ButtonAction;
use Fapost\Foundation\Messaging\ButtonSet;
use Fapost\Foundation\Messaging\DeliveryResult;
use Fapost\Foundation\Messaging\MessageSenderInterface as OutboundMessageSenderInterface;
use Fapost\Foundation\Quota\Exceptions\VolumeLimitReachedException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;
use Tests\Support\FakeUsageMeter;
use Tests\Support\UsageGates;

final class FlowMessageSenderTest extends FeatureTestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function payloadsWithoutTheirDeliveryKeys(): array
    {
        return [
            'no idempotency key' => [['node_id' => 'node-1']],
            'an empty node id'   => [['node_id' => '', 'idempotency_key' => 'idem-1']],
        ];
    }
    public function test_it_builds_inline_keyboard_payload_for_latest_active_channel(): void
    {
        $tenantId  = '00000000-0000-0000-0000-000000000001';
        $assistant = Assistant::factory()->create(['tenant_id' => $tenantId]);
        $contact   = Contact::factory()->forTenant($tenantId)->create([
            'external_id' => 'chat-123',
        ]);

        $channel = Channel::withoutEvents(fn (): Channel => Channel::factory()->create([
            'assistant_id' => $assistant->getKey(),
            'tenant_id'    => $tenantId,
            'type'         => ChannelTypeEnum::Telegram,
            'token'        => 'bot-token',
            'is_active'    => true,
        ]));

        ChannelContact::query()->create([
            'contact_id'          => $contact->getKey(),
            'channel_id'          => $channel->getKey(),
            'last_interaction_at' => now(),
        ]);

        $definition = FlowDefinition::query()->create([
            'tenant_id' => $tenantId,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Test Flow',
            'nodes'     => [],
            'edges'     => [],
            'is_active' => true,
        ]);

        $session = FlowSession::query()->create([
            'tenant_id'          => $tenantId,
            'assistant_id'       => $assistant->getKey(),
            'contact_id'         => $contact->getKey(),
            'flow_definition_id' => (string) $definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => 'node-1',
            'state'              => [],
            'status'             => 'active',
            'version'            => 1,
        ]);

        $sender = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock) use ($session): void {
            $mock->shouldReceive('send')->once()->withArgs(function ($message) use ($session): bool {
                $buttons = $message->payload->buttons;

                return 'chat-123' === $message->chatId
                    && 'keyboard' === $message->payload->type
                    && 'Choose' === $message->payload->text
                    && (string) $session->getKey() === $message->metadata['flow_session_id']
                    && null === $message->payload->keyboard
                    && $buttons instanceof ButtonSet
                    && $buttons->expectsCallback()
                    && 1 === count($buttons->rows)
                    && 1 === count($buttons->rows[0])
                    && 'Yes' === $buttons->rows[0][0]->label
                    && ButtonAction::Callback === $buttons->rows[0][0]->action
                    && CallbackDataCodec::encode(
                        (string) $session->getKey(),
                        '11111111-1111-4111-8111-111111111111',
                    ) === $buttons->rows[0][0]->payload;
            })->andReturn(new DeliveryResult(sent: true, providerMessageId: 'provider-1'));
        });

        $flowSender = new FlowMessageSender(
            $sender,
            Mockery::mock(MediaDispatcherInterface::class),
            $this->recordingLogger(),
            new ConversationCaptureFactory(),
            UsageGates::gate(),
        );

        $providerMessageId = $flowSender->send($tenantId, (string) $contact->getKey(), (string) $session->getKey(), [
            'node_id'         => 'node-1',
            'idempotency_key' => 'idem-1',
            'session_id'      => (string) $session->getKey(),
            'content_type'    => 'text_with_keyboard',
            'keyboard_mode'   => 'inline',
            'text'            => 'Choose',
            'buttons'         => [
                [
                    'id'    => '11111111-1111-4111-8111-111111111111',
                    'label' => 'Yes',
                    'value' => 'yes',
                    'row'   => 0,
                    'order' => 0,
                ],
            ],
        ]);

        $this->assertSame('provider-1', $providerMessageId);
    }

    public function test_a_hosted_form_links_token_goes_to_the_contact_but_not_into_the_transcript(): void
    {
        $tenantId  = '00000000-0000-0000-0000-000000000001';
        $assistant = Assistant::factory()->create(['tenant_id' => $tenantId]);
        $contact   = Contact::factory()->forTenant($tenantId)->create(['external_id' => 'chat-123']);
        $channel   = Channel::withoutEvents(fn (): Channel => Channel::factory()->create([
            'assistant_id' => $assistant->getKey(),
            'tenant_id'    => $tenantId,
            'type'         => ChannelTypeEnum::Telegram,
            'token'        => 'bot-token',
            'is_active'    => true,
        ]));
        ChannelContact::query()->create(['contact_id' => $contact->getKey(), 'channel_id' => $channel->getKey(), 'last_interaction_at' => now()]);
        $session = FlowSession::query()->create([
            'tenant_id'          => $tenantId,
            'assistant_id'       => $assistant->getKey(),
            'contact_id'         => $contact->getKey(),
            'flow_definition_id' => (string) FlowDefinition::query()->create([
                'tenant_id' => $tenantId, 'flow_id' => (string) Str::uuid(), 'version' => 1, 'name' => 'Form', 'nodes' => [], 'edges' => [], 'is_active' => true,
            ])->getKey(),
            'flow_version'    => 1,
            'current_node_id' => 'form-1',
            'state'           => [],
            'status'          => 'active',
            'version'         => 1,
        ]);

        $text    = "Fill this in\n\nhttps://acme.fapost.test/f/v1.eyJpZCI6IngifQ.c2lnbmF0dXJl-_";
        $entries = [];
        $sender  = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock) use ($text, &$entries): void {
            $mock->shouldReceive('send')->once()->andReturnUsing(function ($message) use ($text, &$entries): DeliveryResult {
                $this->assertSame($text, $message->payload->text);
                $this->assertSame("Fill this in\n\nhttps://acme.fapost.test/f/…", $message->metadata['transcript_text']);
                $entries[] = new ConversationCaptureFactory()->forOutbound($message, new DeliveryResult(sent: true, providerMessageId: 'p-1'));

                return new DeliveryResult(sent: true, providerMessageId: 'p-1');
            });
        });

        new FlowMessageSender($sender, Mockery::mock(MediaDispatcherInterface::class), $this->recordingLogger(), new ConversationCaptureFactory(), UsageGates::gate())
            ->send($tenantId, (string) $contact->getKey(), (string) $session->getKey(), [
                'node_id'         => 'form-1',
                'idempotency_key' => 'idem-1',
                'content_type'    => 'text',
                'text'            => $text,
            ]);

        $this->assertSame("Fill this in\n\nhttps://acme.fapost.test/f/…", $entries[0]?->text);
    }

    public function test_it_builds_reply_keyboard_payload_for_active_channel(): void
    {
        $tenantId  = '00000000-0000-0000-0000-000000000002';
        $assistant = Assistant::factory()->create(['tenant_id' => $tenantId]);
        $contact   = Contact::factory()->forTenant($tenantId)->create(['external_id' => 'chat-456']);

        $channel = Channel::withoutEvents(fn (): Channel => Channel::factory()->create([
            'assistant_id' => $assistant->getKey(),
            'tenant_id'    => $tenantId,
            'type'         => ChannelTypeEnum::Telegram,
            'token'        => 'bot-token-2',
            'is_active'    => true,
        ]));

        ChannelContact::query()->create([
            'contact_id'          => $contact->getKey(),
            'channel_id'          => $channel->getKey(),
            'last_interaction_at' => now(),
        ]);

        $definition = FlowDefinition::query()->create([
            'tenant_id' => $tenantId,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Reply Test Flow',
            'nodes'     => [],
            'edges'     => [],
            'is_active' => true,
        ]);

        $session = FlowSession::query()->create([
            'tenant_id'          => $tenantId,
            'assistant_id'       => $assistant->getKey(),
            'contact_id'         => $contact->getKey(),
            'flow_definition_id' => (string) $definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => 'node-reply',
            'state'              => [],
            'status'             => 'active',
            'version'            => 1,
        ]);

        $sender = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')->once()->withArgs(function ($message): bool {
                $buttons = $message->payload->buttons;

                return 'keyboard' === $message->payload->type
                    && null === $message->payload->keyboard
                    && $buttons instanceof ButtonSet
                    && ! $buttons->expectsCallback()
                    && 'Option 1' === $buttons->rows[0][0]->label
                    && ButtonAction::Reply === $buttons->rows[0][0]->action
                    && null === $buttons->rows[0][0]->payload;
            })->andReturn(new DeliveryResult(sent: true, providerMessageId: 'provider-reply'));
        });

        $flowSender = new FlowMessageSender(
            $sender,
            Mockery::mock(MediaDispatcherInterface::class),
            $this->recordingLogger(),
            new ConversationCaptureFactory(),
            UsageGates::gate(),
        );

        $providerMessageId = $flowSender->send($tenantId, (string) $contact->getKey(), (string) $session->getKey(), [
            'node_id'         => 'node-reply',
            'idempotency_key' => 'idem-reply',
            'session_id'      => (string) $session->getKey(),
            'content_type'    => 'text_with_keyboard',
            'keyboard_mode'   => 'reply',
            'text'            => 'Choose an option',
            'buttons'         => [
                [
                    'id'    => '44444444-4444-4444-8444-444444444444',
                    'label' => 'Option 1',
                    'value' => 'opt1',
                    'row'   => 0,
                    'order' => 0,
                ],
            ],
        ]);

        $this->assertSame('provider-reply', $providerMessageId);
    }

    public function test_it_builds_image_payload_with_caption(): void
    {
        $tenantId  = '00000000-0000-0000-0000-000000000003';
        $assistant = Assistant::factory()->create(['tenant_id' => $tenantId]);
        $contact   = Contact::factory()->forTenant($tenantId)->create(['external_id' => 'chat-789']);

        $channel = Channel::withoutEvents(fn (): Channel => Channel::factory()->create([
            'assistant_id' => $assistant->getKey(),
            'tenant_id'    => $tenantId,
            'type'         => ChannelTypeEnum::Telegram,
            'token'        => 'bot-token-3',
            'is_active'    => true,
        ]));

        ChannelContact::query()->create([
            'contact_id'          => $contact->getKey(),
            'channel_id'          => $channel->getKey(),
            'last_interaction_at' => now(),
        ]);

        $definition = FlowDefinition::query()->create([
            'tenant_id' => $tenantId,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Image Test Flow',
            'nodes'     => [],
            'edges'     => [],
            'is_active' => true,
        ]);

        $session = FlowSession::query()->create([
            'tenant_id'          => $tenantId,
            'assistant_id'       => $assistant->getKey(),
            'contact_id'         => $contact->getKey(),
            'flow_definition_id' => (string) $definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => 'node-img',
            'state'              => [],
            'status'             => 'active',
            'version'            => 1,
        ]);

        $blob = MediaBlob::query()->create([
            'tenant_id'    => $tenantId,
            'content_hash' => str_repeat('a', 64),
            'storage_path' => 'tenants/test/media/foo.jpg',
            'storage_disk' => 'local',
            'size'         => 100,
            'mime_type'    => 'image/jpeg',
        ]);

        $mediaFile = MediaFile::query()->create([
            'tenant_id' => $tenantId,
            'blob_id'   => $blob->id,
            'name'      => 'photo.jpg',
            'kind'      => MediaKind::Image,
            'metadata'  => [],
            'source'    => MediaSource::Upload,
        ]);

        $sender = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')->once()->withArgs(
                fn ($message): bool => 'photo' === $message->payload->type
                                       && 'cached-file-id' === ($message->payload->media['photo'] ?? null)
                    && 'Nice photo' === $message->payload->text
            )->andReturn(new DeliveryResult(sent: true, providerMessageId: 'provider-img'));
        });

        $dispatcher = Mockery::mock(MediaDispatcherInterface::class);
        $dispatcher->shouldReceive('ensureUploadedToChannel')->once()->andReturn(
            new DispatchResult(providerFileId: 'cached-file-id', alreadyDelivered: false),
        );

        $flowSender        = new FlowMessageSender($sender, $dispatcher, $this->recordingLogger(), new ConversationCaptureFactory(), UsageGates::gate());
        $providerMessageId = $flowSender->send($tenantId, (string) $contact->getKey(), (string) $session->getKey(), [
            'node_id'         => 'node-img',
            'idempotency_key' => 'idem-img',
            'session_id'      => (string) $session->getKey(),
            'content_type'    => 'image',
            'media_file_id'   => $mediaFile->id,
            'caption'         => 'Nice photo',
        ]);

        $this->assertSame('provider-img', $providerMessageId);
    }

    public function test_a_link_channel_gets_the_public_link_in_the_media_payload(): void
    {
        $tenantId  = '00000000-0000-0000-0000-000000000003';
        $assistant = Assistant::factory()->create(['tenant_id' => $tenantId]);
        $contact   = Contact::factory()->forTenant($tenantId)->create(['external_id' => 'chat-link']);

        $channel = Channel::withoutEvents(fn (): Channel => Channel::factory()->create([
            'assistant_id' => $assistant->getKey(),
            'tenant_id'    => $tenantId,
            'type'         => 'viber',
            'token'        => 'token-link',
            'is_active'    => true,
        ]));

        ChannelContact::query()->create([
            'contact_id'          => $contact->getKey(),
            'channel_id'          => $channel->getKey(),
            'last_interaction_at' => now(),
        ]);

        $definition = FlowDefinition::query()->create([
            'tenant_id' => $tenantId,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Link Flow',
            'nodes'     => [],
            'edges'     => [],
            'is_active' => true,
        ]);

        $session = FlowSession::query()->create([
            'tenant_id'          => $tenantId,
            'assistant_id'       => $assistant->getKey(),
            'contact_id'         => $contact->getKey(),
            'flow_definition_id' => (string) $definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => 'node-img',
            'state'              => [],
            'status'             => 'active',
            'version'            => 1,
        ]);

        $blob = MediaBlob::query()->create([
            'tenant_id'    => $tenantId,
            'content_hash' => str_repeat('b', 64),
            'storage_path' => 'tenants/test/media/link.jpg',
            'storage_disk' => 'local',
            'size'         => 100,
            'mime_type'    => 'image/jpeg',
        ]);

        $mediaFile = MediaFile::query()->create([
            'tenant_id' => $tenantId,
            'blob_id'   => $blob->id,
            'name'      => 'photo.jpg',
            'kind'      => MediaKind::Image,
            'metadata'  => [],
            'source'    => MediaSource::Upload,
        ]);

        $sender = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')->once()->withArgs(
                fn ($message): bool => 'photo' === $message->payload->type
                                       && 'Nice photo' === $message->payload->text
                                       && [
                                           'url'       => 'https://main.example.test/media/public/f/1/sig/photo.jpeg',
                                           'mime_type' => 'image/jpeg',
                                           'size'      => 100,
                                           'file_name' => 'photo.jpeg',
                                           'kind'      => 'image',
                                       ] === $message->payload->media
            )->andReturn(new DeliveryResult(sent: true, providerMessageId: 'provider-link'));
        });

        $dispatcher = Mockery::mock(MediaDispatcherInterface::class);
        $dispatcher->shouldReceive('ensureUploadedToChannel')->once()->andReturn(
            new DispatchResult(providerFileId: null, publicLink: new PublicMediaLink(
                url: 'https://main.example.test/media/public/f/1/sig/photo.jpeg',
                expiresAt: CarbonImmutable::now()->addHour(),
                mimeType: 'image/jpeg',
                size: 100,
                fileName: 'photo.jpeg',
                kind: MediaKind::Image,
            )),
        );

        $flowSender        = new FlowMessageSender($sender, $dispatcher, $this->recordingLogger(), new ConversationCaptureFactory(), UsageGates::gate());
        $providerMessageId = $flowSender->send($tenantId, (string) $contact->getKey(), (string) $session->getKey(), [
            'node_id'         => 'node-img',
            'idempotency_key' => 'idem-link',
            'session_id'      => (string) $session->getKey(),
            'content_type'    => 'image',
            'media_file_id'   => $mediaFile->id,
            'caption'         => 'Nice photo',
        ]);

        $this->assertSame('provider-link', $providerMessageId);
    }

    public function test_image_send_skips_outbound_when_dispatcher_already_delivered(): void
    {
        $tenantId  = '00000000-0000-0000-0000-000000000001';
        $assistant = Assistant::factory()->create(['tenant_id' => $tenantId]);
        $contact   = Contact::factory()->forTenant($tenantId)->create([
            'external_id' => 'chat-uas',
        ]);

        $channel = Channel::withoutEvents(fn (): Channel => Channel::factory()->create([
            'assistant_id' => $assistant->getKey(),
            'tenant_id'    => $tenantId,
            'type'         => ChannelTypeEnum::Telegram,
            'token'        => 'bot-token',
            'is_active'    => true,
        ]));

        ChannelContact::query()->create([
            'contact_id'          => $contact->getKey(),
            'channel_id'          => $channel->getKey(),
            'last_interaction_at' => now(),
        ]);

        $definition = FlowDefinition::query()->create([
            'tenant_id' => $tenantId,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Test Flow',
            'nodes'     => [],
            'edges'     => [],
            'is_active' => true,
        ]);

        $session = FlowSession::query()->create([
            'tenant_id'          => $tenantId,
            'contact_id'         => $contact->getKey(),
            'assistant_id'       => $assistant->getKey(),
            'flow_id'            => $definition->flow_id,
            'flow_definition_id' => (string)$definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => 'node-uas',
            'state'              => [],
            'status'             => 'active',
            'version'            => 1,
        ]);

        $blob = MediaBlob::query()->create([
            'tenant_id'    => $tenantId,
            'content_hash' => str_repeat('b', 64),
            'storage_path' => 'tenants/test/media/bar.jpg',
            'storage_disk' => 'local',
            'size'         => 50,
            'mime_type'    => 'image/jpeg',
        ]);

        $mediaFile = MediaFile::query()->create([
            'tenant_id' => $tenantId,
            'blob_id'   => $blob->id,
            'name'      => 'bar.jpg',
            'kind'      => MediaKind::Image,
            'metadata'  => [],
            'source'    => MediaSource::Upload,
        ]);

        $sender = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('send');
        });

        $dispatcher = Mockery::mock(MediaDispatcherInterface::class);
        $dispatcher->shouldReceive('ensureUploadedToChannel')->once()->andReturn(
            new DispatchResult(
                providerFileId: 'tg-file-id',
                alreadyDelivered: true,
                deliveredMessageId: '999',
            ),
        );

        $logger     = $this->recordingLogger();
        $flowSender = new FlowMessageSender($sender, $dispatcher, $logger, new ConversationCaptureFactory(), UsageGates::gate());

        $providerMessageId = $flowSender->send($tenantId, (string)$contact->getKey(), (string)$session->getKey(), [
            'node_id'         => 'node-uas',
            'idempotency_key' => 'idem-uas',
            'session_id'      => (string)$session->getKey(),
            'content_type'    => 'image',
            'media_file_id'   => $mediaFile->id,
            'caption'         => null,
        ]);

        $this->assertSame('999', $providerMessageId);

        // The upload-as-send path bypasses MessageSender, so FlowMessageSender must
        // capture the outbound transcript itself.
        $this->assertCount(1, $logger->entries);
        $entry = $logger->entries[0];
        $this->assertSame('999', $entry->providerMessageId);
        $this->assertSame((string)$contact->getKey(), $entry->contactId);
        $this->assertSame((string)$assistant->getKey(), $entry->assistantId);
    }

    public function test_media_send_refused_by_the_volume_limit_does_not_upload_or_deliver(): void
    {
        [$tenantId, $contact, $session, $mediaFile] = $this->mediaScenario('c');

        $sender = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('send');
        });
        $dispatcher = Mockery::mock(MediaDispatcherInterface::class);
        $dispatcher->shouldNotReceive('ensureUploadedToChannel');

        $meter      = FakeUsageMeter::denying(5, 5);
        $flowSender = new FlowMessageSender($sender, $dispatcher, $this->recordingLogger(), new ConversationCaptureFactory(), UsageGates::gate($meter));

        try {
            $flowSender->send($tenantId, (string) $contact->getKey(), (string) $session->getKey(), [
                'node_id'         => 'node-m',
                'idempotency_key' => 'idem-m',
                'session_id'      => (string) $session->getKey(),
                'content_type'    => 'image',
                'media_file_id'   => $mediaFile->id,
                'caption'         => null,
            ]);
            $this->fail('Expected VolumeLimitReachedException.');
        } catch (VolumeLimitReachedException $exception) {
            $this->assertSame('outbound_messages', $exception->key);
        }
    }

    public function test_media_send_asks_for_the_same_unit_before_the_upload_and_in_the_message_sender(): void
    {
        [$tenantId, $contact, $session, $mediaFile] = $this->mediaScenario('d');

        $meter    = FakeUsageMeter::allowing();
        $captured = null;
        $sender   = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock) use (&$captured): void {
            $mock->shouldReceive('send')->once()->andReturnUsing(function ($message) use (&$captured): DeliveryResult {
                $captured = $message->idempotencyKey;

                return new DeliveryResult(sent: true, providerMessageId: 'p');
            });
        });
        $dispatcher = Mockery::mock(MediaDispatcherInterface::class);
        $dispatcher->shouldReceive('ensureUploadedToChannel')->once()->andReturn(
            new DispatchResult(providerFileId: 'cached', alreadyDelivered: false),
        );

        $flowSender = new FlowMessageSender($sender, $dispatcher, $this->recordingLogger(), new ConversationCaptureFactory(), UsageGates::gate($meter));

        $flowSender->send($tenantId, (string) $contact->getKey(), (string) $session->getKey(), [
            'node_id'         => 'node-m',
            'idempotency_key' => 'idem-m',
            'session_id'      => (string) $session->getKey(),
            'content_type'    => 'image',
            'media_file_id'   => $mediaFile->id,
            'caption'         => null,
        ]);

        // One unit asked for before the upload, under the very key the message carries on to MessageSender.
        $this->assertCount(1, $meter->units);
        $this->assertSame('msg:' . $captured, $meter->units[0]->unitKey);
    }

    public function test_a_cached_mp3_in_a_voice_node_goes_out_as_audio_with_its_caption(): void
    {
        [$tenantId, $contact, $session, $mediaFile] = $this->mediaScenario('f');
        $mediaFile->blob->forceFill(['mime_type' => 'audio/mpeg'])->save();

        $sender = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')->once()->withArgs(
                fn ($message): bool => 'audio' === $message->payload->type
                                       && 'mp3-id' === ($message->payload->media['audio'] ?? null)
                                       && 'Listen' === $message->payload->text
            )->andReturn(new DeliveryResult(sent: true, providerMessageId: 'p'));
        });
        $dispatcher = Mockery::mock(MediaDispatcherInterface::class);
        $dispatcher->shouldReceive('ensureUploadedToChannel')->once()->andReturn(
            new DispatchResult(providerFileId: 'mp3-id', alreadyDelivered: false),
        );

        $flowSender = new FlowMessageSender($sender, $dispatcher, $this->recordingLogger(), new ConversationCaptureFactory(), UsageGates::gate());

        $flowSender->send($tenantId, (string) $contact->getKey(), (string) $session->getKey(), [
            'node_id'         => 'node-m',
            'idempotency_key' => 'idem-mp3',
            'session_id'      => (string) $session->getKey(),
            'content_type'    => 'voice',
            'media_file_id'   => $mediaFile->id,
            'caption'         => 'Listen',
        ]);
    }

    public function test_a_cached_id_goes_out_by_the_kind_telegram_stored_it_as(): void
    {
        [$tenantId, $contact, $session, $mediaFile] = $this->mediaScenario('g');
        $mediaFile->blob->forceFill(['mime_type' => 'audio/wav'])->save();

        $sender = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')->once()->withArgs(
                fn ($message): bool => 'document' === $message->payload->type
                                       && 'wav-doc' === ($message->payload->media['document'] ?? null)
            )->andReturn(new DeliveryResult(sent: true, providerMessageId: 'p'));
        });
        $dispatcher = Mockery::mock(MediaDispatcherInterface::class);
        $dispatcher->shouldReceive('ensureUploadedToChannel')->once()->andReturn(
            new DispatchResult(providerFileId: 'wav-doc', alreadyDelivered: false, providerKind: 'document'),
        );

        $flowSender = new FlowMessageSender($sender, $dispatcher, $this->recordingLogger(), new ConversationCaptureFactory(), UsageGates::gate());

        $flowSender->send($tenantId, (string) $contact->getKey(), (string) $session->getKey(), [
            'node_id'         => 'node-m',
            'idempotency_key' => 'idem-wav',
            'session_id'      => (string) $session->getKey(),
            'content_type'    => 'voice',
            'media_file_id'   => $mediaFile->id,
            'caption'         => null,
        ]);
    }

    public function test_a_heic_file_in_an_image_node_goes_out_as_a_document_by_its_cached_id(): void
    {
        [$tenantId, $contact, $session, $mediaFile] = $this->mediaScenario('e');
        $mediaFile->blob->forceFill(['mime_type' => 'image/heic'])->save();

        $sender = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')->once()->withArgs(
                fn ($message): bool => 'document' === $message->payload->type
                                       && 'heic-doc-id' === ($message->payload->media['document'] ?? null)
                                       && ! isset($message->payload->media['photo'])
            )->andReturn(new DeliveryResult(sent: true, providerMessageId: 'p'));
        });
        $dispatcher = Mockery::mock(MediaDispatcherInterface::class);
        $dispatcher->shouldReceive('ensureUploadedToChannel')->once()->andReturn(
            new DispatchResult(providerFileId: 'heic-doc-id', alreadyDelivered: false),
        );

        $flowSender = new FlowMessageSender($sender, $dispatcher, $this->recordingLogger(), new ConversationCaptureFactory(), UsageGates::gate());

        $flowSender->send($tenantId, (string) $contact->getKey(), (string) $session->getKey(), [
            'node_id'         => 'node-m',
            'idempotency_key' => 'idem-heic',
            'session_id'      => (string) $session->getKey(),
            'content_type'    => 'image',
            'media_file_id'   => $mediaFile->id,
            'caption'         => null,
        ]);
    }

    /**
     * A defaulted key would give every message of a session one delivery key, and MessageSender would drop all but the
     * first as duplicates: a payload without its keys is refused before anything goes out.
     *
     * @param  array<string, mixed>  $keys
     */
    #[DataProvider('payloadsWithoutTheirDeliveryKeys')]
    public function test_a_payload_without_a_node_id_or_an_idempotency_key_is_refused_and_nothing_goes_out(array $keys): void
    {
        [$tenantId, $contact, $session] = $this->mediaScenario('k');

        $outbound = $this->mock(OutboundMessageSenderInterface::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('send');
        });

        $flowSender = new FlowMessageSender(
            $outbound,
            Mockery::mock(MediaDispatcherInterface::class),
            $this->recordingLogger(),
            new ConversationCaptureFactory(),
            UsageGates::gate(),
        );

        $this->expectException(InvalidArgumentException::class);

        $flowSender->send($tenantId, (string) $contact->getKey(), (string) $session->getKey(), [
            'session_id'   => (string) $session->getKey(),
            'content_type' => 'text',
            'text'         => 'Hello',
            ...$keys,
        ]);
    }

    /**
     * @return array{0: string, 1: Contact, 2: FlowSession, 3: MediaFile}
     */
    private function mediaScenario(string $hash): array
    {
        $tenantId  = '00000000-0000-0000-0000-000000000001';
        $assistant = Assistant::factory()->create(['tenant_id' => $tenantId]);
        $contact   = Contact::factory()->forTenant($tenantId)->create(['external_id' => 'chat-' . $hash]);
        $channel   = Channel::withoutEvents(fn (): Channel => Channel::factory()->create([
            'assistant_id' => $assistant->getKey(),
            'tenant_id'    => $tenantId,
            'type'         => ChannelTypeEnum::Telegram,
            'token'        => 'bot-token',
            'is_active'    => true,
        ]));

        ChannelContact::query()->create([
            'contact_id'          => $contact->getKey(),
            'channel_id'          => $channel->getKey(),
            'last_interaction_at' => now(),
        ]);

        $definition = FlowDefinition::query()->create([
            'tenant_id' => $tenantId,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Test Flow',
            'nodes'     => [],
            'edges'     => [],
            'is_active' => true,
        ]);

        $session = FlowSession::query()->create([
            'tenant_id'          => $tenantId,
            'contact_id'         => $contact->getKey(),
            'assistant_id'       => $assistant->getKey(),
            'flow_id'            => $definition->flow_id,
            'flow_definition_id' => (string) $definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => 'node-m',
            'state'              => [],
            'status'             => 'active',
            'version'            => 1,
        ]);

        $blob = MediaBlob::query()->create([
            'tenant_id'    => $tenantId,
            'content_hash' => str_repeat($hash, 64),
            'storage_path' => 'tenants/test/media/' . $hash . '.jpg',
            'storage_disk' => 'local',
            'size'         => 50,
            'mime_type'    => 'image/jpeg',
        ]);

        $mediaFile = MediaFile::query()->create([
            'tenant_id' => $tenantId,
            'blob_id'   => $blob->id,
            'name'      => $hash . '.jpg',
            'kind'      => MediaKind::Image,
            'metadata'  => [],
            'source'    => MediaSource::Upload,
        ]);

        return [$tenantId, $contact, $session, $mediaFile];
    }

    private function recordingLogger(): ConversationLoggerInterface
    {
        return new class () implements ConversationLoggerInterface {
            /** @var list<MessageLogEntry> */
            public array $entries = [];

            public function log(MessageLogEntry $entry): void
            {
                $this->entries[] = $entry;
            }

            public function updateDeliveryStatus(string $channelId, string $providerMessageId, DeliveryStatus $status): void
            {
            }
        };
    }
}
