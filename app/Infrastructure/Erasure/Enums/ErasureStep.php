<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure\Enums;

/**
 * The steps of an erasure, in the order a segment runs them.
 */
enum ErasureStep: string
{
    case Collect         = 'collect';
    case Messages        = 'messages';
    case Sessions        = 'sessions';
    case Flows           = 'flows';
    case ContactlessRuns = 'contactless_runs';
    case Notifications   = 'notifications';
    case Media           = 'media';
    case Settle          = 'settle';
}
