<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Contracts\CoreBootstrapInterface;
use App\Domains\Tenancy\Contracts\FlowScheduleRegistryInterface;
use App\Domains\Tenancy\Contracts\PlatformSettingsReaderInterface;
use App\Domains\Tenancy\Contracts\SupportAccessRedeemerInterface;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Contracts\TenantDatabaseManagerInterface;
use App\Domains\Tenancy\Contracts\TenantDeletionRequestRepositoryInterface;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Contracts\TenantResolverInterface;
use App\Domains\Tenancy\Contracts\WebhookRegistryHealthCheckerInterface;
use App\Domains\Tenancy\Contracts\WebhookRegistryReaderInterface;
use App\Domains\Tenancy\Contracts\WebhookRegistryWriterInterface;
use App\Domains\Tenancy\Database\TenantDatabaseManager;
use App\Domains\Tenancy\Database\TenantPostgresConnection;
use App\Domains\Tenancy\Infrastructure\CoreBuilderModeUsage;
use App\Domains\Tenancy\Infrastructure\CorePlatformSettings;
use App\Domains\Tenancy\Infrastructure\CoreSupportAccess;
use App\Domains\Tenancy\Infrastructure\CoreTenantDecommissioner;
use App\Domains\Tenancy\Infrastructure\CoreTenantDirectory;
use App\Domains\Tenancy\Infrastructure\CoreTenantProvisioner;
use App\Domains\Tenancy\Infrastructure\CoreTenantRenamer;
use App\Domains\Tenancy\Infrastructure\CoreTenantReservations;
use App\Domains\Tenancy\Infrastructure\CoreTenantUsage;
use App\Domains\Tenancy\Infrastructure\EloquentWebhookRegistryReader;
use App\Domains\Tenancy\Infrastructure\LandlordFlowScheduleRegistry;
use App\Domains\Tenancy\Infrastructure\ReportableTenants;
use App\Domains\Tenancy\Repositories\TenantDeletionRequestRepository;
use App\Domains\Tenancy\Repositories\TenantRepository;
use App\Domains\Tenancy\Services\AlwaysActiveAccessMode;
use App\Domains\Tenancy\Services\ByteQuota;
use App\Domains\Tenancy\Services\ConfigTenantResolver;
use App\Domains\Tenancy\Services\CoreBootstrap;
use App\Domains\Tenancy\Services\CoreTenantDataExport;
use App\Domains\Tenancy\Services\CurrentAccessState;
use App\Domains\Tenancy\Services\DomainBootstrapper;
use App\Domains\Tenancy\Services\HostModeDeploymentCheck;
use App\Domains\Tenancy\Services\HostTenantResolver;
use App\Domains\Tenancy\Services\LimitAnnouncer;
use App\Domains\Tenancy\Services\LimitRegistry;
use App\Domains\Tenancy\Services\NeverAllowsSelfDeletion;
use App\Domains\Tenancy\Services\NoLimitNotice;
use App\Domains\Tenancy\Services\NoPeriodUsage;
use App\Domains\Tenancy\Services\PeriodQuota;
use App\Domains\Tenancy\Services\PlatformSettingRegistry;
use App\Domains\Tenancy\Services\PlatformSettings;
use App\Domains\Tenancy\Services\RecordLimitWatch;
use App\Domains\Tenancy\Services\RecordQuota;
use App\Domains\Tenancy\Services\RequestHostClassifier;
use App\Domains\Tenancy\Services\SupportAccessTokenStore;
use App\Domains\Tenancy\Services\TenantCaches;
use App\Domains\Tenancy\Services\TenantContext;
use App\Domains\Tenancy\Services\TenantOwnCacheForgetter;
use App\Domains\Tenancy\Services\TenantProvisioningService;
use App\Domains\Tenancy\Services\TenantSlugPolicy;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Domains\Tenancy\Services\TenantUsageCounters;
use App\Domains\Tenancy\Services\UnlimitedTenantLimits;
use App\Domains\Tenancy\Services\UnlimitedUsageMeter;
use App\Domains\Tenancy\Services\WebhookRegistryHealthChecker;
use App\Domains\Tenancy\Services\WebhookRegistryWriter;
use App\Domains\Tenancy\Settings\BuiltTenantSettings;
use App\Domains\Tenancy\Settings\TenantSettings;
use App\Domains\Tenancy\Support\TenancyResolutionMode;
use App\Domains\Tenancy\ValueObjects\PlatformSettingField;
use Closure;
use Fapost\Foundation\Analytics\Contracts\BuilderModeUsageInterface;
use Fapost\Foundation\Quota\Contracts\LimitNoticeInterface;
use Fapost\Foundation\Quota\Contracts\LimitRegistryInterface;
use Fapost\Foundation\Quota\Contracts\PeriodUsageInterface;
use Fapost\Foundation\Quota\Contracts\RecordQuotaInterface;
use Fapost\Foundation\Quota\Contracts\TenantLimitsInterface;
use Fapost\Foundation\Quota\Contracts\TenantUsageInterface;
use Fapost\Foundation\Quota\Contracts\UsageMeterInterface;
use Fapost\Foundation\Settings\Contracts\PlatformSettingsInterface;
use Fapost\Foundation\Settings\Enums\PlatformSettingType;
use Fapost\Foundation\Tenancy\Contracts\SupportAccessInterface;
use Fapost\Foundation\Tenancy\Contracts\TenantAccessModeInterface;
use Fapost\Foundation\Tenancy\Contracts\TenantDataExportInterface;
use Fapost\Foundation\Tenancy\Contracts\TenantDecommissionerInterface;
use Fapost\Foundation\Tenancy\Contracts\TenantDirectoryInterface;
use Fapost\Foundation\Tenancy\Contracts\TenantProvisionerInterface;
use Fapost\Foundation\Tenancy\Contracts\TenantRenamerInterface;
use Fapost\Foundation\Tenancy\Contracts\TenantReservationInterface;
use Fapost\Foundation\Tenancy\Contracts\TenantSelfDeletionPolicyInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\ServiceProvider;
use Spatie\LaravelSettings\SettingsCache;
use Spatie\LaravelSettings\SettingsMapper;
use Spatie\Permission\PermissionRegistrar;

