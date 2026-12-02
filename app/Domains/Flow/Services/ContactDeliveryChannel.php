<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Contact\Models\ChannelContact;
use App\Domains\Flow\Contracts\ContactDeliveryChannelInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one rule for which channel a flow message to a contact goes out through — the contact's channel of the assistant
 * that is active and was used last. {@see FlowMessageSender::send()} delivers through it and a node that must know the
 * channel before sending (`form`) asks here, so both always name the same channel.
 */
final readonly class ContactDeliveryChannel implements ContactDeliveryChannelInterface
{
    /**
     * The contact's channel links of the assistant through active channels, most recently used first.
     *
     * @return Builder<ChannelContact>
     */
    public static function query(string $contactId, string $assistantId): Builder
    {
        return ChannelContact::query()
            ->join('channels', 'channels.id', '=', 'channel_contacts.channel_id')
            ->where('channel_contacts.contact_id', $contactId)
            ->where('channels.assistant_id', $assistantId)
            ->where('channels.is_active', true)
            ->orderByDesc('channel_contacts.last_interaction_at');
    }

    public function typeFor(string $contactId, string $assistantId): ?string
    {
        $type = self::query($contactId, $assistantId)->value('channels.type');

        return is_string($type) && '' !== $type ? $type : null;
    }
}
