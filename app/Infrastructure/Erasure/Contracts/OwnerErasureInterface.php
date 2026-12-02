<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure\Contracts;

use App\Infrastructure\Erasure\ErasureOwner;

/**
 * Starts the erasure of a deleted owner's data (conversation messages, media, flow sessions, operator notifications).
 *
 * Called inside the transaction that deletes the owner, before the owner's `delete()`: it locks the owner's row,
 * records the erasure with a snapshot of what it must reach and queues the job after the commit. A rolled-back
 * deletion leaves no record and no job.
 */
interface OwnerErasureInterface
{
    /**
     * @return string the id of the erasure it recorded
     */
    public function begin(ErasureOwner $owner, ?string $staffUserId): string;
}
