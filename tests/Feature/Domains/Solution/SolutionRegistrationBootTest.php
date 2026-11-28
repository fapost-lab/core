<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Solution;

use App\Domains\Flow\Action\ActionHandlerRegistry;
use App\Domains\Flow\Commands\CommandActionTypeRegistry;
use App\Domains\Flow\Commands\SolutionCommandRegistry;
use App\Domains\Flow\Contracts\ActionHandlerFactoryInterface;
use App\Domains\Flow\Contracts\NodeHandlerFactoryInterface;
use App\Domains\Flow\Contracts\NodeHandlerRegistryInterface;
use App\Domains\Flow\Contracts\TriggerTypeFactoryInterface;
use App\Domains\Flow\Registry\NodeHandlerRegistry;
use App\Domains\Flow\Registry\TriggerTypeRegistry;
use App\Domains\Flow\State\StateNamespaceRegistry;
use App\Domains\Solution\Console\ConsoleExtensionRegistry;
use App\Domains\Solution\Enums\SolutionBootPhase;
use App\Domains\Solution\Providers\SolutionServiceProvider;
use App\Domains\Solution\Services\DegradedSolutions;
use App\Domains\Solution\Services\InstalledPackagesReader;
use App\Domains\Solution\Services\InstalledSolutions;
use App\Domains\Solution\Services\SolutionCache;
use App\Domains\Solution\Services\SolutionDiscoverer;
use App\Domains\Solution\Services\SolutionManifestValidator;
use App\Infrastructure\Flow\ContainerActionHandlerFactory;
use App\Infrastructure\Flow\ContainerNodeHandlerFactory;
use App\Infrastructure\Flow\ContainerTriggerTypeFactory;
use ArrayObject;
use Fapost\Foundation\Console\Exceptions\InvalidConsoleDeclarationException;
use Fapost\Foundation\Solution\Manifest\ManifestParser;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\Solution\Actions\FeedbackScoreAction;
use Tests\Fixtures\Solution\BrokenServiceProvider;
use Tests\Fixtures\Solution\FeedbackProbe;
use Tests\Fixtures\Solution\FeedbackServiceProvider;
use Tests\Support\FakeVendor;
use Tests\TestCase;

/**
 * Runs the real boot sequence on a fresh application: the booting callback of the Solution provider,
 * every provider's boot(), then the freeze of the registry. The shared test application is already booted,
 * so the order cannot be seen on it.
 */
