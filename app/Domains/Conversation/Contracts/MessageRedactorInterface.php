<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Contracts;

use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\DTO\RedactableContent;

/**
 * Rewrites a message's free text and payload before the transcript stores it, so an install can keep personal data
 * out of the log. What was sent to the channel is never touched.
 *
 * Core-internal seam for an install's own service provider, not a Foundation extension contract. Register a redactor
 * with `$this->app->tag([MyRedactor::class], MessageRedactorInterface::TAG)`; redactors run in registration order,
 * each one receiving the previous one's output. With none registered nothing changes.
 *
 * The entry is read-only context (direction, platform, tenant…): only the text and the payload can change. A redactor
 * that throws fails the persist job, so nothing is ever stored unredacted. Implementations must be stateless — they
 * run inside queue workers (see the worker-safety convention).
 */
interface MessageRedactorInterface
{
    public const string TAG = 'conversation.message_redactors';

    public function redact(RedactableContent $content, MessageLogEntry $entry): RedactableContent;
}
