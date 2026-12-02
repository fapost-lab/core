<?php

declare(strict_types=1);

namespace App\Domains\Flow\Contracts;

/**
 * The channel a flow message to a contact goes out through, asked before sending when what is sent depends on the
 * channel (a `form` node sends a Mini App button to one channel and a plain link to another).
 */
interface ContactDeliveryChannelInterface
{
    /**
     * The type of the channel {@see MessageSenderInterface} would deliver through: the contact's most recently used
     * active channel of the assistant. Null when the contact has none.
     */
    public function typeFor(string $contactId, string $assistantId): ?string;
}
