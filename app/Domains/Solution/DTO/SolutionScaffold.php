<?php

declare(strict_types=1);

namespace App\Domains\Solution\DTO;

use Illuminate\Support\Str;

/**
 * What `make:solution` generates a Solution package from: the Composer package name, the Solution id, the PHP
 * namespace of the package and its display name. The values are as the author gave them or derived by {@see self::derive()};
 * {@see \App\Domains\Solution\Services\SolutionScaffolder} checks them.
 */
final readonly class SolutionScaffold
{
    public function __construct(
        public string $package,
        public string $id,
        public string $namespace,
        public string $name,
    ) {
    }

    /**
     * The scaffold with the defaults filled in: the namespace is the studly vendor and package name without a leading
     * `solution-` (`acme/solution-tickets` gives `Acme\Tickets`), the name is the headline of the id.
     */
    public static function derive(string $package, string $id, ?string $namespace = null, ?string $name = null): self
    {
        $vendor = Str::before($package, '/');
        $short  = (string) preg_replace('/^solution-/', '', self::directoryOf($package));

        return new self(
            $package,
            $id,
            null !== $namespace && '' !== mb_trim($namespace) ? mb_trim($namespace, '\\ ') : Str::studly($vendor) . '\\' . Str::studly($short),
            null !== $name && '' !== mb_trim($name) ? mb_trim($name) : Str::headline($id),
        );
    }

    /**
     * The package name without its vendor: the directory the package is checked out into (`solution-tickets`).
     */
    public function packageDirectory(): string
    {
        return self::directoryOf($this->package);
    }

    /**
     * The class name prefix of the generated classes: the last segment of the namespace.
     */
    public function className(): string
    {
        $segments = explode('\\', $this->namespace);

        return end($segments);
    }

    /**
     * The name of the package that builds the console UI (`@acme/solution-tickets-ui`).
     */
    public function npmPackage(): string
    {
        return '@' . Str::before($this->package, '/') . '/' . $this->packageDirectory() . '-ui';
    }

    private static function directoryOf(string $package): string
    {
        return Str::contains($package, '/') ? Str::after($package, '/') : $package;
    }
}
