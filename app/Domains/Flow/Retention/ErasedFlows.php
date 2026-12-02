<?php

declare(strict_types=1);

namespace App\Domains\Flow\Retention;

/**
 * What erasing a batch of a deleted assistant's flows removed, and how many published versions a flow session still
 * held back.
 */
final readonly class ErasedFlows
{
    public function __construct(
        public int $drafts,
        public int $definitions,
        public int $definitionsKept,
        public int $triggers,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0, 0);
    }
}