/**
 * Tenancy domain provider.
 *
 * Registers tenant-context, tenant database management, runtime bootstrapping, and webhook registry writing.
 */
final class DomainServiceProvider extends ServiceProvider
{
    /**
     * Register tenancy bindings (scoped/singleton) for per-request tenant isolation.
     */
    public function register(): void
    {
        // Every pgsql connection (landlord included, not only the tenant one)
        // can then have its search_path moved while it stays open. The class
        // adds nothing else; TenantDatabaseManager relies on it to switch
        // tenants without dropping a transaction that is already running.
        Connection::resolverFor(
            'pgsql',
            static fn ($pdo, string $database, string $prefix, array $config): TenantPostgresConnection => new TenantPostgresConnection($pdo, $database, $prefix, $config),
        );

        $this->app->scoped(TenantContextInterface::class, TenantContext::class);

        $this->app->scoped(
            TenantDatabaseManagerInterface::class,
            TenantDatabaseManager::class,
        );

        $this->app->bind(
            TenantRepositoryInterface::class,
            TenantRepository::class,
        );

        // The mode is read (and validated) when the resolver is built, not at boot: a bad value must
        // fail the first tenant use, but must not stop `config:clear` from fixing it.
        $this->app->bind(TenantResolverInterface::class, fn ($app): TenantResolverInterface => match (TenancyResolutionMode::fromConfig()) {
            TenancyResolutionMode::Single => $app->make(ConfigTenantResolver::class),
            TenancyResolutionMode::Host   => $app->make(HostTenantResolver::class),
        });
        $this->app->bind(RequestHostClassifier::class, fn ($app): RequestHostClassifier => new RequestHostClassifier(
            TenancyResolutionMode::fromConfig(),
            (string) $app['config']->get('tenancy.base_domain'),
            $app['config']->get('tenancy.default_tenant_slug'),
            $app->make(TenantSlugPolicy::class),
            $this->platformSubdomains($app['config']),
        ));
        $this->app->bind(TenantProvisionerInterface::class, CoreTenantProvisioner::class);
        // Plain bind as well: Core is the only implementation of slug reservation, and nothing in Core calls it.
        $this->app->bind(TenantReservationInterface::class, CoreTenantReservations::class);
        $this->app->bind(TenantDirectoryInterface::class, CoreTenantDirectory::class);
        // Plain bind: Core is the only implementation of renaming a tenant, and nothing in Core calls it.
        $this->app->bind(TenantRenamerInterface::class, CoreTenantRenamer::class);
        // Plain bind: Core is the only implementation of removing a tenant; an operator package calls it and never replaces it.
        $this->app->bind(TenantDecommissionerInterface::class, CoreTenantDecommissioner::class);
        // bindIf: the operator package that lets an owner delete the workspace binds its own answer first. Without
        // one the answer is no, so a self-hosted installation never offers it.
        // Plain bind: Core is the only implementation of the export page's address; an operator package only reads it.
        $this->app->bind(TenantDataExportInterface::class, CoreTenantDataExport::class);
        $this->app->bindIf(TenantSelfDeletionPolicyInterface::class, NeverAllowsSelfDeletion::class);
        $this->app->bind(TenantDeletionRequestRepositoryInterface::class, TenantDeletionRequestRepository::class);
        // What Tenancy keeps in the cache per tenant, and what the other domains tag, is forgotten with the tenant.
        $this->app->when(TenantOwnCacheForgetter::class)->needs('$permissionCacheKey')->giveConfig('permission.cache.key', 'spatie.permission.cache');
        $this->app->when(TenantOwnCacheForgetter::class)->needs('$permissionCacheStore')->giveConfig('permission.cache.store', 'default');
        $this->app->tag(TenantOwnCacheForgetter::class, 'tenancy.cache_forgetters');
        $this->app->when(TenantCaches::class)->needs('$forgetters')->giveTagged('tenancy.cache_forgetters');

        // Core is the only implementation of support access, so a plain bind: an operator package
        // calls the contract and never replaces it. Without the package the feature stays off
        // (`tenancy.support_access.enabled`), not unbound.
        $this->app->bind(SupportAccessInterface::class, CoreSupportAccess::class);
        $this->app->bind(SupportAccessRedeemerInterface::class, SupportAccessTokenStore::class);

        $this->app->when(TenantProvisioningService::class)
            ->needs('$leaseSeconds')
            ->giveConfig('tenancy.provisioning.lease_seconds', 900);

        $this->app->when(ConfigTenantResolver::class)
            ->needs('$defaultTenantSlug')
            ->giveConfig('tenancy.default_tenant_slug');

        $this->app->bind(
            TenantSlugPolicy::class,
            fn ($app): TenantSlugPolicy => new TenantSlugPolicy($this->reservedSlugs($app['config'])),
        );

        $this->app->scoped(CoreBootstrap::class);
        $this->app->scoped(CoreBootstrapInterface::class, fn ($app): CoreBootstrap => $app->make(CoreBootstrap::class));
        $this->app->scoped(DomainBootstrapper::class);
        $this->app->scoped(TenantSwitcher::class, fn ($app): TenantSwitcher => new TenantSwitcher(
            $app->make(TenantContextInterface::class),
            $app->make(TenantDatabaseManagerInterface::class),
            $app->make(PermissionRegistrar::class),
            (string) config('permission.cache.key'),
        ));
        $this->registerQuota();
        $this->registerPlatformSettings();
        $this->registerAccessMode();

        $this->app->singleton(WebhookRegistryWriterInterface::class, WebhookRegistryWriter::class);
        $this->app->bind(WebhookRegistryHealthCheckerInterface::class, WebhookRegistryHealthChecker::class);
        $this->app->singleton(WebhookRegistryReaderInterface::class, EloquentWebhookRegistryReader::class);
        $this->app->singleton(FlowScheduleRegistryInterface::class, LandlordFlowScheduleRegistry::class);

        // CoreBootstrap memoizes the booted tenant id; once TenantSwitcher restores
        // the previous context that memo is stale and must be dropped, otherwise a
        // subsequent boot() within the same scope would be skipped for the wrong tenant.
        $this->app->afterResolving(TenantSwitcher::class, function (TenantSwitcher $switcher, $app): void {
            $switcher->registerRestoreHook(function () use ($app): void {
                $app->make(CoreBootstrapInterface::class)->reset();
            });
        });

        // TenantSettings is bound scoped, and a scoped instance is forgotten between queue jobs but not inside
        // runForTenant(): a sync job or a nested switch would otherwise read the instance already loaded for the
        // outer tenant. The instance the container built is hidden for the length of the switch and put back
        // afterwards; one bound with instance() (a test's TenantSettings::fake()) is left where it is. The settings
        // mapper is scoped the same way and its per-class config remembers whether the last load came from the
        // cache and which properties are locked, so it is forgotten on both sides of the switch.
        $this->app->scoped(BuiltTenantSettings::class);
        $this->app->extend(TenantSettings::class, static function (TenantSettings $settings, $app): TenantSettings {
            $app->make(BuiltTenantSettings::class)->instance = $settings;

            return $settings;
        });
        $this->app->afterResolving(TenantSwitcher::class, function (TenantSwitcher $switcher, $app): void {
            $switcher->registerContextHook(static function () use ($app): Closure {
                // Answers the instance it hid, or null when the container holds none it built (nothing, or a fake).
                $hideBuilt = static function () use ($app): ?TenantSettings {
                    $built  = $app->make(BuiltTenantSettings::class);
                    $hidden = null;

                    if (null !== $built->instance && $app->make(TenantSettings::class) === $built->instance) {
                        $hidden = $built->instance;
                        $app->forgetInstance(TenantSettings::class);
                    }

                    $built->instance = null;
                    $app->forgetInstance(SettingsMapper::class);

                    return $hidden;
                };

                $outer = $hideBuilt();

                return static function () use ($app, $hideBuilt, $outer): void {
                    $hideBuilt();

                    if (null !== $outer) {
                        $app->instance(TenantSettings::class, $outer);
                        $app->make(BuiltTenantSettings::class)->instance = $outer;
                    }
                };
            });
        });
    }

