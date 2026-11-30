<?php

declare(strict_types=1);

namespace App\Console\Commands\Platform;

use App\Domains\Solution\DTO\SolutionScaffold;
use App\Domains\Solution\Services\SolutionScaffolder;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Generates a new Solution package from the templates Core keeps: Hello World, one for one — the manifest, one action,
 * one console page with its prebuilt bundle, tests and CI. Everything is checked before anything is written, so a
 * refusal leaves no files behind.
 */
final class MakeSolutionCommand extends Command
{
    /** @var string */
    protected $signature = 'make:solution
        {id : The Solution id (extra.fapost.id)}
        {package : The Composer package name, vendor/name}
        {--namespace= : PHP namespace of the package}
        {--name= : Display name}
        {--path= : Directory to write, relative to Core\'s root}';

    /** @var string */
    protected $description = 'Generate a new Solution package from the templates in Core';

    public function handle(SolutionScaffolder $scaffolder): int
    {
        $scaffold = SolutionScaffold::derive(
            (string) $this->argument('package'),
            (string) $this->argument('id'),
            $this->stringOption('namespace'),
            $this->stringOption('name'),
        );

        $path   = $this->stringOption('path') ?? 'packages/' . $scaffold->packageDirectory();
        $target = $this->isAbsolute($path) ? mb_rtrim($path, '/\\') : base_path($path);

        $problems = $scaffolder->problems($scaffold);

        if ([] === $problems && null !== ($targetProblem = $scaffolder->targetProblem($target))) {
            $problems[] = $targetProblem;
        }

        if ([] !== $problems) {
            foreach ($problems as $problem) {
                $this->components->error($problem);
            }

            return self::FAILURE;
        }

        $files = $scaffolder->render($scaffold);
        $scaffolder->write($files, $target);

        $this->components->info(sprintf('Generated %s (%d files) in %s.', $scaffold->package, count($files), $target));
        $this->components->bulletList([
            sprintf(
                'Add it to composer.overlay.json and run `composer overlay`: "repositories": [{"type": "path", "url": "%s"}], "require": {"%s": "@dev"}',
                $this->overlayUrl($target),
                $scaffold->package,
            ),
            'php artisan platform:update',
            sprintf('php artisan solutions:activate %s --tenant=<slug>', $scaffold->id),
            'README.md in the package describes the development loop and the tests.',
        ]);

        return self::SUCCESS;
    }

    /**
     * The `path` repository url of the overlay entry: relative to Core's root when the package is inside it, as the
     * overlay expects for a checkout under `packages/`, otherwise the absolute directory.
     */
    private function overlayUrl(string $target): string
    {
        $root = mb_rtrim(base_path(), '/\\') . '/';

        return str_starts_with($target, $root) ? mb_substr($target, mb_strlen($root)) : $target;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && '' !== mb_trim($value) ? $value : null;
    }

    private function isAbsolute(string $path): bool
    {
        return Str::startsWith($path, ['/', '\\']) || 1 === preg_match('/^[A-Za-z]:[\/\\\\]/', $path);
    }
}
