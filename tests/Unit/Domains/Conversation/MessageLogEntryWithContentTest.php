<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Conversation;

use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\Enums\DeliveryStatus;
use App\Domains\Conversation\Enums\MessageContentType;
use App\Domains\Conversation\Enums\MessageDirection;
use App\Domains\Conversation\Enums\MessageOrigin;
use App\Domains\Conversation\Enums\MessageSenderType;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * {@see MessageLogEntry::withContent()} restates every constructor argument by hand: a field added to the entry and
 * forgotten there would be silently reset on every redacted message. Every promoted property is compared here, so the
 * new field fails this test instead.
 */
final class MessageLogEntryWithContentTest extends TestCase
{
    public function test_with_content_replaces_only_the_text_and_the_payload(): void
    {
        $entry = new MessageLogEntry(
            tenantId: 'tenant-1',
            assistantId: 'assistant-1',
            contactId: 'contact-1',
            channelId: 'channel-1',
            platform: 'telegram',
            direction: MessageDirection::Outbound,
            senderType: MessageSenderType::Staff,
            contentType: MessageContentType::Text,
            text: 'call me at 555-0100',
            payload: ['phone' => '555-0100'],
            media: [['kind' => 'photo', 'file_name' => 'scan.jpg', 'status' => 'pending']],
            providerMessageId: 'provider-1',
            replyToProviderMessageId: 'provider-0',
            origin: MessageOrigin::Staff,
            originRef: ['staff_user_id' => 'staff-1'],
            idempotencyKey: 'key-1',
            status: DeliveryStatus::Sent,
            occurredAt: CarbonImmutable::parse('2026-06-15 10:00:00', 'UTC'),
            senderStaffUserId: 'staff-1',
        );

        $redacted = $entry->withContent('call me at ###', ['phone' => '###']);

        $this->assertSame('call me at ###', $redacted->text);
        $this->assertSame(['phone' => '###'], $redacted->payload);

        $constructor = (new ReflectionClass(MessageLogEntry::class))->getConstructor();
        $this->assertNotNull($constructor);

        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (in_array($name, ['text', 'payload'], true)) {
                continue;
            }

            $this->assertSame($entry->{$name}, $redacted->{$name}, "withContent() must carry {$name} over unchanged.");
        }
    }
}
