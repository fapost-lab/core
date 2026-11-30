<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domains\Conversation\Contracts\MessageRedactorInterface;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\DTO\RedactableContent;

/**
 * Masks digits in the text and the value of a `phone` payload key.
 */
final class MaskingMessageRedactor implements MessageRedactorInterface
{
    public function redact(RedactableContent $content, MessageLogEntry $entry): RedactableContent
    {
        $payload = $content->payload;

        if (isset($payload['phone'])) {
            $payload['phone'] = '[phone]';
        }

        return new RedactableContent(
            null === $content->text ? null : preg_replace('/\d/', '#', $content->text),
            $payload,
        );
    }
}
