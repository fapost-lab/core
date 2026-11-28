<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Solution;

use App\Domains\Solution\Enums\SolutionBootPhase;
use App\Domains\Solution\Exceptions\SolutionBootFailedException;
use App\Domains\Solution\Providers\SolutionServiceProvider;
use App\Domains\Solution\Services\DegradedSolutions;
use App\Domains\Solution\Services\InstalledConnectors;
use App\Domains\Solution\Services\InstalledPackagesReader;
use App\Domains\Solution\Services\InstalledSolutions;
use App\Domains\Solution\Services\SolutionCache;
use App\Domains\Solution\Services\SolutionDiscoverer;
use App\Domains\Solution\Services\SolutionManifestValidator;
use Fapost\Foundation\Solution\Contracts\InstalledSolutionCatalogInterface;
use Fapost\Foundation\Solution\Manifest\ManifestParser;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Fixtures\Connectors\Echo\EchoConnectorServiceProvider;
use Tests\Fixtures\Solution\FeedbackServiceProvider;
use Tests\Support\FakeVendor;
use Tests\TestCase;

final class SolutionServiceProviderTest extends TestCase
{
    private FakeVendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vendor = new FakeVendor();
    }

    protected function tearDown(): void
    {
        $this->vendor->cleanup();

        parent::tearDown();
    }

    public function test_core_boots_the_provider_of_a_valid_solution(): void
    {
        $this->vendor->package(FakeVendor::solutionComposer());
        $this->app->instance(InstalledSolutions::class, $this->installedSolutions());

        $this->assertNull($this->app->getProvider(FeedbackServiceProvider::class));

        (new SolutionServiceProvider($this->app))->register();

        $this->assertInstanceOf(FeedbackServiceProvider::class, $this->app->getProvider(FeedbackServiceProvider::class));
    }

    public function test_core_does_not_boot_the_provider_of_an_invalid_solution(): void
    {
        $this->vendor->package(FakeVendor::solutionComposer(['id' => 'x']));
        $this->app->instance(InstalledSolutions::class, $this->installedSolutions());

        (new SolutionServiceProvider($this->app))->register();

        $this->assertNull($this->app->getProvider(FeedbackServiceProvider::class));
    }

    public function test_core_boots_the_provider_of_a_valid_connector_before_the_solution_providers(): void
    {
        $this->vendor->package(FakeVendor::solutionComposer())->package(FakeVendor::connectorComposer());
        $this->bindInstalled();

        (new SolutionServiceProvider($this->app))->register();

        $this->assertInstanceOf(EchoConnectorServiceProvider::class, $this->app->getProvider(EchoConnectorServiceProvider::class));

        $loaded = array_keys($this->app->getLoadedProviders());
        $this->assertLessThan(
            array_search(FeedbackServiceProvider::class, $loaded, true),
            array_search(EchoConnectorServiceProvider::class, $loaded, true),
        );
    }

    public function test_core_does_not_boot_the_provider_of_an_invalid_connector(): void
    {
        $this->vendor->package(FakeVendor::connectorComposer(['channels' => null]));
        $this->bindInstalled();

        (new SolutionServiceProvider($this->app))->register();

        $this->assertNull($this->app->getProvider(EchoConnectorServiceProvider::class));
    }

    public function test_the_foundation_catalog_is_answered_from_the_installed_solutions(): void
    {
        $this->vendor->package(FakeVendor::solutionComposer(), '1.2.0');
        $this->app->instance(InstalledSolutions::class, $this->installedSolutions());

        $catalog = $this->app->make(InstalledSolutionCatalogInterface::class);

        $this->assertCount(1, $catalog->all());
        $this->assertSame('feedback', $catalog->all()[0]->id);
        $this->assertSame('Feedback', $catalog->all()[0]->name);
        $this->assertSame('1.2.0', $catalog->find('feedback')?->version);
        $this->assertTrue($catalog->has('feedback'));
        $this->assertFalse($catalog->has('hr'));
        $this->assertNull($catalog->find('hr'));
    }

    public function test_the_application_boots_with_no_solutions_installed(): void
    {
        $this->assertSame([], $this->app->make(InstalledSolutionCatalogInterface::class)->all());
    }

    public function test_a_boot_failure_is_reported_once_per_solution_and_error_however_often_the_process_boots(): void
    {
        Exceptions::fake();
        $degraded = $this->app->make(DegradedSolutions::class);
        $degraded->record('feedback', SolutionBootPhase::Boot, new RuntimeException('Missing FEEDBACK_KEY.'));
        $provider = new SolutionServiceProvider($this->app);

        // Every PHP-FPM request boots the application again and finds the same failure.
        $provider->reportDegraded();
        $provider->reportDegraded();

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(static fn (SolutionBootFailedException $exception): bool => 'Solution "feedback" failed to boot (boot): RuntimeException: Missing FEEDBACK_KEY.' === $exception->getMessage()
            && $exception->getPrevious() instanceof RuntimeException);

        // Another error of the same Solution is news.
        $this->app->forgetInstance(DegradedSolutions::class);
        $this->app->make(DegradedSolutions::class)->record('feedback', SolutionBootPhase::Register, new RuntimeException('Something else.'));
        $provider->reportDegraded();

        Exceptions::assertReportedCount(2);
    }

    private function installedSolutions(): InstalledSolutions
    {
        $this->vendor->write();

        return new InstalledSolutions($this->cache(), $this->discoverer());
    }

    private function bindInstalled(): void
    {
        $this->vendor->write();

        $this->app->instance(InstalledSolutions::class, new InstalledSolutions($this->cache(), $this->discoverer()));
        $this->app->instance(InstalledConnectors::class, new InstalledConnectors($this->cache(), $this->discoverer()));
    }

    private function cache(): SolutionCache
    {
        return new SolutionCache(dirname($this->vendor->path) . '/fapost-solutions.php');
    }

    private function discoverer(): SolutionDiscoverer
    {
        return new SolutionDiscoverer(
            new InstalledPackagesReader($this->vendor->path),
            new SolutionManifestValidator(new ManifestParser()),
        );
    }
}
