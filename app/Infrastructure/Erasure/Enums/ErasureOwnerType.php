<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure\Enums;

/**
 * What kind of owner an erasure follows: the deleted row whose data is being erased. `Orphans` is no single owner: it
 * is the sweep of what earlier deletions left in one tenant, and its owner id is the tenant's.
 */
enum ErasureOwnerType: string
{
    case Contact   = 'contact';
    case Assistant = 'assistant';
    case Channel   = 'channel';
    case Orphans   = 'orphans';
}
