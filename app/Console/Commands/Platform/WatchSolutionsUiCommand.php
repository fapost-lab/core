<?php

declare(strict_types=1);

namespace App\Console\Commands\Platform;

use App\Domains\Solution\DTO\ExtensionDiscovery;
use App\Domains\Solution\DTO\SolutionUiSource;
use App\Domains\Solution\Services\PublishedSolutionUi;
use App\Domains\Solution\Services\SolutionCache;
use App\Domains\Solution\Services\SolutionDiscoverer;
use App\Domains\Solution\Services\SolutionUiCompatibility;
use App\Domains\Solution\Services\SolutionUiPublisher;
use ErrorException;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * The development loop of a Solution's console UI: a running Core serves each new build of `dist/` without
 * `platform:update`. The author's `vite build --watch` rewrites `fapost-ui.json` on every save; this command looks at
 * it every `--interval` seconds and, when a Solution's bundle hash changed and the bundle holds up, publishes it
 * through {@see SolutionUiPublisher} — the same checks and allow-list as an update — and rewrites the Solution cache, so
 * the next request serves it and the console's asset version makes the browser reload.
 *
 * A bundle that does not hold up (a build still being written, or a broken one) is reported once and left alone; the
 * previous build stays published and the next look tries again. A request never publishes: only this command,
 * `platform:update` and `solutions:publish` (an image build) write to `public/solutions/`.
 *
 * It reads the catalog and the Solutions' PHP declarations once, when it starts: a newly declared component needs a
 * restart. When `installed.json` or a candidate's `composer.json` changes under it (a Solution installed, removed or its
 * manifest edited), it forgets the Solution cache instead of recording its out-of-date catalog as fresh, and stops. It
 * runs no migrations and refuses to run in production, where a build is published by `platform:update` (or, in an image
 * build, `solutions:publish`).
 */
final class WatchSolutionsUiCommand extends Command
{
    /** @var string */
    protected $signature = 'solutions:watch
        {--interval=1 : Seconds between two looks at the bundles}
        {--once : Look once, publish what changed and exit}';

    /** @var string */
    protected $description = 'Publish every new build of the installed Solutions\' console UI as it appears (development)';

    /** @var array<string, string> the bundle hash last published or found published, by Solution id */
    private array $current = [];

    /** @var list<string> the problems and warnings reported last, so a broken build is reported once */
    private array $reported = [];

    /** @var array<string, array{int, int}|null> size and modification time of the files the catalog was read from */
    private array $catalogStamps = [];

