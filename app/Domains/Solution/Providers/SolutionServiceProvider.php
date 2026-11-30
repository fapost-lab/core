<?php

declare(strict_types=1);

namespace App\Domains\Solution\Providers;

use App\Domains\Solution\Console\ConsoleExtensionRegistry;
use App\Domains\Solution\Contracts\ConnectorRegistrarFactoryInterface;
use App\Domains\Solution\Contracts\SolutionActivationStoreInterface;
use App\Domains\Solution\Contracts\SolutionGrantSnapshotStoreInterface;
use App\Domains\Solution\Contracts\SolutionMigratorInterface;
use App\Domains\Solution\Contracts\SolutionRegistrarFactoryInterface;
use App\Domains\Solution\Contracts\SolutionSchemaStoreInterface;
use App\Domains\Solution\DTO\InstalledConnector;
use App\Domains\Solution\DTO\InstalledSolution;
use App\Domains\Solution\Enums\SolutionBootPhase;
use App\Domains\Solution\Exceptions\SolutionBootFailedException;
use App\Domains\Solution\Infrastructure\CacheSolutionGrantSnapshotStore;
use App\Domains\Solution\Infrastructure\CoreInstalledSolutionCatalog;
use App\Domains\Solution\Infrastructure\DatabaseSolutionMigrator;
use App\Domains\Solution\Infrastructure\EloquentSolutionActivationStore;
use App\Domains\Solution\Infrastructure\EloquentSolutionSchemaStore;
use App\Domains\Solution\Infrastructure\SolutionGrantCacheForgetter;
use App\Domains\Solution\Services\ActiveSolutions;
use App\Domains\Solution\Services\AllSolutionsEntitled;
use App\Domains\Solution\Services\DegradedSolutions;
use App\Domains\Solution\Services\InstalledConnectors;
use App\Domains\Solution\Services\InstalledPackagesReader;
use App\Domains\Solution\Services\InstalledSolutions;
use App\Domains\Solution\Services\NoSolutionStorefront;
use App\Domains\Solution\Services\PublishedSolutionUi;
use App\Domains\Solution\Services\SolutionActivator;
use App\Domains\Solution\Services\SolutionCache;
use App\Domains\Solution\Services\SolutionEntitlements;
use App\Domains\Solution\Services\SolutionScaffolder;
use App\Domains\Solution\Services\SolutionUiBundleReader;
use App\Domains\Solution\Services\SolutionUiCompatibility;
use App\Domains\Solution\Services\SolutionUiPublisher;
use App\Infrastructure\Solution\ConnectorChannelRegistrarFactory;
use App\Infrastructure\Solution\CoreSolutionQueue;
use App\Infrastructure\Solution\RunsSolutionJob;
use App\Infrastructure\Solution\SolutionCoreRegistrarFactory;
use Fapost\Foundation\Console\Contracts\ConsoleExtensionsInterface;
use Fapost\Foundation\Lifecycle\AbstractConnectorServiceProvider;
use Fapost\Foundation\Lifecycle\AbstractSolutionServiceProvider;
use Fapost\Foundation\Solution\Contracts\InstalledSolutionCatalogInterface;
use Fapost\Foundation\Solution\Contracts\SolutionEntitlementInterface;
use Fapost\Foundation\Solution\Contracts\SolutionStorefrontInterface;
use Fapost\Foundation\Solution\Queue\SolutionJobMiddlewareInterface;
use Fapost\Foundation\Solution\Queue\SolutionQueueInterface;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Throwable;

/**
 * Wires the Solution domain and boots the service provider of every installed connector and Solution with a valid
 * manifest, connectors first. A Solution's provider is never listed in `extra.laravel.providers`: Laravel's package
 * discovery would boot it whether or not its manifest holds up.
 *
 * Around each Solution provider's `boot()` the console registry is opened for that Solution's id and closed again, so
 * every console declaration is bound to the Solution that made it; after the application booted the registry is frozen.
 *
 * Whatever a Solution's provider throws — in its `register()`, in `registerExtensionsWith()` (the registrar's refusals
 * included) or in its `boot()` — degrades that Solution alone ({@see DegradedSolutions}): it is skipped for the rest of
 * the boot, what it registered or declared is taken back, it runs nothing in this process, and the exception is
 * reported. `platform:update` still refuses it. A connector's exception, or Core's own, still stops the process.
 */
