<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Solution;

use App\Console\Platform\PlatformMigratorInterface;
use App\Console\Platform\UnservedChannelsFinderInterface;
use App\Domains\Solution\Services\SolutionCache;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Tests\Support\FakePlatformMigrator;
use Tests\Support\InstallsShowcaseSolution;
use Tests\TestCase;

/**
 * `solutions:publish` is the image build's half of `platform:update`: the same checks, then the console UI published to
 * `public/solutions/<id>/<hash>/` and the catalog cached, with no database touched. Neither the migrator nor the
 * unserved-channels finder may be reached: both fail the test if they are.
 */
final class PublishSolutionsCommandTest extends TestCase
{
    use InstallsShowcaseSolution;

    private FakePlatformMigrator $migrator;

    private ?string $copy = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migrator = new FakePlatformMigrator();
        $this->app->instance(PlatformMigratorInterface::class, $this->migrator);
        $this->app->instance(UnservedChannelsFinderInterface::class, new class () implements UnservedChannelsFinderInterface {
            public function find(): array
            {
                throw new RuntimeException('solutions:publish must not read tenant channels.');
            }
        });
    }

    protected function tearDown(): void
    {
        $this->removeShowcase();

        if (null !== $this->copy) {
            (new Filesystem())->deleteDirectory($this->copy);
        }

        parent::tearDown();
    }

    public function test_it_publishes_the_bundle_and_caches_the_catalog_without_migrating(): void
    {
        $this->installShowcase(publish: false);

        $this->artisan('solutions:publish')
            ->expectsOutputToContain('Console UI published (1 Solution(s))')
            ->expectsOutputToContain('Solution catalog cached')
            ->assertExitCode(0);

        $hash = mb_substr(hash_file('sha256', self::showcasePackage() . '/dist/fapost-ui.json'), 0, 12);

        $this->assertFileEquals(
            self::showcasePackage() . '/dist/assets/board-index-4c1d2a.js',
            public_path("solutions/showcase/{$hash}/assets/board-index-4c1d2a.js"),
        );
        $this->assertSame($hash, $this->app->make(SolutionCache::class)->bundles()['showcase']->hash ?? null);
        $this->assertSame(0, $this->migrator->landlordRuns);
    }

    public function test_a_failing_check_publishes_and_caches_nothing(): void
    {
        $this->copy = sys_get_temp_dir() . '/fapost-showcase-' . bin2hex(random_bytes(6));
        (new Filesystem())->copyDirectory(self::showcasePackage(), $this->copy);
        file_put_contents($this->copy . '/dist/assets/shell.php', '<?php echo 1;');
        $this->installShowcase(publish: false, package: $this->copy);

        $this->artisan('solutions:publish')
            ->expectsOutputToContain('showcase: fapost-ui.json: "assets/shell.php" is PHP')
            ->expectsOutputToContain('Nothing was published.')
            ->assertExitCode(1);

        $this->assertDirectoryDoesNotExist(public_path('solutions'));
        $this->assertFileDoesNotExist($this->app->make(SolutionCache::class)->path());
        $this->assertSame(0, $this->migrator->landlordRuns);
    }
}