final class SolutionRegistrationBootTest extends TestCase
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

    /**
     * @return array<string, array{0: string, 1: SolutionBootPhase}>
     */
    public static function brokenPhases(): array
    {
        return [
            'register'   => ['register', SolutionBootPhase::Register],
            'extensions' => ['extensions', SolutionBootPhase::Extensions],
            'boot'       => ['boot', SolutionBootPhase::Boot],
            'booting'    => ['booting', SolutionBootPhase::Boot],
            'booted'     => ['booted', SolutionBootPhase::Boot],
            // A booted() callback added by a booted() callback, and a booting() callback added from registerExtensions().
            'nested-booted' => ['nested-booted', SolutionBootPhase::Boot],
            'late-booting'  => ['late-booting', SolutionBootPhase::Boot],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: SolutionBootPhase}>
     */
    public static function phasesBeforeABrokenBootedCallback(): array
    {
        return [
            'boot'       => ['boot', SolutionBootPhase::Boot],
            'extensions' => ['extensions', SolutionBootPhase::Extensions],
        ];
    }

    /**
     * @return array<string, array{0: list<string>}>
     */
    public static function extensionFailuresAfterALateBootingCallback(): array
    {
        return [
            'late booting callback that throws'   => [['extensions', 'late-booting']],
            'late booting callback that declares' => [['extensions', 'late-booting-declares']],
        ];
    }

    public function test_extensions_are_registered_before_the_solution_boots_and_before_the_registry_freezes(): void
    {
        $log      = new ArrayObject();
        $app      = $this->freshApplication(FakeVendor::solutionComposer(), $log);
        $registry = $app->make(ActionHandlerRegistry::class);

        $app->booted(function () use ($log, $registry): void {
            $log->append('registry frozen with ' . implode(',', $registry->ids()));
            $registry->freeze();
        });

        $app->boot();

        $this->assertSame(
            ['registerExtensions', 'bootSolution', 'registry frozen with feedback.submit,feedback.score'],
            $log->getArrayCopy(),
        );
        $this->assertSame('feedback', $registry->ownerOf('feedback.submit'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('frozen');
        $registry->register(FeedbackScoreAction::class, 'feedback');
    }

    public function test_the_fixture_solution_registers_its_own_trigger_type_at_boot(): void
    {
        $app = $this->freshApplication(FakeVendor::solutionComposer(), new ArrayObject());

        $app->boot();

        $triggerTypes = $app->make(TriggerTypeRegistry::class);
        $this->assertSame(['feedback.submitted'], $triggerTypes->types());
        $this->assertSame('feedback', $triggerTypes->ownerOf('feedback.submitted'));
    }

    public function test_scoped_services_of_the_boot_time_handlers_do_not_outlive_registration(): void
    {
        $created = 0;
        $app     = $this->freshApplication(FakeVendor::solutionComposer(), new ArrayObject());
        $app->scoped(FeedbackProbe::class, static function () use (&$created): FeedbackProbe {
            ++$created;

            return new FeedbackProbe();
        });

        $app->boot();
        $duringRegistration = $created;

        $this->assertGreaterThan(0, $duringRegistration, 'The throwaway handler took the scoped probe.');

        $app->make(FeedbackProbe::class);

        $this->assertSame($duringRegistration + 1, $created, 'The request builds its own probe; the boot-time one was dropped.');
    }

    public function test_an_action_the_manifest_does_not_declare_degrades_that_solution_and_leaves_none_of_its_entries(): void
    {
        $app = $this->freshApplication(FakeVendor::solutionComposer(['actions' => ['feedback.score']]), new ArrayObject());

        $app->boot();

        $failure = $app->make(DegradedSolutions::class)->failureOf('feedback');
        $this->assertNotNull($failure);
        $this->assertSame(SolutionBootPhase::Extensions, $failure->phase);
        $this->assertStringContainsString('Solution "feedback" (acme/fapost-feedback) registers action "feedback.submit"', $failure->message);
        // feedback.score was registered before the refusal; it is withdrawn with everything else the Solution owns.
        $this->assertSame([], $app->make(ActionHandlerRegistry::class)->ids());
        $this->assertSame([], $app->make(TriggerTypeRegistry::class)->types());
        $this->assertNull($app->make(NodeHandlerRegistryInterface::class)->ownerOf('feedback.collect'));
        $this->assertFalse($app->make(StateNamespaceRegistry::class)->has('feedback'));
    }

    public function test_a_refusal_at_the_last_registration_withdraws_everything_registered_before_it(): void
    {
        // The command comes last in the fixture's registerExtensions(); without it in the manifest it is refused.
        $app = $this->freshApplication(FakeVendor::solutionComposer(['commands' => null]), new ArrayObject());

        $app->boot();

        $this->assertSame(SolutionBootPhase::Extensions, $app->make(DegradedSolutions::class)->failureOf('feedback')?->phase);
        $this->assertSame([], $app->make(ActionHandlerRegistry::class)->ids());
        $this->assertNull($app->make(NodeHandlerRegistryInterface::class)->ownerOf('feedback.collect'));
        $this->assertSame([], $app->make(TriggerTypeRegistry::class)->types());
        $this->assertSame([], $app->make(CommandActionTypeRegistry::class)->types());
        $this->assertSame([], $app->make(SolutionCommandRegistry::class)->commands());
        $this->assertFalse($app->make(StateNamespaceRegistry::class)->has('feedback'));
    }

    #[DataProvider('brokenPhases')]
    public function test_a_solution_whose_provider_throws_degrades_alone_and_the_next_one_boots(string $phase, SolutionBootPhase $expected): void
    {
        $log = new ArrayObject();
        $app = $this->freshApplication([self::brokenComposer(), FakeVendor::solutionComposer()], $log, $phase);

        $app->boot();

        $degraded = $app->make(DegradedSolutions::class);
        $this->assertSame(['broken'], array_keys($degraded->all()));
        $this->assertSame($expected, $degraded->failureOf('broken')?->phase);
        $this->assertSame('The broken fixture failed in ' . $phase . '.', $degraded->failureOf('broken')->message);

        // The other Solution registered and booted as if nothing happened.
        $this->assertSame(['registerExtensions', 'bootSolution'], $log->getArrayCopy());
        $actions = $app->make(ActionHandlerRegistry::class);
        $this->assertSame('feedback', $actions->ownerOf('feedback.submit'));
        // Whichever phase it failed in, it leaves no action behind.
        $this->assertFalse($actions->has('broken.run'));

        // Its console declarations are gone and the registry's window is closed again.
        $console = $app->make(ConsoleExtensionRegistry::class);
        $this->assertArrayNotHasKey('broken', $console->tenantRoutes());
        $console->enter('other');
        $console->leave();
    }

    #[DataProvider('phasesBeforeABrokenBootedCallback')]
    public function test_a_solution_that_already_failed_runs_none_of_its_booted_callbacks(string $phase, SolutionBootPhase $expected): void
    {
        // Its booted() callback would throw too: had Laravel run it after the guard, the boot would stop here.
        $app = $this->freshApplication([self::brokenComposer(), FakeVendor::solutionComposer()], new ArrayObject(), [$phase, 'booted']);

        $app->boot();

        $failure = $app->make(DegradedSolutions::class)->failureOf('broken');
        $this->assertSame($expected, $failure?->phase);
        $this->assertSame('The broken fixture failed in ' . $phase . '.', $failure->message);
        $this->assertSame('feedback', $app->make(ActionHandlerRegistry::class)->ownerOf('feedback.submit'));
    }

    public function test_a_console_declaration_from_a_booted_callback_is_refused_and_degrades_the_solution(): void
    {
        $app = $this->freshApplication([self::brokenComposer(), FakeVendor::solutionComposer()], new ArrayObject(), ['declare-in-booted']);

        $app->boot();

        $failure = $app->make(DegradedSolutions::class)->failureOf('broken');
        $this->assertSame(SolutionBootPhase::Boot, $failure?->phase);
        $this->assertSame(InvalidConsoleDeclarationException::class, $failure->exceptionClass);
        // What it declared inside boot() is dropped with it.
        $this->assertArrayNotHasKey('broken', $app->make(ConsoleExtensionRegistry::class)->tenantRoutes());
        $this->assertSame('feedback', $app->make(ActionHandlerRegistry::class)->ownerOf('feedback.submit'));
    }

    /**
     * registerExtensions() adds a booting() callback and then throws: Laravel would run that callback before the guard.
     *
     * @param  list<string>  $phases
     */
    #[DataProvider('extensionFailuresAfterALateBootingCallback')]
    public function test_a_booting_callback_of_a_solution_that_failed_in_extensions_never_runs(array $phases): void
    {
        $log = new ArrayObject();
        $app = $this->freshApplication([self::brokenComposer(), FakeVendor::solutionComposer()], $log, $phases);

        $app->boot();

        $this->assertSame(SolutionBootPhase::Extensions, $app->make(DegradedSolutions::class)->failureOf('broken')?->phase);
        $this->assertArrayNotHasKey('broken', $app->make(ConsoleExtensionRegistry::class)->assistantRouteClosures());
        $this->assertSame(['registerExtensions', 'bootSolution'], $log->getArrayCopy(), 'The next Solution boots.');
        $this->assertSame('feedback', $app->make(ActionHandlerRegistry::class)->ownerOf('feedback.submit'));
    }

    public function test_a_booting_callback_added_from_register_extensions_runs_inside_the_console_window(): void
    {
        $app = $this->freshApplication([self::brokenComposer(), FakeVendor::solutionComposer()], new ArrayObject(), ['late-booting-declares']);

        $app->boot();

        $this->assertSame([], $app->make(DegradedSolutions::class)->all());
        $this->assertCount(1, $app->make(ConsoleExtensionRegistry::class)->assistantRouteClosures()['broken']);
    }

    public function test_a_solution_whose_provider_does_not_throw_is_not_degraded(): void
    {
        $app = $this->freshApplication([self::brokenComposer(), FakeVendor::solutionComposer()], new ArrayObject());

        $app->boot();

        $this->assertSame([], $app->make(DegradedSolutions::class)->all());
        $this->assertTrue($app->make(ActionHandlerRegistry::class)->has('broken.run'));
        $this->assertCount(1, $app->make(ConsoleExtensionRegistry::class)->tenantRoutes()['broken']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function brokenComposer(): array
    {
        return FakeVendor::solutionComposer(
            ['id' => 'broken', 'name' => 'Broken', 'actions' => ['broken.run'], 'state' => null, 'provider' => BrokenServiceProvider::class],
            ['name' => 'acme/fapost-broken'],
        );
    }

    /**
     * @param  array<string, mixed>|list<array<string, mixed>>  $composers  one composer.json or several
     * @param  string|list<string>|null  $brokenPhase  where {@see BrokenServiceProvider} throws; null: nowhere
     */
    private function freshApplication(array $composers, ArrayObject $log, string|array|null $brokenPhase = null): Application
    {
        foreach (array_is_list($composers) ? $composers : [$composers] as $composer) {
            $this->vendor->package($composer);
        }

        $this->vendor->write();

        $app = new Application(base_path());
        $app->instance('config', new Repository(['solutions' => ['freeze_console_registry' => false]]));
        $app->instance(InstalledSolutions::class, new InstalledSolutions(
            new SolutionCache(dirname($this->vendor->path) . '/fapost-solutions.php'),
            new SolutionDiscoverer(
                new InstalledPackagesReader($this->vendor->path),
                new SolutionManifestValidator(new ManifestParser()),
            ),
        ));
        $app->instance(FeedbackServiceProvider::LOG, $log);

        if (null !== $brokenPhase) {
            $app->instance(BrokenServiceProvider::PHASE, $brokenPhase);
        }
        $app->singleton(ActionHandlerFactoryInterface::class, ContainerActionHandlerFactory::class);
        $app->singleton(ActionHandlerRegistry::class);
        $app->singleton(NodeHandlerFactoryInterface::class, ContainerNodeHandlerFactory::class);
        $app->singleton(NodeHandlerRegistryInterface::class, NodeHandlerRegistry::class);
        $app->singleton(StateNamespaceRegistry::class);
        $app->singleton(TriggerTypeFactoryInterface::class, ContainerTriggerTypeFactory::class);
        $app->singleton(TriggerTypeRegistry::class);
        $app->singleton(\App\Domains\Flow\Contracts\CommandExtensionFactoryInterface::class, \App\Infrastructure\Flow\ContainerCommandExtensionFactory::class);
        $app->singleton(CommandActionTypeRegistry::class);
        $app->singleton(SolutionCommandRegistry::class);
        $app->instance(\Psr\Log\LoggerInterface::class, new \Psr\Log\NullLogger());
        $app->register(SolutionServiceProvider::class);

        return $app;
    }
}
