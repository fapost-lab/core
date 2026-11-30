<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Solution;

use App\Domains\Solution\Services\PublishedSolutionUi;
use App\Domains\Solution\Services\SolutionCache;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\Support\InstallsShowcaseSolution;
use Tests\TestCase;

/**
 * `solutions:watch` publishes each new build of a Solution's console UI to a running Core: the new hash directory, the
 * cache rewritten to serve it, and a build that does not hold up reported and left alone.
 */
final class WatchSolutionsUiCommandTest extends TestCase
{
    use InstallsShowcaseSolution;

    protected function tearDown(): void
    {
        $this->removeShowcase();
        $this->removeShowcaseCopies();

        parent::tearDown();
    }

    public function test_a_new_build_is_published_and_cached_without_an_update(): void
    {
        $package = $this->copyShowcasePackage();
        $this->installShowcase(publish: false, package: $package);

        $first = $this->hashOf($package);

        $this->artisan('solutions:watch', ['--once' => true])
            ->expectsOutputToContain("showcase: build {$first} published.")
            ->assertExitCode(0);

        $this->assertFileExists(public_path("solutions/showcase/{$first}/fapost-ui.json"));
        $this->assertSame($first, $this->cachedHash());

        // The author saves, the watch build writes a new fapost-ui.json.
        $this->rewriteShowcaseUi($package, static fn (array $ui): array => ['x-build' => 2] + $ui);
        $second = $this->hashOf($package);

        $this->artisan('solutions:watch', ['--once' => true])
            ->expectsOutputToContain("showcase: build {$second} published.")
            ->assertExitCode(0);

        $this->assertNotSame($first, $second);
        $this->assertFileExists(public_path("solutions/showcase/{$second}/fapost-ui.json"));
        $this->assertSame($second, $this->cachedHash());

        $this->app->forgetInstance(PublishedSolutionUi::class);
        $this->assertSame($second, $this->app->make(PublishedSolutionUi::class)->find('showcase')?->hash);
    }

    public function test_a_build_that_does_not_hold_up_is_reported_and_the_previous_one_stays(): void
    {
        $package = $this->copyShowcasePackage();
        $this->installShowcase(publish: false, package: $package);
        $first = $this->hashOf($package);

        $this->artisan('solutions:watch', ['--once' => true])->assertExitCode(0);

        // A build being written: its description lists a module that is not on disk yet.
        $this->rewriteShowcaseUi($package, static fn (array $ui): array => ['x-build' => 2] + $ui);
        unlink($package . '/dist/assets/widgets-stats-5a2f08.js');

        $this->artisan('solutions:watch', ['--once' => true])
            ->expectsOutputToContain('showcase: fapost-ui.json: components.Widgets/Stats: "assets/widgets-stats-5a2f08.js" does not exist')
            ->doesntExpectOutputToContain('published')
            ->assertExitCode(0);

        $this->assertSame([$first], array_map('basename', (new Filesystem())->directories(public_path('solutions/showcase'))));
    }

    public function test_a_broken_build_is_reported_once_and_a_changed_catalog_stops_the_watch_and_clears_the_cache(): void
    {
        $package = $this->copyShowcasePackage();
        $this->installShowcase(publish: false, package: $package);
        unlink($package . '/dist/assets/widgets-stats-5a2f08.js');

        $looks = 0;
        Sleep::fake();
        // Three looks at the same broken build, then the manifest is edited under the running watch.
        Sleep::whenFakingSleep(static function () use (&$looks, $package): void {
            if (3 === ++$looks) {
                file_put_contents($package . '/composer.json', "\n", FILE_APPEND);
            }
        });

        $cache = $this->app->make(SolutionCache::class);
        file_put_contents($cache->path(), '<?php return [];');

        $this->artisan('solutions:watch')
            ->expectsOutputToContain('Watching the console UI of 1 Solution(s) every 1s')
            ->expectsOutputToContain('The installed Solutions changed')
            ->assertExitCode(1);

        $this->assertSame(3, $looks);
        $this->assertFileDoesNotExist($cache->path());
        $this->assertDirectoryDoesNotExist(public_path('solutions/showcase'));
    }

