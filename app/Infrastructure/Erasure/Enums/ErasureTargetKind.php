<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure\Enums;

/**
 * What a row of an erasure's snapshot points at.
 */
enum ErasureTargetKind: string
{
    case Conversation = 'conversation';
    case Session      = 'session';
    case MediaFile    = 'media_file';
    case Flow         = 'flow';
}
