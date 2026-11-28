<?php

declare(strict_types=1);

namespace App\Domains\Solution\Services;

use App\Domains\Solution\DTO\SolutionBootFailure;
use App\Domains\Solution\Enums\SolutionBootPhase;
use Throwable;

/**
 * The installed Solutions whose provider threw while this process booted, with why. A degraded Solution runs nothing
 * here: {@see ActiveSolutions} counts it as inactive for every tenant, and the Flow port answers `solution_degraded`.
 *
 * A fact of this process and its image, never of a tenant, so it is a process singleton like {@see InstalledSolutions}:
 * only {@see \App\Domains\Solution\Providers\SolutionServiceProvider} (register and extensions phases) and
 * {@see \App\Domains\Solution\Providers\SolutionBootGuard} (`fail()`, the boot phase) write it, while the application boots. Nothing is
 * stored: the next process that boots the Solution cleanly runs it again, and web and worker may each be right about
 * themselves.
 */
final class DegradedSolutions
{
    /** @var array<string, SolutionBootFailure> by Solution id; the first failure wins */
    private array $failures = [];

    public function record(string $solutionId, SolutionBootPhase $phase, Throwable $exception): SolutionBootFailure
    {
        return $this->failures[$solutionId] ??= new SolutionBootFailure($solutionId, $phase, $exception);
    }

    public function has(string $solutionId): bool
    {
        return isset($this->failures[$solutionId]);
    }

    public function failureOf(string $solutionId): ?SolutionBootFailure
    {
        return $this->failures[$solutionId] ?? null;
    }

    /**
     * @return array<string, SolutionBootFailure> by Solution id, ordered by id
     */
    public function all(): array
    {
        $failures = $this->failures;
        ksort($failures);

        return $failures;
    }
}