final class SolutionServiceProvider extends ServiceProvider
{
    public const int REPORT_EVERY_SECONDS = 600;

    public function register(): void
    {
        // Depend on the image alone, never on a tenant, so a process may keep them.
        // singletonIf lets a test substitute them.
        $this->app->singletonIf(InstalledPackagesReader::class, fn ($app): InstalledPackagesReader => new InstalledPackagesReader($app->basePath('vendor')));
        $this->app->singletonIf(SolutionCache::class, fn ($app): SolutionCache => new SolutionCache($app->bootstrapPath('cache/fapost-solutions.php')));
        // The grants kept for a tenant go when the tenant is removed completely.
        $this->app->bind(SolutionGrantCacheForgetter::class);
        $this->app->tag(SolutionGrantCacheForgetter::class, 'tenancy.cache_forgetters');
        $this->app->singletonIf(InstalledSolutions::class);
        $this->app->singletonIf(InstalledConnectors::class);
        $this->app->singletonIf(ConsoleExtensionRegistry::class);
        // Which Solutions failed to boot in this process: image and process only, never a tenant (like the catalog).
        $this->app->singletonIf(DegradedSolutions::class);
        $this->app->singletonIf(SolutionBootGuard::class);
        $this->app->singletonIf(ConsoleExtensionsInterface::class, static fn (Application $app): ConsoleExtensionRegistry => $app->make(ConsoleExtensionRegistry::class));
        // The web root is read when the publisher is made, so a test can point it elsewhere first.
        $this->app->bindIf(SolutionUiPublisher::class, static fn (Application $app): SolutionUiPublisher => new SolutionUiPublisher(
            $app->make(SolutionUiBundleReader::class),
            $app->make(ConsoleExtensionRegistry::class),
            $app->make(Filesystem::class),
            $app->publicPath(),
        ));
        // The templates `make:solution` generates a package from live in Core's resources.
        $this->app->when(SolutionScaffolder::class)->needs('$stubPath')->give(static fn (Application $app): string => $app->resourcePath('stubs/solution'));
        $this->app->when(SolutionScaffolder::class)->needs('$corePath')->give(static fn (Application $app): string => $app->basePath());
        $this->app->singletonIf(PublishedSolutionUi::class);
        $this->app->singletonIf(SolutionUiCompatibility::class, static fn (Application $app): SolutionUiCompatibility => new SolutionUiCompatibility((array) config('solutions.console_runtime', [])));

        $this->app->bind(InstalledSolutionCatalogInterface::class, CoreInstalledSolutionCatalog::class);

        // Activation belongs to a tenant. `scoped`: a worker drops it before every job, and it keeps its
        // memo per tenant id, so no process holds one tenant's answer for another or past a deactivation.
        $this->app->bind(SolutionActivationStoreInterface::class, EloquentSolutionActivationStore::class);
        // The footprint of each Solution in the tenant's schema and the runner of its migrations: stateless, per call.
        $this->app->bind(SolutionSchemaStoreInterface::class, EloquentSolutionSchemaStore::class);
        $this->app->bind(SolutionMigratorInterface::class, DatabaseSolutionMigrator::class);
        $this->app->scoped(ActiveSolutions::class);
        // What a tenant may run is the operator's answer. bindIf: an operator package registers before this provider
        // and its binding wins; without one every installed Solution is entitled. Asked through the scoped,
        // tenant-keyed SolutionEntitlements only.
        $this->app->bindIf(SolutionEntitlementInterface::class, AllSolutionsEntitled::class);
        // The last answer's grants, kept per tenant in the shared cache store so an operator outage does not stop them.
        $this->app->bindIf(SolutionGrantSnapshotStoreInterface::class, static fn (Application $app): CacheSolutionGrantSnapshotStore => new CacheSolutionGrantSnapshotStore($app->make('cache')->store()));
        $this->app->scoped(SolutionEntitlements::class);
        // What an operator offers a tenant to connect; asked only by the Solutions screen. bindIf, like the entitlement.
        $this->app->bindIf(SolutionStorefrontInterface::class, NoSolutionStorefront::class);
        $this->app->bind(SolutionActivator::class);

        // Implemented outside the domain, in App\Infrastructure\Solution: it writes into the registries of the
        // domains a Solution extends.
        $this->app->singleton(SolutionRegistrarFactoryInterface::class, SolutionCoreRegistrarFactory::class);
        // Solution jobs: the dispatcher a Solution queues through and the gate Core puts in front of every job. Both
        // hold only the container and resolve the scoped tenant context and activation per call.
        $this->app->singleton(SolutionQueueInterface::class, CoreSolutionQueue::class);
        $this->app->singleton(SolutionJobMiddlewareInterface::class, RunsSolutionJob::class);
        $this->app->singleton(ConnectorRegistrarFactoryInterface::class, ConnectorChannelRegistrarFactory::class);

        // Connectors come first: they bring channels for the whole installation, which a Solution's flows may rely on.
        // There is no activation for them, only the provider and a registrar for their channels.
        $connectors = $this->app->make(InstalledConnectors::class)->all();

        foreach ($connectors as $connector) {
            $this->app->register($this->app->resolveProvider($connector->provider));
        }

        $solutions = $this->app->make(InstalledSolutions::class)->all();

        foreach ($solutions as $solution) {
            $this->registerSolution($solution);
        }

        // Runs after every provider's register() and before the first boot(): the registries are bound
        // and not yet frozen, and a Solution's registerExtensions() comes before its bootSolution().
        // boot() of this provider would be too late, Laravel boots the Solution providers first.
        $this->app->booting(function () use ($connectors, $solutions): void {
            $this->registerChannels($connectors);

            // Tests register fixture connectors after boot, so phpunit.xml leaves this open too (config/solutions.php).
            if ((bool) config('solutions.freeze_console_registry', true)) {
                $this->app->make(ConnectorRegistrarFactoryInterface::class)->freeze();
            }

            $this->registerExtensions($solutions);
        });
    }

