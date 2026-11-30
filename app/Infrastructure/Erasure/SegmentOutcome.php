<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure;

/**
 * How one segment of an erasure ended, and so what the job does next.
 */
final readonly class SegmentOutcome
{
    private function __construct(
        public bool $continues,
        public int $delaySeconds,
    ) {
    }

    /** The erasure is done, or another worker leads it: nothing more to queue. */
    public static function stop(): self
    {
        return new self(false, 0);
    }

    /** The budget ran out: the next segment goes on at once. */
    public static function continueNow(): self
    {
        return new self(true, 0);
    }

    /** The erasure waits (the closing pass): the next segment goes on after the delay. */
    public static function continueAfter(int $seconds): self
    {
        return new self(true, max(0, $seconds));
    }
}
