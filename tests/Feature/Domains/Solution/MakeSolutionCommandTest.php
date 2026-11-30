<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Solution;

use App\Domains\Solution\DTO\SolutionUiBundle;
use App\Domains\Solution\Services\SolutionScaffolder;
use App\Domains\Solution\Services\SolutionUiCompatibility;
use Fapost\Foundation\Console\Bundle\UiBundleParser;
use Fapost\Foundation\Solution\Manifest\ManifestParser;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * `make:solution` generates a Solution package that holds up on its own: a manifest and console bundle Foundation
 * accepts, a bundle that fits this Core, PHP that parses and is clean under the package's own Pint, and nothing written
 * when anything is refused.
 */
final class MakeSolutionCommandTest extends TestCase
{
    private const array EXPECTED_FILES = [
        '.gitattributes',
        '.github/workflows/ci.yml',
        '.gitignore',
        'README.md',
        'composer.json',
        'dist/assets/home-r8MD90Oc.js',
        'dist/fapost-ui.json',
        'lang/en/console.php',
        'package-lock.json',
        'package.json',
        'phpunit.xml',
        'pint.json',
        'resources/js/pages/Home.vue',
        'src/Actions/GreetAction.php',
        'src/TicketsController.php',
        'src/TicketsServiceProvider.php',
        'tests/Feature/TicketsSolutionTest.php',
        'tests/Unit/GreetActionTest.php',
        'tests/Unit/ManifestTest.php',
        'tests/bootstrap.php',
        'vite.config.js',
    ];

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/fapost-make-solution-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->root);

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function namespaces(): array
    {
        return [
            'before Fapost' => ['Acme\\Tickets'],
            'after PHPUnit' => ['Zeta\\Tickets'],
        ];
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function refusals(): array
    {
        return [
            'package name'          => [['id' => 'tickets', 'package' => 'Acme/Solution Tickets']],
            'namespace identifier'  => [['id' => 'tickets', 'package' => 'acme/solution-2fa']],
            'id Foundation rejects' => [['id' => 'Bad-Id', 'package' => 'acme/solution-tickets']],
            'multiline name'        => [['id' => 'tickets', 'package' => 'acme/solution-tickets', '--name' => "A\nB"]],
        ];
    }

    public function test_it_generates_the_package_with_derived_defaults(): void
    {
        $target = $this->generate('tickets', 'acme/solution-tickets');

        $this->assertSame(self::EXPECTED_FILES, $this->filesIn($target));

        foreach ($this->filesIn($target) as $path) {
            $this->assertStringNotContainsString('%%', $path);
            $this->assertStringNotContainsString('%%', (string) file_get_contents($target . '/' . $path), $path);
        }

        $composer = $this->decode($target . '/composer.json');

        $this->assertSame('acme/solution-tickets', $composer['name']);
        $this->assertSame('Acme\\Tickets\\', array_key_first($composer['autoload']['psr-4']));
        $this->assertSame('Acme\\Tickets\\TicketsServiceProvider', $composer['extra']['fapost']['provider']);
        $this->assertSame('Tickets', $composer['extra']['fapost']['name']);
        $this->assertSame('@acme/solution-tickets-ui', $this->decode($target . '/package.json')['name']);
    }

    public function test_the_manifest_and_the_bundle_hold_up_and_the_bundle_fits_this_core(): void
    {
        $target   = $this->generate('tickets', 'acme/solution-tickets', ['--name' => 'Ticket "Desk" \'s']);
        $manifest = (new ManifestParser())->parse($this->decode($target . '/composer.json'));

        $this->assertSame([], $manifest->lines());
        $this->assertSame('tickets', $manifest->manifest?->id);
        $this->assertSame('Ticket "Desk" \'s', $manifest->manifest->name);
        $this->assertSame(['tickets.greet'], $manifest->manifest->actions);

        $bundle = (new UiBundleParser())->parse($this->decode($target . '/dist/fapost-ui.json'), 'tickets');

        $this->assertSame([], $bundle->lines());
        $this->assertNotNull($bundle->bundle);

        foreach ($bundle->bundle->pages as $file) {
            $this->assertFileExists($target . '/dist/' . $file);
        }

        $ui = new SolutionUiBundle('tickets', 'hash', $bundle->bundle->pages, $bundle->bundle->components, $bundle->bundle->css, $bundle->bundle->kit, $bundle->bundle->vue, $bundle->bundle->inertia);

        $this->assertSame([], $this->app->make(SolutionUiCompatibility::class)->mismatches($ui));
    }

    #[DataProvider('namespaces')]
    public function test_the_generated_php_parses_and_is_clean_under_the_packages_own_pint(string $namespace): void
    {
        $target = $this->generate('tickets', 'acme/solution-tickets', ['--namespace' => $namespace]);

        foreach ($this->filesIn($target) as $path) {
            if (str_ends_with($path, '.php')) {
                $lint = new Process([PHP_BINARY, '-l', $target . '/' . $path]);
                $lint->run();

                $this->assertSame(0, $lint->getExitCode(), $path . ': ' . $lint->getOutput() . $lint->getErrorOutput());
            }
        }

        $pint = new Process([PHP_BINARY, base_path('vendor/bin/pint'), '--test', '--config', $target . '/pint.json', $target . '/src', $target . '/tests', $target . '/lang'], $target);
        $pint->run();

        $this->assertSame(0, $pint->getExitCode(), $pint->getOutput() . $pint->getErrorOutput());
        $this->assertStringContainsString('namespace ' . $namespace . ';', (string) file_get_contents($target . '/src/TicketsServiceProvider.php'));
    }

    public function test_the_next_steps_name_the_overlay_entry_for_where_the_package_was_written(): void
    {
        $this->artisan('make:solution', ['id' => 'tickets', 'package' => 'acme/solution-tickets', '--path' => $this->root . '/elsewhere'])
            ->expectsOutputToContain('"url": "' . $this->root . '/elsewhere"')
            ->assertExitCode(0);

        $inside = 'storage/framework/testing/make-solution-' . bin2hex(random_bytes(6));

        try {
            $this->artisan('make:solution', ['id' => 'tickets', 'package' => 'acme/solution-tickets', '--path' => $inside])
                ->expectsOutputToContain('"url": "' . $inside . '"')
                ->assertExitCode(0);
        } finally {
            (new Filesystem())->deleteDirectory(base_path($inside));
        }
    }

    public function test_the_readme_commands_fit_a_package_inside_core(): void
    {
        $readme = $this->generateInsideCore('');

        $this->assertStringContainsString('"url": "' . $readme['path'] . '"', $readme['text']);
        $this->assertStringContainsString('cd ' . $readme['path'] . "\n", $readme['text']);
        $this->assertStringContainsString('php ../../../../vendor/bin/phpunit -c phpunit.xml', $readme['text']);
        $this->assertStringContainsString('`../../../../vendor/bin/pint --config pint.json', $readme['text']);
    }

    public function test_the_readme_commands_follow_the_depth_of_a_package_inside_core(): void
    {
        $readme = $this->generateInsideCore('/nested/solution-tickets');

        $this->assertStringContainsString('"url": "' . $readme['path'] . '"', $readme['text']);
        $this->assertStringContainsString('php ../../../../../../vendor/bin/phpunit', $readme['text']);
    }

    public function test_the_readme_commands_fit_a_package_outside_core(): void
    {
        $target = $this->generate('tickets', 'acme/solution-tickets');
        $readme = (string) file_get_contents($target . '/README.md');

        $this->assertStringContainsString('"url": "' . $target . '"', $readme);
        $this->assertStringContainsString('cd ' . $target . "\n", $readme);
        $this->assertStringContainsString('php ' . base_path() . '/vendor/bin/phpunit -c phpunit.xml', $readme);
        $this->assertStringContainsString('FAPOST_CORE_PATH', $readme);
    }

    public function test_the_readme_commands_quote_a_path_with_a_space(): void
    {
        $target = $this->root . "/my solutions/it's tickets";

        $this->artisan('make:solution', ['id' => 'tickets', 'package' => 'acme/solution-tickets', '--path' => $target])->assertExitCode(0);

        $readme = (string) file_get_contents($target . '/README.md');

        $this->assertStringContainsString('"url": "' . $target . '"', $readme);
        $this->assertStringContainsString("cd '" . str_replace("'", "'\\''", $target) . "'\n", $readme);
    }

    public function test_a_path_that_climbs_out_of_core_counts_as_outside(): void
    {
        $scaffolder = $this->app->make(SolutionScaffolder::class);
        $root       = base_path();

        $this->assertSame('packages/solution-tickets', $scaffolder->packagePath($root . '/packages/./solution-tickets'));
        $this->assertSame('../..', $scaffolder->coreFromPackage($root . '/packages/x/../solution-tickets'));
        $this->assertSame('..', $scaffolder->coreFromPackage($root . '\\modules'));

        foreach ([$root . '/../elsewhere/pkg', $root . '/packages/../../x', $root . '/packages/..', $root] as $escaping) {
            $this->assertStringStartsNotWith('packages', $scaffolder->packagePath($escaping));
            $this->assertSame($root, $scaffolder->coreFromPackage($escaping), $escaping);
        }

        $this->assertSame(dirname($root) . '/elsewhere/pkg', $scaffolder->packagePath($root . '/../elsewhere/pkg'));
    }

    public function test_windows_paths_keep_their_root(): void
    {
        $scaffolder = $this->app->make(SolutionScaffolder::class, ['corePath' => 'C:\\Core\\']);

        $this->assertSame('packages/solution-tickets', $scaffolder->packagePath('c:\\Core\\packages\\solution-tickets\\'));
        $this->assertSame('../..', $scaffolder->coreFromPackage('c:\\Core\\packages\\solution-tickets'));
        $this->assertSame('D:/work/pkg', $scaffolder->packagePath('D:\\work\\x\\..\\pkg'));
        $this->assertSame('//server/share/pkg', $scaffolder->packagePath('\\\\server\\share\\pkg'));
        $this->assertSame('C:/Core', $scaffolder->coreFromPackage('//server/share/pkg'));
    }

    public function test_an_empty_existing_directory_is_accepted(): void
    {
        mkdir($this->root . '/empty');

        $this->artisan('make:solution', ['id' => 'tickets', 'package' => 'acme/solution-tickets', '--path' => $this->root . '/empty'])
            ->expectsOutputToContain('Generated acme/solution-tickets')
            ->assertExitCode(0);

        $this->assertFileExists($this->root . '/empty/composer.json');
    }

    /**
     * @param  array<string, string>  $input
     */
    #[DataProvider('refusals')]
    public function test_a_refusal_writes_nothing(array $input): void
    {
        $this->artisan('make:solution', $input + ['--path' => $this->root . '/out'])->assertExitCode(1);

        $this->assertDirectoryDoesNotExist($this->root . '/out');
    }

    public function test_a_non_empty_target_is_refused_and_left_as_it_was(): void
    {
        mkdir($this->root . '/taken');
        file_put_contents($this->root . '/taken/keep.txt', 'mine');

        $this->artisan('make:solution', ['id' => 'tickets', 'package' => 'acme/solution-tickets', '--path' => $this->root . '/taken'])
            ->expectsOutputToContain('is not empty')
            ->assertExitCode(1);

        $this->assertSame(['keep.txt'], array_map('basename', glob($this->root . '/taken/*') ?: []));
    }

    /**
     * Generates into a directory under Core's root (with an optional subdirectory) and returns the README with the path the package sits at.
     *
     * @return array{path: string, text: string}
     */
    private function generateInsideCore(string $subdirectory): array
    {
        $base = 'storage/framework/testing/make-solution-' . bin2hex(random_bytes(6));
        $path = $base . $subdirectory;

        try {
            $this->artisan('make:solution', ['id' => 'tickets', 'package' => 'acme/solution-tickets', '--path' => $path])->assertExitCode(0);

            return ['path' => $path, 'text' => (string) file_get_contents(base_path($path . '/README.md'))];
        } finally {
            (new Filesystem())->deleteDirectory(base_path($base));
        }
    }

    /**
     * @param  array<string, string>  $options
     */
    private function generate(string $id, string $package, array $options = []): string
    {
        $target = $this->root . '/out-' . bin2hex(random_bytes(3));

        $this->artisan('make:solution', ['id' => $id, 'package' => $package, '--path' => $target] + $options)->assertExitCode(0);

        return $target;
    }

    /**
     * @return list<string> sorted, relative to the directory
     */
    private function filesIn(string $directory): array
    {
        $paths = [];

        foreach ((new Filesystem())->allFiles($directory, true) as $file) {
            $paths[] = str_replace('\\', '/', $file->getRelativePathname());
        }

        sort($paths);

        return $paths;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $file): array
    {
        return json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }
}
