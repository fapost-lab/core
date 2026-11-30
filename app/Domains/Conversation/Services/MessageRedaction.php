<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Services;

use App\Domains\Conversation\Contracts\MessageRedactorInterface;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\DTO\RedactableContent;
use Illuminate\Contracts\Container\Container;

/**
 * Runs the tagged {@see MessageRedactorInterface} chain over a transcript entry. The tag is resolved on every call so
 * nothing outlives a queue job; an exception from a redactor propagates and fails the caller (fail-closed).
 */
final readonly class MessageRedaction
{
    public function __construct(private Container $container)
    {
    }

    public function apply(MessageLogEntry $entry): MessageLogEntry
    {
        $redactors = $this->container->tagged(MessageRedactorInterface::TAG);

        $content = new RedactableContent($entry->text, $entry->payload);
        $applied = false;

        /** @var MessageRedactorInterface $redactor */
        foreach ($redactors as $redactor) {
            $content = $redactor->redact($content, $entry);
            $applied = true;
        }

        if (! $applied) {
            return $entry;
        }

        return $entry->withContent($content->text, $content->payload);
    }
}