    public function test_a_broken_build_is_printed_once_across_looks(): void
    {
        $package = $this->copyShowcasePackage();
        $this->installShowcase(publish: false, package: $package);
        unlink($package . '/dist/assets/widgets-stats-5a2f08.js');

        $looks = 0;
        Sleep::fake();
        Sleep::whenFakingSleep(static function () use (&$looks, $package): void {
            if (3 === ++$looks) {
                file_put_contents($package . '/composer.json', "\n", FILE_APPEND);
            }
        });

        $this->withoutMockingConsoleOutput()->artisan('solutions:watch');

        $this->assertSame(1, mb_substr_count(Artisan::output(), 'widgets-stats-5a2f08.js" does not exist'));
    }

    public function test_a_copy_that_fails_is_reported_and_retried_on_the_next_look(): void
    {
        $package = $this->copyShowcasePackage();
        $this->installShowcase(publish: false, package: $package);
        $hash   = $this->hashOf($package);
        $module = $package . '/dist/assets/widgets-stats-5a2f08.js';

        if (0 === posix_geteuid()) {
            $this->markTestSkipped('root reads a file whatever its mode, so the copy cannot be made to fail this way.');
        }
        // The file is listed and on disk, but cannot be copied: as when a rebuild empties dist/ during the copy.
        chmod($module, 0o000);

        $looks = 0;
        Sleep::fake();
        Sleep::whenFakingSleep(static function () use (&$looks, $package, $module): void {
            match (++$looks) {
                1       => chmod($module, 0o644),
                default => file_put_contents($package . '/composer.json', "\n", FILE_APPEND),
            };
        });

        $this->artisan('solutions:watch')
            ->expectsOutputToContain('Permission denied')
            ->expectsOutputToContain("showcase: build {$hash} published.")
            ->assertExitCode(1);

        $this->assertFileExists(public_path("solutions/showcase/{$hash}/assets/widgets-stats-5a2f08.js"));
    }

    public function test_a_save_that_rebuilds_the_same_hash_still_leaves_the_cache_fresh(): void
    {
        $package  = $this->copyShowcasePackage();
        $manifest = $package . '/dist/fapost-ui.json';
        $this->installShowcase(publish: false, package: $package);

        $looks = 0;
        Sleep::fake();
        Sleep::whenFakingSleep(static function () use (&$looks, $manifest): void {
            // The save rewrote fapost-ui.json with the same content: a new stamp, the same hash.
            if (1 === ++$looks) {
                touch($manifest, time() + 5);
            } else {
                throw new RuntimeException('stop watching');
            }
        });

        try {
            $this->withoutMockingConsoleOutput()->artisan('solutions:watch');
            $this->fail('The watch stopped on its own.');
        } catch (RuntimeException $exception) {
            $this->assertSame('stop watching', $exception->getMessage());
        }

        $this->assertSame(1, mb_substr_count(Artisan::output(), 'published.'));
        $this->assertSame($this->hashOf($package), $this->cachedHash());
    }

    public function test_a_bundle_built_for_another_kit_is_published_with_a_warning(): void
    {
        $package = $this->copyShowcasePackage();
        $this->rewriteShowcaseUi($package, static fn (array $ui): array => ['kit' => '^2.0'] + $ui);
        $this->installShowcase(publish: false, package: $package);

        $this->artisan('solutions:watch', ['--once' => true])
            ->expectsOutputToContain('showcase: console UI is built for kit ^2.0, this platform ships')
            ->assertExitCode(0);
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->installShowcase(publish: false);
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->artisan('solutions:watch', ['--once' => true])
            ->expectsOutputToContain('solutions:watch is a development tool')
            ->assertExitCode(1);

        $this->assertDirectoryDoesNotExist(public_path('solutions'));
    }

    public function test_the_interval_is_a_whole_number_of_seconds(): void
    {
        $this->installShowcase(publish: false);

        $this->artisan('solutions:watch', ['--interval' => '0'])
            ->expectsOutputToContain('--interval must be a whole number of seconds')
            ->assertExitCode(1);
    }

    private function cachedHash(): ?string
    {
        clearstatcache();

        return ($this->app->make(SolutionCache::class)->bundles() ?? [])['showcase']->hash ?? null;
    }

    private function hashOf(string $package): string
    {
        return mb_substr(hash_file('sha256', $package . '/dist/fapost-ui.json'), 0, 12);
    }
}
