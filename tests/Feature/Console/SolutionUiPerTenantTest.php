<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Domains\Channels\Contracts\ChannelWebhookRegistryInterface;
use App\Domains\Onboarding\Services\OnboardingState;
use App\Domains\Solution\Contracts\SolutionActivationStoreInterface;
use App\Domains\Solution\DTO\ActivationActor;
use App\Domains\Solution\Services\ActiveSolutions;
use App\Domains\Solution\Services\SolutionActivator;
use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Contracts\TenantInterface;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Models\TenantStatus;
use App\Domains\Tenancy\Services\TenantProvisioningService;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Http\Shell\SolutionUi;
use Database\Seeders\TenantAclSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Mockery;
use Tests\Feature\FeatureTestCase;
use Tests\Support\InMemorySolutionActivationStore;
use Tests\Support\InstallsShowcaseSolution;

/**
 * A Solution's prebuilt console UI reaches only the tenants that activated it: two tenants on their own hosts in one
 * `host`-mode process, the fixture Solution `showcase` turned on for one of them. Its application, menu, pages, bundle
 * map and Inertia version follow that tenant's activation and never reach the other, request after request in one
 * process that drops its scoped instances before each request, as a worker does between jobs; the process singletons
 * (the declarations, the published bundles) are kept throughout. Inside one scope that switches tenants, each tenant
 * is answered for itself.
 *
 * On SQLite every tenant shares one database, so the second tenant is a landlord row and activation is kept per tenant
 * id in memory ({@see InMemorySolutionActivationStore}); on PostgreSQL the second tenant is provisioned with a schema of
 * its own and activation is stored there.
 */
final class SolutionUiPerTenantTest extends FeatureTestCase
{
    use InstallsShowcaseSolution;

    private TenantInterface $alpha;

