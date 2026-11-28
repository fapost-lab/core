<?php

declare(strict_types=1);

namespace Tests\Fixtures\Solution;

use Fapost\Foundation\Console\Contracts\ConsoleExtensionsInterface;
use Fapost\Foundation\Contracts\CoreRegistrarInterface;
use Fapost\Foundation\Lifecycle\AbstractSolutionServiceProvider;
use RuntimeException;
use Tests\Fixtures\Solution\Actions\BrokenRunAction;

/**
 * A fixture Solution (id `broken`, action `broken.run`) whose provider throws in the phase a test binds under
 * {@see self::PHASE}: `register`, `extensions` (after it registered its action), `boot` (after it declared console
 * routes), or in a `booting` or `booted` callback of its own; a list names several, and `declare-in-booted` makes its
 * `booted` callback declare console routes, which the console contract refuses. `nested-booted` throws from a `booted`
 * callback added by another; `late-booting` throws from, and `late-booting-declares` declares in, a `booting` callback
 * added from `registerExtensions()`. Bound to nothing, it boots cleanly.
 */
final class BrokenServiceProvider extends AbstractSolutionServiceProvider
{
    public const string PHASE = 'fixture.broken.phase';

    protected function registerBindings(): void
    {
        $this->failIn('register');

        $this->booting(fn () => $this->failIn('booting'));
        $this->booted(function (): void {
            $this->failIn('booted');

            // A booted() callback that adds another one.
            $this->booted(fn () => $this->failIn('nested-booted'));

            // The console contract: declaring outside boot(), here in a booted() callback, is refused.
            if ($this->app->bound(self::PHASE) && in_array('declare-in-booted', (array) $this->app->make(self::PHASE), true)) {
                $this->app->make(ConsoleExtensionsInterface::class)->routes(static function (): void {
                });
            }
        });
    }

    protected function registerExtensions(CoreRegistrarInterface $registrar): void
    {
        $registrar->registerActionHandler(BrokenRunAction::class);

        // A booting() callback added this late, after Core adopted the ones from register(); it declares console routes,
        // which only the console window accepts.
        $this->booting(function (): void {
            $this->failIn('late-booting');

            if ($this->app->bound(self::PHASE) && in_array('late-booting-declares', (array) $this->app->make(self::PHASE), true)) {
                $this->app->make(ConsoleExtensionsInterface::class)->assistantRoutes(static function (): void {
                });
            }
        });

        $this->failIn('extensions');
    }

    protected function bootSolution(): void
    {
        $this->app->make(ConsoleExtensionsInterface::class)->routes(static function (): void {
        });

        $this->failIn('boot');
    }

    private function failIn(string $phase): void
    {
        if ($this->app->bound(self::PHASE) && in_array($phase, (array) $this->app->make(self::PHASE), true)) {
            throw new RuntimeException("The broken fixture failed in {$phase}.");
        }
    }
}
