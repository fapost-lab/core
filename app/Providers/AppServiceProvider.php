<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Platform\ArtisanPlatformMigrator;
use App\Console\Platform\PlatformMigratorInterface;
use App\Console\Platform\TenantUnservedChannelsFinder;
use App\Console\Platform\UnservedChannelsFinderInterface;
use App\Domains\Flow\Logging\DatabaseAnalyticsWriter;
use App\Domains\Forms\Validation\FormUploadLimits;
use App\Domains\Shared\Infrastructure\ModelAttributeRegistry;
use App\Domains\Shared\Infrastructure\RedisKeyPurger;
use App\Http\Shell\SolutionExtensions;
use App\Http\Shell\SolutionImportMap;
use App\Http\Shell\SolutionUi;
use App\Http\Shell\SolutionUiMapInterface;
use Fapost\Foundation\Analytics\Contracts\AnalyticsWriterInterface;
use Fapost\Foundation\Contracts\ModelAttributeResolverInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Application-level service provider.
 *
 * Binds shared infrastructure services and applies basic boot-time safeguards.
 */
final class AppServiceProvider extends ServiceProvider
{
    /**
     * Register application singletons and environment-specific providers.
     *
     * Current responsibility: bind {@see ModelAttributeRegistry} as a container singleton.
     */
    public function register(): void
    {
        $this->app->bind(PlatformMigratorInterface::class, ArtisanPlatformMigrator::class);
        $this->app->bind(UnservedChannelsFinderInterface::class, TenantUnservedChannelsFinder::class);

        Auth::provider('legacy-uuid-eloquent', function ($app, array $config): LegacyUuidUserProvider {
            /** @var class-string<\Illuminate\Contracts\Auth\Authenticatable&\Illuminate\Database\Eloquent\Model> $model */
            $model = $config['model'];

            return new LegacyUuidUserProvider($app['hash'], $model);
        });

        $this->app->singleton(ModelAttributeRegistry::class);
        $this->app->singleton(ModelAttributeResolverInterface::class, ModelAttributeRegistry::class);
        // Scoped: it holds the config repository (the Redis key prefix).
        $this->app->scoped(RedisKeyPurger::class);
        $this->app->scoped(DatabaseAnalyticsWriter::class);
        $this->app->scoped(AnalyticsWriterInterface::class, DatabaseAnalyticsWriter::class);
        // Per request: what a Solution adds depends on the tenant's active Solutions and on the user.
        $this->app->scoped(SolutionUi::class);
        $this->app->scoped(SolutionUiMapInterface::class, static fn ($app): SolutionUi => $app->make(SolutionUi::class));
        $this->app->scoped(SolutionExtensions::class);
        // Scoped: built from the configuration once per request or job, shared by the answer check and the upload path.
        $this->app->scoped(FormUploadLimits::class, static fn ($app): FormUploadLimits => FormUploadLimits::fromConfig(
            $app['config']->get('forms.uploads'),
            $app['config']->get('media.allowed_mime_types'),
        ));
    }

    /**
     * Apply safeguards and load base platform migrations.
     */
    public function boot(): void
    {
        DB::prohibitDestructiveCommands(
            $this->app->environment('production')
        );

        $this->loadMigrationsFrom(database_path('migrations/landlord'));

        // The console root view's import map and Solution bundle map; it must precede `@vite`.
        Blade::directive('solutionImports', static fn (): string => '<?php echo app(\\' . SolutionImportMap::class . '::class)->render(); ?>');

        // Files for a form's file field: 20 a minute for one link (the token's hash, never the token) and 60 for one address.
        RateLimiter::for('forms-upload', static function (Request $request): array {
            $token = $request->input('token');

            return [
                ...is_string($token) && '' !== $token ? [Limit::perMinute(20)->by('token:' . hash('sha256', $token))] : [],
                Limit::perMinute(60)->by('ip:' . (string) $request->ip()),
            ];
        });

        $this->app->booted(function (): void {
            $this->app->make(ModelAttributeRegistry::class)->freeze();
        });
    }
}