    public function boot(): void
    {
        $this->optimizes(optimize: 'solutions:cache', clear: 'solutions:clear');

        // Tests register fixture Solutions after boot, so phpunit.xml leaves the registry open (config/solutions.php).
        $this->app->booted(function (): void {
            if ((bool) config('solutions.freeze_console_registry', true)) {
                $this->app->make(ConsoleExtensionRegistry::class)->freeze();
            }

            $this->reportDegraded();
        });
    }

    /**
     * Reports each Solution that failed to boot, at most once per Solution and error every ten minutes: PHP-FPM boots the
     * application on every request, and the same failure would otherwise be reported for each of them.
     */
    public function reportDegraded(): void
    {
        foreach ($this->app->make(DegradedSolutions::class)->all() as $failure) {
            $key = sprintf('fapost:solution-degraded:%s:%s', $failure->solutionId, hash('xxh128', $failure->phase->value . '|' . $failure->exceptionClass . '|' . $failure->message));

            try {
                $first = $this->app->make('cache')->store()->add($key, true, self::REPORT_EVERY_SECONDS);
            } catch (Throwable) {
                $first = true;
            }

            if (!$first) {
                continue;
            }

            // A reporter that fails must not take down the boot it reports on.
            try {
                report(SolutionBootFailedException::from($failure));
            } catch (Throwable) {
            }
        }
    }

