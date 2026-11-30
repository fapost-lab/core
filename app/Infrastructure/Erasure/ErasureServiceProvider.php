<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure;

use App\Infrastructure\Erasure\Contracts\OwnerErasureInterface;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the erasure of a deleted owner's data. The owners' domains (Contact, Assistant, Channels) depend only on
 * {@see OwnerErasureInterface}; the implementation reaches Conversation, Flow and Media from here.
 */
final class ErasureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: it reads the current tenant, which a worker changes between jobs.
        $this->app->scoped(OwnerErasureInterface::class, OwnerErasure::class);

        // Bound, not shared: the sizes are read from config each time, so a worker never keeps stale ones.
        $this->app->bind(ErasureTuning::class, static fn (): ErasureTuning => ErasureTuning::fromConfig());
    }
}