    /**
     * Close the limit registry once every provider has registered its keys.
     */
    public function boot(): void
    {
        $this->checkHostModeDeployment();
        $this->isolateSettingsCachePerTenant();

        $this->app->make(PlatformSettingRegistry::class)->register(new PlatformSettingField(
            key: 'tenancy.rename.redirect_days',
            type: PlatformSettingType::Integer,
            configKey: 'tenancy.rename.redirect_days',
            fallback: 30,
            label: 'Redirect after a rename',
            description: 'How many days the old address of a renamed tenant still forwards to the new one. 0 switches forwarding off. Read when a tenant is renamed, so it does not change forwarding already set up.',
            group: 'Tenants',
            unit: 'days',
            min: 0,
            max: 365,
            hostModeOnly: true,
        ));

        $this->app->booted(function (): void {
            if (! $this->app->environment('testing')) {
                $this->app->make(LimitRegistry::class)->freeze();
                $this->app->make(PlatformSettingRegistry::class)->freeze();
            }
        });
    }

    /**
     * Keeps tenant settings cached under a key of the tenant's own.
     *
     * The settings cache store is shared by every tenant and every worker, and the key spatie builds
     * from the class alone would serve one tenant's settings to another. The prefix mirrors the
     * per-tenant permission cache key. The resolver reads the tenant context on every call and keeps
     * nothing itself, so it is safe in a worker that serves many tenants; with no tenant it answers
     * `landlord`, never an empty prefix, so that key cannot collide with a tenant's.
     */
    private function isolateSettingsCachePerTenant(): void
    {
        SettingsCache::resolvePrefixUsing(static function (): string {
            $context = Container::getInstance()->make(TenantContextInterface::class);

            return $context->isResolved() ? 'tenant.' . $context->get()->getId() : 'landlord';
        });
    }

