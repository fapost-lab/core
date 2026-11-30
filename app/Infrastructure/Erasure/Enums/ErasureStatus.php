<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure\Enums;

/**
 * Where an erasure is: waiting for its first segment, being led, in the closing pass, finished or given up on.
 */
enum ErasureStatus: string
{
    case Pending  = 'pending';
    case Running  = 'running';
    case Settling = 'settling';
    case Done     = 'done';
    case Failed   = 'failed';

    /**
     * The statuses an erasure may still move on from.
     *
     * @return list<self>
     */
    public static function unfinished(): array
    {
        return [self::Pending, self::Running, self::Settling];
    }
}
