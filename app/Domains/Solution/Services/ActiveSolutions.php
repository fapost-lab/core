<?php

declare(strict_types=1);

namespace App\Domains\Solution\Services;

use App\Domains\Solution\Contracts\SolutionActivationStoreInterface;
use App\Domains\Solution\Contracts\SolutionSchemaStoreInterface;
use App\Domains\Solution\DTO\InstalledSolution;
use App\Domains\Solution\DTO\SolutionBootFailure;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Fapost\Foundation\Solution\DTO\SolutionEntitlement;
use Fapost\Foundation\Solution\DTO\SolutionGrant;

/**
 * Which Solutions are active for the current tenant. The only reader of activation.
 *
 * A Solution is active when it is installed in this image with a valid manifest ({@see InstalledSolutions}) AND
 * either the operator grants it (a plan's bundle, a running add-on: it runs with nothing stored) OR the tenant's
 * stored status is active and the operator allows it ({@see SolutionEntitlements}). Losing the package, the grant or
 * the entitlement makes it inactive without a write; getting it back makes it active again. A read of the tenant's
 * state never writes. When the operator's answer cannot be had (fail open), what the tenant turned on keeps running,
 * and so does what the operator's last answer granted, for at most a day; nothing else can start. A Solution whose
 * provider threw while this process booted ({@see DegradedSolutions}) is inactive for every tenant, whatever is stored.
 *
 * Bound `scoped`: the container drops the instance before every queue job and with every request, so a
 * deactivation reaches the next job of any process with no invalidation between processes. Inside one job
 * the tenant can change (`runForTenant()`), so the memo is keyed by tenant id and one tenant's answer is
 * never given to another. It is filled lazily, with one indexed query on the first question about a tenant;
 * the operator is asked whenever a Solution is installed, because a grant needs no stored row.
 */
final class ActiveSolutions
{
    /** @var array<string, list<string>> stored active ids by tenant id; not yet intersected with the installed Solutions */
    private array $stored = [];

    /** @var array<string, array<string, string>> applied migrations digest by Solution id, by tenant id */
    private array $schemas = [];

    public function __construct(
        private readonly TenantContextInterface $tenantContext,
        private readonly SolutionActivationStoreInterface $store,
        private readonly InstalledSolutions $installed,
        private readonly SolutionEntitlements $entitlements,
        private readonly SolutionSchemaStoreInterface $schemaStore,
        private readonly DegradedSolutions $degraded,
    ) {
    }

    public function isActive(string $solutionId): bool
    {
        return in_array($solutionId, $this->ids(), true);
    }

    /**
     * @return list<string> sorted
     */
    public function ids(): array
    {
        return $this->effectiveIds(withDegraded: false);
    }

    /**
     * Whether the Solution would be active for the current tenant if it had booted in this process: stored or granted
     * and allowed, as {@see isActive()} answers for a Solution that booted. Tells a degraded Solution that will run again
     * once fixed from one the tenant has turned off.
     */
    public function isActiveOnceBooted(string $solutionId): bool
    {
        return in_array($solutionId, $this->effectiveIds(withDegraded: true), true);
    }

    /**
     * Whether the Solution's provider threw while this process booted. Needs no tenant: it is the same for all of them.
     */
    public function isDegraded(string $solutionId): bool
    {
        return $this->degraded->has($solutionId);
    }

    /**
     * Why the Solution did not boot in this process, or null when it did (or is not installed).
     */
    public function bootFailureOf(string $solutionId): ?SolutionBootFailure
    {
        return $this->degraded->failureOf($solutionId);
    }

    /**
     * Every Solution that failed to boot in this process, with why; the same for every tenant.
     *
     * @return array<string, SolutionBootFailure> by Solution id, ordered by id
     */
    public function bootFailures(): array
    {
        return $this->degraded->all();
    }

    /**
     * Whether the current tenant's schema holds every tenant migration the installed Solution ships, so its code may
     * run here. A Solution with no migrations is always ready; one that is not installed never is. Says nothing about
     * activation: ask {@see isActive()} first. Read lazily, once per tenant and scope, from the tenant's schema.
     */
    public function isReady(string $solutionId): bool
    {
        $solution = $this->installed->find($solutionId);

        if (null === $solution) {
            return false;
        }

        if (null === $solution->migrationsDigest) {
            return true;
        }

        $tenantId = $this->tenantContext->get()->getId();

        return $solution->isSchemaCurrent(($this->schemas[$tenantId] ??= $this->schemaStore->appliedDigests())[$solutionId] ?? null);
    }

    /**
     * How the operator grants the Solution to the current tenant (its plan's bundle or a running add-on), or null when
     * it does not, or when its answer could not be had.
     */
    public function grantFor(string $solutionId): ?SolutionGrant
    {
        return $this->entitlement()?->grantFor($solutionId);
    }

    /**
     * Whether the operator entitles the current tenant to the Solution, for the screens and commands that say why a
     * Solution does not run. Asks the operator (once per scope); null when its answer could not be had.
     */
    public function isEntitled(string $solutionId): ?bool
    {
        return $this->entitlement()?->allows($solutionId);
    }

    /**
     * The operator's answer for the current tenant, with the button it offers for a Solution not included; null when
     * the answer could not be had.
     */
    public function entitlement(): ?SolutionEntitlement
    {
        return $this->entitlements->forTenant($this->tenantContext->get()->getId());
    }

    /**
     * Drops the memo of one tenant. The activator and the schema preparation call it after a write.
     */
    public function forget(string $tenantId): void
    {
        unset($this->stored[$tenantId], $this->schemas[$tenantId]);
    }

    /**
     * Drops the tenant's memo and the operator's answer for it, so the next question asks again: after a connect.
     */
    public function forgetEntitlement(string $tenantId): void
    {
        $this->forget($tenantId);
        $this->entitlements->forget($tenantId);
    }

    /**
     * @return list<string> sorted
     */
    private function effectiveIds(bool $withDegraded): array
    {
        $installed = array_values(array_filter(
            array_map(static fn (InstalledSolution $solution): string => $solution->id, $this->installed->all()),
            fn (string $id): bool => $withDegraded || ! $this->degraded->has($id),
        ));

        if ([] === $installed) {
            return [];
        }

        $tenantId    = $this->tenantContext->get()->getId();
        $stored      = array_values(array_intersect($this->storedFor($tenantId), $installed));
        $entitlement = $this->entitlements->forTenant($tenantId);

        if (null === $entitlement) {
            $granted = array_map(static fn (SolutionGrant $grant): string => $grant->solutionId, $this->entitlements->lastGrantsFor($tenantId));
            $ids     = [...$stored, ...array_intersect($granted, $installed)];
        } else {
            $ids = [
                ...array_filter($installed, $entitlement->isGranted(...)),
                ...array_filter($stored, $entitlement->allows(...)),
            ];
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function storedFor(string $tenantId): array
    {
        return $this->stored[$tenantId] ??= $this->store->activeIds();
    }
}
