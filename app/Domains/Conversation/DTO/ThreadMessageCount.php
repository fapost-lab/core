<?php

declare(strict_types=1);

namespace App\Domains\Conversation\DTO;

/**
 * How many messages some threads hold, and how many of those carry media.
 */
final readonly class ThreadMessageCount
{
    public function __construct(
        public int $messages,
        public int $withMedia,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0);
    }
}
