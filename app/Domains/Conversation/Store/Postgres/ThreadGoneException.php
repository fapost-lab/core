<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Store\Postgres;

use RuntimeException;

/**
 * Thrown inside the append transaction to roll back a message whose thread no longer exists; never leaves the store.
 */
final class ThreadGoneException extends RuntimeException
{
}