    /**
     * Refuses to serve web requests in `host` mode with sessions that cannot work there.
     *
     * Console and queue processes boot without it: they hold no session, and a worker that
     * dies on a web-only setting could not even run `config:clear` to repair it. `about` lists
     * what is wrong either way, including advice that never stops a request.
     */
    private function checkHostModeDeployment(): void
    {
        $check = new HostModeDeploymentCheck($this->app['config']);

        AboutCommand::add('Tenancy', static fn (): array => [
            'Host mode problems' => [] === ($found = [...$check->errors(), ...$check->warnings()]) ? 'none' : implode(' ', $found),
        ]);

        if (! $this->app->runningInConsole()) {
            $check->assertWorkable();
        }
    }

    /**
     * Core's platform-wide settings: the field registry lives as long as the worker and holds no
     * values; the settings themselves are read once per request or job (scoped).
     */
    private function registerPlatformSettings(): void
    {
        $this->app->singleton(PlatformSettingRegistry::class, fn (): PlatformSettingRegistry => new PlatformSettingRegistry());
        $this->app->scoped(PlatformSettings::class);
        $this->app->scoped(PlatformSettingsReaderInterface::class, fn ($app): PlatformSettings => $app->make(PlatformSettings::class));
        // Plain bind: Core is the only implementation; an operator package calls it and never replaces it.
        $this->app->bind(PlatformSettingsInterface::class, CorePlatformSettings::class);
    }

