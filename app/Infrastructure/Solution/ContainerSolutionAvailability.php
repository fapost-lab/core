<?php

declare(strict_types=1);

namespace App\Infrastructure\Solution;

use App\Domains\Flow\Contracts\SolutionAvailabilityInterface;
use App\Domains\Solution\Services\ActiveSolutions;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Illuminate\Contracts\Container\Container;

/**
 * Answers from the Solutions the current tenant has activated. The container is the only thing held:
 * {@see ActiveSolutions} and the tenant context are scoped, so they are resolved on every question
 * and a deactivation reaches the next job of any worker.
 */
final readonly class ContainerSolutionAvailability implements SolutionAvailabilityInterface
{
    public function __construct(
        private Container $container,
    ) {
    }

    public function isAvailable(?string $solutionId): bool
    {
        if (null === $solutionId) {
            return true;
        }

        // No tenant means nobody has activated anything.
        if (!$this->container->make(TenantContextInterface::class)->isResolved()) {
            return false;
        }

        return $this->container->make(ActiveSolutions::class)->isActive($solutionId);
    }

    /**
     * Asks {@see ActiveSolutions}, the one reader of what may run; the answer is the process's, not the tenant's, so no
     * tenant is needed.
     */
    public function isDegraded(string $solutionId): bool
    {
        return $this->container->make(ActiveSolutions::class)->isDegraded($solutionId);
    }

    /**
     * A Solution whose tables are missing or behind in the tenant's schema is not ready; asking has them prepared on
     * the queue ({@see SolutionPreparation}) and never runs DDL here, on a step.
     */
    public function isReady(string $solutionId): bool
    {
        return $this->container->make(SolutionPreparation::class)->isReadyOrPrepare($solutionId);
    }
}
