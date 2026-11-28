<?php

declare(strict_types=1);

namespace App\Domains\Solution\Providers;

use App\Domains\Solution\Console\ConsoleExtensionRegistry;
use App\Domains\Solution\Contracts\SolutionRegistrarFactoryInterface;
use App\Domains\Solution\DTO\InstalledSolution;
use App\Domains\Solution\Enums\SolutionBootPhase;
use App\Domains\Solution\Services\DegradedSolutions;
use Closure;
use Fapost\Foundation\Lifecycle\AbstractSolutionServiceProvider;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Throwable;
use WeakMap;

/**
 * Runs a Solution provider's `boot()` so that its exception degrades that Solution alone.
 *
 * Laravel boots every provider itself, one after another, and an exception in one stops them all. So
 * {@see SolutionServiceProvider} binds the `boot` method of each Solution provider's class to {@see self::boot()}
 * (a container method binding, which Laravel's `bootProvider()` honours), and the guard runs, inside the console
 * registry's window for that Solution's id: the provider's own `booting()` callbacks (taken from it when it was
 * registered, see {@see self::adoptBootingCallbacks()}) and the real `boot()`; then, after the window closed, its
 * `booted()` callbacks (taken from it before Laravel would run them), still guarded. A Solution that already failed in an earlier phase, or fails here, runs none of its
 * `booted()` callbacks. On a throw, everything it registered is withdrawn, its console declarations are dropped and it is
 * recorded as degraded.
 *
 * A closure the provider hands to the application itself (`$this->app->booted(...)`) is out of reach and still stops
 * the process if it throws.
 */
final class SolutionBootGuard
{
    /** @var WeakMap<AbstractSolutionServiceProvider, InstalledSolution> by provider instance; two Solutions may share a provider class */
    private WeakMap $solutions;

    /** @var WeakMap<AbstractSolutionServiceProvider, list<callable>> the provider's `booting()` callbacks, run inside the guard */
    private WeakMap $booting;

    public function __construct(
        private readonly DegradedSolutions $degraded,
        private readonly ConsoleExtensionRegistry $console,
        private readonly Container $container,
    ) {
        $this->solutions = new WeakMap();
        $this->booting   = new WeakMap();
    }

    /**
     * Takes the provider under guard, before it is registered: an application that has already booted boots it at once.
     */
    public function guard(AbstractSolutionServiceProvider $provider, InstalledSolution $solution): void
    {
        $this->solutions[$provider] = $solution;
    }

    /**
     * Moves the provider's `booting()` callbacks here, so Laravel's own walk finds none and they run inside
     * {@see self::boot()}. Called once its `register()` has run and again after its `registerExtensionsWith()`, which may
     * add more; each call appends. Only before the application boots: after it, they have already run.
     */
    public function adoptBootingCallbacks(AbstractSolutionServiceProvider $provider): void
    {
        $this->booting[$provider] = [...($this->booting[$provider] ?? []), ...self::take($provider, 'bootingCallbacks')];
    }

    /**
     * Drops the provider's `booting()` callbacks, adopted or still on it, for a Solution that failed before it booted.
     */
    public function dropBootingCallbacks(AbstractSolutionServiceProvider $provider): void
    {
        unset($this->booting[$provider]);
        self::take($provider, 'bootingCallbacks');
    }

    public function boot(AbstractSolutionServiceProvider $provider): void
    {
        $solution = $this->solutions[$provider] ?? null;

        // A provider of that class Core did not register as a Solution's (a test may build one by hand): boot it as is.
        if (null === $solution) {
            $provider->boot();

            return;
        }

        // Failed in an earlier phase: nothing of it runs, its `booted()` callbacks included, which Laravel would run next.
        if ($this->degraded->has($solution->id)) {
            $this->dropBootingCallbacks($provider);
            self::take($provider, 'bootedCallbacks');

            return;
        }

        $this->console->enter($solution->id);

        try {
            // Adopted ones first, then any the provider added since; a booting() callback may add another.
            $booting = $this->booting[$provider] ?? [];
            unset($this->booting[$provider]);

            do {
                foreach ($booting as $callback) {
                    $this->container->call($callback);
                }

                $booting = self::take($provider, 'bootingCallbacks');
            } while ([] !== $booting);

            $provider->boot();
        } catch (Throwable $exception) {
            // Its booted() callbacks belong to a Solution that did not boot; Laravel must not run them after the guard.
            self::take($provider, 'bootedCallbacks');
            $this->fail($solution, $exception);

            return;
        } finally {
            $this->console->leave();
        }

        // Taken now, before Laravel's bootProvider() would run them unguarded, and run after the console window closed:
        // a declaration from a booted() callback is refused, as the console contract says, and degrades the Solution.
        // Until the list stays empty: a booted() callback may add another, which Laravel would otherwise run unguarded.
        try {
            while ([] !== ($booted = self::take($provider, 'bootedCallbacks'))) {
                foreach ($booted as $callback) {
                    $this->container->call($callback);
                }
            }
        } catch (Throwable $exception) {
            self::take($provider, 'bootedCallbacks');
            $this->fail($solution, $exception);
        }
    }

    /**
     * Empties one of the provider's callback lists (protected in Laravel's ServiceProvider) and returns what it held.
     *
     * @return list<callable>
     */
    private static function take(ServiceProvider $provider, string $property): array
    {
        // Bound to ServiceProvider's scope, so it may read and clear the protected list.
        $take = static function (ServiceProvider $owner) use ($property): array {
            $callbacks          = array_values($owner->{$property});
            $owner->{$property} = [];

            return $callbacks;
        };

        return Closure::bind($take, null, ServiceProvider::class)($provider);
    }

    private function fail(InstalledSolution $solution, Throwable $exception): void
    {
        $this->withdraw($solution);
        $this->console->discard($solution->id);
        $this->degraded->record($solution->id, SolutionBootPhase::Boot, $exception);
    }

    /**
     * Takes back what the Solution registered. Its registrations happened before any provider booted and the registries
     * freeze only once the application has booted, so they are still open here; a test that boots a fixture into an
     * application booted long ago meets them frozen, and then the entries stay, never run because the Solution is degraded.
     */
    private function withdraw(InstalledSolution $solution): void
    {
        try {
            // Resolved only here: the registries behind it belong to domains whose providers register after this one.
            $this->container->make(SolutionRegistrarFactoryInterface::class)->withdraw($solution);
        } catch (LogicException) {
        }
    }
}