    /**
     * Limit registry, the default "no limits" answers and the record and per-period quota services.
     *
     * Package providers register before application providers, so the default is bound with
     * bindIf: an operator package that already bound {@see TenantLimitsInterface} or
     * {@see UsageMeterInterface} keeps its binding.
     */
    private function registerQuota(): void
    {
        $this->app->singleton(LimitRegistry::class, fn (): LimitRegistry => new LimitRegistry());
        $this->app->singleton(LimitRegistryInterface::class, fn ($app): LimitRegistry => $app->make(LimitRegistry::class));
        $this->app->bindIf(TenantLimitsInterface::class, UnlimitedTenantLimits::class);
        // Not a singleton: it reads the scoped tenant context.
        $this->app->bind(RecordQuotaInterface::class, RecordQuota::class);
        // Same for the per-period usage meter: an operator's binding made earlier wins.
        $this->app->bindIf(UsageMeterInterface::class, UnlimitedUsageMeter::class);
        // And the operator's wording of the limit notification: by default it has nothing to add.
        $this->app->bindIf(LimitNoticeInterface::class, NoLimitNotice::class);
        // And the operator's report of per-period use for the usage page: by default it reports nothing.
        $this->app->bindIf(PeriodUsageInterface::class, NoPeriodUsage::class);
        // Not a singleton: it reads the scoped tenant context.
        $this->app->bind(LimitAnnouncer::class);
        $this->app->bind(RecordLimitWatch::class);
        // Not a singleton either: it reads the scoped tenant context.
        $this->app->bind(PeriodQuota::class);
        // And the stored-bytes check, which reads the context the same way.
        $this->app->bind(ByteQuota::class);
        // The counters are closures filled by the domains at boot; they hold no tenant data.
        $this->app->singleton(TenantUsageCounters::class);
        // Plain bind: Core is the only implementation of the usage report, called by an operator package.
        $this->app->bind(TenantUsageInterface::class, CoreTenantUsage::class);
        // Plain bind for the same reason. The staff domain owns the count; it is handed in here so Tenancy
        // does not import Staff.
        $this->app->bind(BuilderModeUsageInterface::class, fn ($app): CoreBuilderModeUsage => new CoreBuilderModeUsage(
            $app->make(TenantSwitcher::class),
            $app->make(ReportableTenants::class),
            User::countByBuilderMode(...),
        ));
    }