    private TenantInterface $beta;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TenantAclSeeder::class);

        // The Solution's routes are registered for this mode: without a panel domain, so every tenant host reaches them.
        config(['tenancy.resolution' => 'host']);
        $this->base = (string) config('tenancy.base_domain');

        $this->installShowcase();
        Route::middleware('admin')->get('admin/_probe', fn () => Inertia::render('Auth/Login', ['action' => 'probe']));

        $alpha = $this->app->make(TenantRepositoryInterface::class)->findBySlug('main');
        $this->assertNotNull($alpha);
        $this->alpha = $alpha;
        $this->beta  = $this->secondTenant();
    }

    protected function tearDown(): void
    {
        $this->removeShowcase();

        parent::tearDown();
    }

    public function test_the_ui_reaches_only_the_tenant_that_activated_it_and_leaves_with_its_deactivation(): void
    {
        $alphaAdmin = $this->admin($this->alpha);
        $betaAdmin  = $this->admin($this->beta);

        // Installed and published, active nowhere.
        $this->assertConsoleOf($this->alpha, $alphaAdmin, visible: false);
        $this->assertConsoleOf($this->beta, $betaAdmin, visible: false);
        $versionBefore = $this->version($this->beta, $betaAdmin);

        $this->activate($this->alpha);

        // Alternating hosts in one process: each request is answered for its own tenant.
        $this->assertConsoleOf($this->alpha, $alphaAdmin, visible: true);
        $this->assertConsoleOf($this->beta, $betaAdmin, visible: false);
        $this->assertConsoleOf($this->alpha, $alphaAdmin, visible: true);

        // The other tenant's Inertia version does not move: its console is not reloaded for a Solution it did not turn on.
        $this->assertSame($versionBefore, $this->version($this->beta, $betaAdmin));
        $this->assertNotSame($this->version($this->alpha, $alphaAdmin), $this->version($this->beta, $betaAdmin));

        $this->deactivate($this->alpha);

        $this->assertConsoleOf($this->alpha, $alphaAdmin, visible: false);
        $this->assertConsoleOf($this->beta, $betaAdmin, visible: false);
        $this->assertSame($versionBefore, $this->version($this->alpha, $alphaAdmin));
    }

    public function test_the_other_tenant_turning_it_on_reaches_only_that_tenant(): void
    {
        $alphaAdmin = $this->admin($this->alpha);
        $betaAdmin  = $this->admin($this->beta);

        $this->activate($this->beta);

        $this->assertConsoleOf($this->beta, $betaAdmin, visible: true);
        $this->assertConsoleOf($this->alpha, $alphaAdmin, visible: false);
    }

    public function test_one_scope_switching_tenants_answers_each_for_itself(): void
    {
        $this->activate($this->alpha);
        $this->app->forgetScopedInstances();

        $ui      = $this->app->make(SolutionUi::class);
        $answers = $this->inTenant($this->alpha, fn (): array => [
            $ui->isServed('showcase'),
            array_keys($ui->bundles()),
            $this->inTenant($this->beta, fn (): array => [$ui->isServed('showcase'), array_keys($ui->bundles()), $ui->versionSuffix()]),
            $ui->isServed('showcase'),
        ]);

        $this->assertSame([true, ['showcase'], [false, [], ''], true], $answers);
    }

    public function test_a_question_asked_before_the_tenant_is_resolved_is_not_remembered(): void
    {
        $this->activate($this->alpha);
        $this->app->forgetScopedInstances();

        $ui = $this->app->make(SolutionUi::class);
        $this->app->make(TenantContextInterface::class)->reset();

        $this->assertFalse($ui->isServed('showcase'));
        $this->assertTrue($this->inTenant($this->alpha, fn (): bool => $ui->isServed('showcase')));
    }

    /**
     * What a staff user of the tenant sees of `showcase` on the tenant's own host: its application in the switcher and
     * its menu, its page, the bundle in `#fapost-solutions`; or none of it and 404 on the page's direct URL.
     */
    private function assertConsoleOf(TenantInterface $tenant, User $user, bool $visible): void
    {
        $this->actingAs($user);
        $slug = $tenant->getSlug();

        $probe        = $this->visit($tenant, '/admin/_probe')->assertOk();
        $applications = array_column($probe->viewData('page')['props']['applications']['items'], 'key');
        $html         = (string) $probe->getContent();
        $page         = $this->visit($tenant, '/apps/showcase/board');

        if (! $visible) {
            $page->assertNotFound();
            $this->assertNotContains('showcase', $applications, "The application is not listed for {$slug}.");
            $this->assertStringContainsString('<script type="application/json" id="fapost-solutions">{}</script>', $html, "No bundle for {$slug}.");

            return;
        }

        $page->assertOk();
        $this->assertContains('showcase', $applications, "The application is listed for {$slug}.");
        $this->assertSame(['/apps/showcase/board'], array_column($this->props($page)['navigation']['groups'][0]['items'], 'href'), "Its menu for {$slug}.");
        $this->assertMatchesRegularExpression('#id="fapost-solutions">\{"showcase":\{"pages":\{"Board/Index":"[^"]+/solutions/showcase/#', $html, "Its bundle for {$slug}.");
    }

    private function version(TenantInterface $tenant, User $user): string
    {
        $this->actingAs($user);

        return (string) $this->visit($tenant, '/admin/_probe')->assertOk()->viewData('page')['version'];
    }

    /**
     * A request on the tenant's own host, in a fresh scope as every request of a real process is.
     */
    private function visit(TenantInterface $tenant, string $path): TestResponse
    {
        $this->app->forgetScopedInstances();

        return $this->get('http://' . $tenant->getSlug() . '.' . $this->base . $path);
    }

    /**
     * @return array<string, mixed>
     */
    private function props(TestResponse $response): array
    {
        return $response->viewData('page')['props'];
    }

    private function activate(TenantInterface $tenant): void
    {
        $this->inTenant($tenant, fn () => $this->app->make(SolutionActivator::class)->activate('showcase', ActivationActor::console()));
    }

    private function deactivate(TenantInterface $tenant): void
    {
        $this->inTenant($tenant, fn () => $this->app->make(SolutionActivator::class)->deactivate('showcase', ActivationActor::console()));
    }

    private function admin(TenantInterface $tenant): User
    {
        return $this->inTenant($tenant, static function (): User {
            $user = User::factory()->create();
            $user->assignRole(RoleEnum::Admin->value);

            return $user;
        });
    }

    private function inTenant(TenantInterface $tenant, callable $callback): mixed
    {
        return $this->app->make(TenantSwitcher::class)->runForTenant($tenant, $callback(...));
    }

    private function secondTenant(): TenantInterface
    {
        if (! $this->hasTenantSchemas()) {
            $this->app->instance(SolutionActivationStoreInterface::class, new InMemorySolutionActivationStore(fn (): TenantContextInterface => $this->app->make(TenantContextInterface::class)));
            $this->app->forgetInstance(ActiveSolutions::class);

            return Tenant::on('landlord')->create(['slug' => 'beta', 'schema_name' => 'tenant_beta', 'status' => TenantStatus::Active, 'config' => []]);
        }

        $webhooks = Mockery::mock(ChannelWebhookRegistryInterface::class);
        $webhooks->shouldReceive('warmup');
        $this->app->instance(ChannelWebhookRegistryInterface::class, $webhooks);

        $id = $this->app->make(TenantProvisioningService::class)
            ->provision('ui-beta', 'admin@ui-beta.test', 'S3cret-p@ss-value', 'Admin')
            ->getId();
        $tenant = Tenant::on('landlord')->findOrFail($id);

        // A provisioned tenant starts in the first-run wizard, which would hold its console; this one has finished it.
        $this->inTenant($tenant, fn () => $this->app->make(OnboardingState::class)->complete([]));

        return $tenant;
    }

    /**
     * Whether every tenant has a schema of its own (PostgreSQL); SQLite has one database for all of them.
     */
    private function hasTenantSchemas(): bool
    {
        return 'pgsql' === DB::connection('landlord')->getDriverName() && 'pgsql' === DB::connection((string) config('tenancy.tenant_connection'))->getDriverName();
    }
}
