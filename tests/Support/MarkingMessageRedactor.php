<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domains\Conversation\Contracts\MessageRedactorInterface;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\DTO\RedactableContent;

/**
 * Appends a marker to the text, to show the order redactors run in.
 */
final readonly class MarkingMessageRedactor implements MessageRedactorInterface
{
    public function __construct(private string $marker)
    {
    }

    public function redact(RedactableContent $content, MessageLogEntry $entry): RedactableContent
    {
        return new RedactableContent($content->text . $this->marker, $content->payload);
    }
}
