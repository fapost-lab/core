<?php

declare(strict_types=1);

namespace App\Domains\Solution\Enums;

/**
 * The step of a Solution provider's lifecycle in which its boot failed ({@see \App\Domains\Solution\Services\DegradedSolutions}).
 */
enum SolutionBootPhase: string
{
    /** The provider's `register()`, i.e. its `registerBindings()`. */
    case Register = 'register';

    /** `registerExtensionsWith()`, i.e. its `registerExtensions()` and the registrar's checks. */
    case Extensions = 'extensions';

    /** The provider's `boot()`, i.e. its `bootSolution()` and its console declarations. */
    case Boot = 'boot';
}
