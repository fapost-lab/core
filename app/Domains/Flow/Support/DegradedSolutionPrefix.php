<?php

declare(strict_types=1);

namespace App\Domains\Flow\Support;

use App\Domains\Flow\Contracts\SolutionAvailabilityInterface;

/**
 * The Solution a name that is not registered belongs to, when that Solution failed to boot in this process.
 *
 * A degraded Solution's actions, node types and trigger types are withdrawn from the registries, so their owner is no
 * longer known there; a Solution's names always start with its id and a dot, so the prefix still names it.
 */
final class DegradedSolutionPrefix
{
    /**
     * @param  string  $name  an action id, a node type or a trigger type that no registry knows
     *
     * @return string|null the degraded Solution's id, or null when the name has no prefix or its Solution is not degraded
     */
    public static function of(string $name, SolutionAvailabilityInterface $availability): ?string
    {
        $prefix = mb_strstr($name, '.', true);

        if (false === $prefix || '' === $prefix) {
            return null;
        }

        return $availability->isDegraded($prefix) ? $prefix : null;
    }
}
