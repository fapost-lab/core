<?php

declare(strict_types=1);

namespace Tests\Fixtures\Solution\Actions;

use Fapost\Foundation\Action\ActionHandlerInterface;
use Fapost\Foundation\Flow\Call\CallContext;

/**
 * The `broken.run` action of the fixture Solution {@see \Tests\Fixtures\Solution\BrokenServiceProvider}.
 */
final class BrokenRunAction implements ActionHandlerInterface
{
    public function id(): string
    {
        return 'broken.run';
    }

    public function version(): int
    {
        return 1;
    }

    public function handle(array $parameters, CallContext $context): mixed
    {
        return ['ran' => true];
    }
}
