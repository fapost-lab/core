<?php

declare(strict_types=1);

namespace App\Domains\Solution\DTO;

/**
 * One runtime a Solution's console UI bundle was built for that this Core does not provide.
 */
final readonly class UiRangeMismatch
{
    /**
     * @param  string  $component  `kit`, `vue` or `inertia`: the field of `fapost-ui.json`
     * @param  string  $required  the range the bundle declares
     * @param  string  $provided  the version this Core ships
     * @param  bool  $unreadable  the range is not one Core can evaluate, so it cannot say the bundle fits
     */
    public function __construct(
        public string $component,
        public string $required,
        public string $provided,
        public bool $unreadable = false,
    ) {
    }

    /**
     * The mismatch as the commands report it, without what follows from it: `<id>: console UI is built for kit ^2.0,
     * this platform ships 0.1.2`.
     */
    public function line(string $solutionId): string
    {
        return sprintf(
            '%s: console UI is built for %s %s%s, this platform ships %s',
            $solutionId,
            $this->component,
            $this->required,
            $this->unreadable ? ' (a range that cannot be read)' : '',
            $this->provided,
        );
    }
}