    public function handle(
        SolutionDiscoverer $discoverer,
        SolutionUiPublisher $publisher,
        PublishedSolutionUi $published,
        SolutionUiCompatibility $compatibility,
        SolutionCache $cache,
    ): int {
        if ($this->laravel->isProduction()) {
            $this->components->error('solutions:watch is a development tool; in production, publish a build with php artisan platform:update.');

            return self::FAILURE;
        }

        $interval = filter_var($this->option('interval'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (false === $interval) {
            $this->components->error('--interval must be a whole number of seconds, 1 or more.');

            return self::FAILURE;
        }

        $all = $discoverer->discoverAll();

        if (!$all->isValid()) {
            $this->components->error('The installed Solutions are not valid: run php artisan platform:update --validate-only.');

            foreach ($all->violations() as $violation) {
                $this->line('  ' . $violation->line());
            }

            return self::FAILURE;
        }

        // Artisan keeps one instance of the command; a second run starts from nothing.
        $this->current       = [];
        $this->reported      = [];
        $this->catalogStamps = $this->catalogStamps($all);
        $once                = (bool) $this->option('once');

        if (!$once) {
            $this->components->info(sprintf('Watching the console UI of %d Solution(s) every %ds. Press Ctrl+C to stop.', count($all->solutions->valid), $interval));
        }

        do {
            if (!$this->look($all, $publisher, $published, $compatibility, $cache)) {
                $cache->forget();
                $this->components->error('The installed Solutions changed (installed.json or a composer.json); the Solution cache was cleared. Run solutions:watch again.');

                return self::FAILURE;
            }

            if ($once) {
                break;
            }

            Sleep::for($interval)->seconds();
        } while (true);

        return self::SUCCESS;
    }

    /**
     * One look: check every bundle, publish those whose hash changed, and rewrite the cache when anything was published
     * or it went stale (a save that rebuilt the same hash still touches `fapost-ui.json`).
     *
     * @return bool false when the catalog changed under the command: its cache would be out of date, so none is written
     */
    private function look(
        ExtensionDiscovery $all,
        SolutionUiPublisher $publisher,
        PublishedSolutionUi $published,
        SolutionUiCompatibility $compatibility,
        SolutionCache $cache,
    ): bool {
        if (!$this->catalogUnchanged($all)) {
            return false;
        }

        $check = $publisher->check($all->solutions->valid);

        $this->report([...$check['problems'], ...$check['warnings'], ...$this->mismatches($check['sources'], $compatibility)]);

        $changed = array_filter(
            $check['sources'],
            fn (SolutionUiSource $source): bool => null !== $source->bundle && ($this->current[$source->solutionId] ?? null) !== $source->bundle->hash,
        );

        try {
            $bundles = [] === $changed ? [] : $publisher->publish($changed);
        } catch (ErrorException|RuntimeException $exception) {
            // A rebuild emptied dist/ between the check and the copy (the framework turns copy()'s warning into an
            // ErrorException before the publisher sees false); the next look sees the new build, and the publisher's
            // next prune removes a copy left half-done.
            $this->components->warn($exception->getMessage());
            $this->reported = [];

            return true;
        }

        foreach ($bundles as $bundle) {
            $this->current[$bundle->solutionId] = $bundle->hash;
            $this->components->info(sprintf('%s: build %s published.', $bundle->solutionId, $bundle->hash));
        }

        if ([] === $bundles && null !== $cache->bundles()) {
            return true;
        }

        // Checked again right before the write, which stamps the catalog's files as they are now.
        if (!$this->catalogUnchanged($all)) {
            return false;
        }

        $computed = $published->compute($all->solutions->valid);
        $cache->write($all->solutions, array_values($computed['bundles']), $computed['watched'], $all->connectors);

        return true;
    }

    private function catalogUnchanged(ExtensionDiscovery $all): bool
    {
        return $this->catalogStamps($all) === $this->catalogStamps;
    }

    /**
     * A bundle built for another kit, Vue or Inertia is published but not served; say so, as `platform:update` does.
     *
     * @param  array<string, SolutionUiSource>  $sources
     *
     * @return list<string>
     */
    private function mismatches(array $sources, SolutionUiCompatibility $compatibility): array
    {
        $lines = [];

        foreach ($sources as $source) {
            foreach (null === $source->bundle ? [] : $compatibility->mismatches($source->bundle) as $mismatch) {
                $lines[] = $mismatch->line($source->solutionId) . '; it is not served until it is rebuilt.';
            }
        }

        return $lines;
    }

    /**
     * Size and modification time of `installed.json` and of every candidate's `composer.json`, which the cache records
     * as the catalog's source.
     *
     * @return array<string, array{int, int}|null>
     */
    private function catalogStamps(ExtensionDiscovery $all): array
    {
        $stamps = [];

        foreach ([$all->solutions->installedJsonPath, ...$all->solutions->watchedFiles, ...$all->connectors->watchedFiles] as $file) {
            clearstatcache(true, $file);
            $mtime         = is_file($file) ? filemtime($file) : false;
            $size          = is_file($file) ? filesize($file) : false;
            $stamps[$file] = false === $mtime || false === $size ? null : [$mtime, $size];
        }

        return $stamps;
    }

    /**
     * Prints the lines when they differ from the last look's, so a build in progress or a broken one is not repeated
     * every second.
     *
     * @param  list<string>  $lines
     */
    private function report(array $lines): void
    {
        if ($lines === $this->reported) {
            return;
        }

        $this->reported = $lines;

        foreach ($lines as $line) {
            $this->components->warn($line);
        }
    }
}
