<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domains\Conversation\Contracts\MessageRedactorInterface;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\DTO\RedactableContent;
use RuntimeException;

final class ThrowingMessageRedactor implements MessageRedactorInterface
{
    public function redact(RedactableContent $content, MessageLogEntry $entry): RedactableContent
    {
        throw new RuntimeException('redactor failed');
    }
}
