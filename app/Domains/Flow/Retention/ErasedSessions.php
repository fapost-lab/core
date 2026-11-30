<?php

declare(strict_types=1);

namespace App\Domains\Flow\Retention;

/**
 * What erasing a batch of flow sessions removed: the rows of each table and the media files the sessions named.
 */
final readonly class ErasedSessions
{
    /**
     * @param  list<string>  $mediaFileIds  files received by input nodes, named in the sessions' state or history
     */
    public function __construct(
        public int $sessions,
        public int $history,
        public int $logs,
        public array $mediaFileIds,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0, []);
    }
}