    /**
     * Gives every connector its own registrar and lets it register its channels, before any Solution registers
     * anything. A violation is an exception, for the same reason as in {@see registerExtensions()}.
     *
     * @param  list<InstalledConnector>  $connectors
     */
    public function registerChannels(array $connectors): void
    {
        $factory = $this->app->make(ConnectorRegistrarFactoryInterface::class);

        foreach ($connectors as $connector) {
            $provider = $this->app->getProvider($connector->provider);

            if (!$provider instanceof AbstractConnectorServiceProvider) {
                throw new LogicException(sprintf('Connector "%s" (%s): provider %s is not registered.', $connector->id, $connector->package, $connector->provider));
            }

            $provider->registerChannelsWith($factory->forConnector($connector));
        }

        // Registration builds a throwaway media service per class, outside any tenant, and its scoped dependencies
        // would otherwise stay in the container for the rest of a PHP-FPM request.
        $this->app->forgetScopedInstances();
    }

    /**
     * Gives every Solution its own registrar and lets it register its extensions. Whatever one of them throws, a
     * registrar's refusal included, degrades that Solution alone: everything it registered is withdrawn, so it leaves
     * no entry behind, and the next Solution registers as usual. `platform:update` reports it and exits 1.
     *
     * @param  list<InstalledSolution>  $solutions
     */
    public function registerExtensions(array $solutions): void
    {
        // The factory reaches the node handler registry, which builds every Core handler when first resolved; an
        // installation without a Solution has nothing to register and leaves that to the first use, as before.
        if ([] === $solutions) {
            return;
        }

        $factory  = $this->app->make(SolutionRegistrarFactoryInterface::class);
        $degraded = $this->app->make(DegradedSolutions::class);

        foreach ($solutions as $solution) {
            // It failed to register: there is no provider to ask.
            if ($degraded->has($solution->id)) {
                continue;
            }

            $provider = null;

            try {
                $provider = $this->app->getProvider($solution->provider);

                if (!$provider instanceof AbstractSolutionServiceProvider) {
                    throw new LogicException(sprintf('Solution "%s" (%s): provider %s is not registered.', $solution->id, $solution->package, $solution->provider));
                }

                $provider->registerExtensionsWith($factory->forSolution($solution));

                // A booting() callback added here would otherwise run in Laravel's walk, before the guard and its window.
                if (!$this->app->isBooted()) {
                    $this->app->make(SolutionBootGuard::class)->adoptBootingCallbacks($provider);
                }
            } catch (Throwable $exception) {
                $factory->withdraw($solution);

                // Its booting() callbacks, those registerExtensions() added before it threw included, must not run: Laravel
                // calls them before boot(), where the guard would only find the Solution degraded.
                if ($provider instanceof AbstractSolutionServiceProvider) {
                    $this->app->make(SolutionBootGuard::class)->dropBootingCallbacks($provider);
                }

                // Nothing is declared yet in a normal boot; an application booted before this Solution was added has run its boot() already.
                $this->app->make(ConsoleExtensionRegistry::class)->discard($solution->id);
                $degraded->record($solution->id, SolutionBootPhase::Extensions, $exception);
            }
        }

        // Registration builds a throwaway handler per action, outside any tenant, and its scoped dependencies
        // would otherwise stay in the container for the rest of a PHP-FPM request.
        $this->app->forgetScopedInstances();
    }

    /**
     * Registers one Solution's provider. Its `boot` method is bound to {@see SolutionBootGuard::boot()} first, so that
     * Laravel's own boot of every provider runs it inside the console registry's window and catches what it throws.
     */
    private function registerSolution(InstalledSolution $solution): void
    {
        try {
            $provider = $this->app->resolveProvider($solution->provider);

            if (!$provider instanceof AbstractSolutionServiceProvider) {
                throw new LogicException(sprintf('Solution "%s" (%s): provider %s does not extend %s.', $solution->id, $solution->package, $solution->provider, AbstractSolutionServiceProvider::class));
            }

            $guard = $this->app->make(SolutionBootGuard::class);
            $guard->guard($provider, $solution);
            $this->app->bindMethod([$provider::class, 'boot'], static fn (AbstractSolutionServiceProvider $booting) => $guard->boot($booting));

            $this->app->register($provider);

            if (!$this->app->isBooted()) {
                $guard->adoptBootingCallbacks($provider);
            }
        } catch (Throwable $exception) {
            $this->app->make(DegradedSolutions::class)->record($solution->id, SolutionBootPhase::Register, $exception);
        }
    }
}