    /**
     * The default "everything is active" access mode and the per-request state it feeds.
     *
     * Bound with bindIf for the same reason as the limits: an operator package that already bound
     * {@see TenantAccessModeInterface} keeps its binding.
     */
    private function registerAccessMode(): void
    {
        $this->app->bindIf(TenantAccessModeInterface::class, AlwaysActiveAccessMode::class);
        $this->app->scoped(CurrentAccessState::class);
    }

    /**
     * Slugs no tenant may claim: the configured list plus the platform's own
     * ingress hostnames and declared platform subdomains, minus the default tenant slug.
     *
     * Ingress hostnames are derived rather than listed so that pointing the
     * gateway at a different subdomain reserves that name automatically. A
     * hand-maintained list would silently fall out of step with the URL that
     * actually receives webhooks.
     *
     * @return list<string>
     */
    private function reservedSlugs(ConfigRepository $config): array
    {
        $reserved = array_map(mb_strtolower(...), (array) $config->get('tenancy.reserved_slugs', []));

        foreach ([...$this->ingressLabels($config), ...$this->platformSubdomains($config)] as $label) {
            $reserved[] = $label;
        }

        // The stock single-tenant installation provisions the default tenant, so its own slug
        // must stay assignable even when the list would otherwise claim it. With one tenant per
        // host there is no default tenant, and `app.<base>` is as reserved as any other name.
        $default = TenancyResolutionMode::Host === TenancyResolutionMode::tryFrom((string) $config->get('tenancy.resolution'))
            ? ''
            : mb_strtolower((string) $config->get('tenancy.default_tenant_slug'));

        return array_values(array_filter(
            array_unique($reserved),
            static fn (string $slug): bool => '' !== $slug && $slug !== $default,
        ));
    }

    /**
     * Declared platform subdomains, read at resolve time so that a label an operator
     * package adds while registering is seen.
     *
     * @return list<string>
     */
    private function platformSubdomains(ConfigRepository $config): array
    {
        $labels = array_map(
            static fn (mixed $label): string => mb_strtolower(mb_trim((string) $label)),
            (array) $config->get('tenancy.platform_subdomains', []),
        );

        return array_values(array_unique(array_filter($labels, static fn (string $label): bool => '' !== $label)));
    }

    /**
     * Subdomain labels of the platform's own ingress URLs, when they sit under
     * the tenancy base domain.
     *
     * @return list<string>
     */
    private function ingressLabels(ConfigRepository $config): array
    {
        $baseDomain = mb_strtolower((string) $config->get('tenancy.base_domain'));

        if ('' === $baseDomain) {
            return [];
        }

        $labels = [];

        foreach (['webhook.base_url', 'webhook.ingress.gateway_url'] as $key) {
            $host = parse_url((string) $config->get($key), PHP_URL_HOST);

            if (! is_string($host)) {
                continue;
            }

            $suffix = '.' . $baseDomain;
            $host   = mb_strtolower($host);

            if (! str_ends_with($host, $suffix)) {
                continue;
            }

            $label = mb_substr($host, 0, -mb_strlen($suffix));

            // Only a direct child of the base domain maps onto a tenant slug.
            if ('' !== $label && ! str_contains($label, '.')) {
                $labels[] = $label;
            }
        }

        return $labels;
    }
}
