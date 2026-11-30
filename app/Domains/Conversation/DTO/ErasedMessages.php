<?php

declare(strict_types=1);

namespace App\Domains\Conversation\DTO;

/**
 * What one batch of message erasure did: how many rows went, which media files their `media` named, and whether the
 * batch gave up on a lock held by another job (retention, a prune), in which case nothing was deleted.
 */
final readonly class ErasedMessages
{
    /**
     * @param  list<string>  $mediaFileIds
     */
    public function __construct(
        public int $deleted,
        public array $mediaFileIds,
        public bool $lockTimedOut = false,
    ) {
    }

    public static function lockTimedOut(): self
    {
        return new self(0, [], true);
    }
}
