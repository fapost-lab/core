<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Console\Commands\Platform\InstallPlatformCommand;
use App\Domains\Tenancy\Repositories\TenantRepository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

/**
 * `platform:install` on a database nothing has migrated yet: the "already installed" check runs
 * before the landlord migrations, so it must read a missing `tenants` table as "not installed".
 *
 * The landlord connection is pointed at a fresh in-memory SQLite database of its own, so the test
 * never sees, nor touches, a migrated landlord whatever connection the run was configured with.
 */
final class InstallPlatformOnEmptyDatabaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.landlord' => [
            'driver'                  => 'sqlite',
            'database'                => ':memory:',
            'prefix'                  => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::purge('landlord');

        self::assertFalse(Schema::connection('landlord')->hasTable('tenants'));
    }

    public function test_no_tenant_exists_on_a_landlord_schema_that_was_never_migrated(): void
    {
        self::assertFalse((new TenantRepository())->existsAny());
    }

    public function test_install_passes_the_installed_check_and_runs_the_landlord_migrations(): void
    {
        Artisan::shouldReceive('call')
            ->once()
            ->with('migrate', Mockery::on(fn (array $arguments): bool => 'landlord' === $arguments['--database']
                    && true === $arguments['--force']))
            ->andReturn(InstallPlatformCommand::FAILURE);

        $command = $this->app->make(InstallPlatformCommand::class);
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            '--tenant-slug'    => 'app',
            '--admin-email'    => 'admin@example.test',
            '--admin-password' => 'secret',
        ]);

        // The mocked migration fails, so the run stops right after the step this test is about.
        self::assertSame(InstallPlatformCommand::FAILURE, $exitCode);
        self::assertStringNotContainsString('already installed', $tester->getDisplay());
        self::assertStringContainsString('Platform migrations failed', $tester->getDisplay());
    }
}
