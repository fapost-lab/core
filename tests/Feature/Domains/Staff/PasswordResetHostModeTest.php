<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Staff;

use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Jobs\SendPasswordResetEmailJob;
use App\Domains\Staff\Models\User;
use Database\Seeders\TenantAclSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\RunsInHostMode;
use Tests\Feature\FeatureTestCase;

/**
 * Password reset in `host` mode: the link is built from the host the visitor asked on, which is the tenant's own, and
 * only that host serves the pages.
 */
final class PasswordResetHostModeTest extends FeatureTestCase
{
    use RunsInHostMode;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TenantAclSeeder::class);
        $this->base = (string) config('tenancy.base_domain');

        $this->provisionSecondTenant();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->restoreTenancyResolution();
    }

    public function test_the_link_points_at_the_host_the_visitor_asked_on(): void
    {
        Queue::fake();
        $user = $this->user();

        $this->post("http://main.{$this->base}/admin/forgot-password", ['email' => $user->email])->assertSessionHasNoErrors();

        $url = $this->queuedUrl();

        $this->assertSame("main.{$this->base}", parse_url($url, PHP_URL_HOST));
        $this->assertStringContainsString('/admin/reset-password/', $url);
    }

    public function test_the_flow_works_end_to_end_on_the_tenant_host(): void
    {
        Queue::fake();
        $user = $this->user();
        $host = "http://main.{$this->base}";

        $this->post("{$host}/admin/forgot-password", ['email' => $user->email]);

        $url   = $this->queuedUrl();
        $token = basename((string) parse_url($url, PHP_URL_PATH));

        $this->get($host . parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/ResetPassword')
                ->where('token', $token)
                ->where('email', $user->email)
                ->etc());

        $this->post("{$host}/admin/reset-password", [
            'token'                 => $token,
            'email'                 => $user->email,
            'password'              => 'a-long-password',
            'password_confirmation' => 'a-long-password',
        ])->assertRedirect("{$host}/admin/login");

        $this->assertTrue(Hash::check('a-long-password', $user->fresh()->password));
    }

    public function test_base_domain_and_foreign_hosts_answer_404(): void
    {
        foreach (["http://{$this->base}", "http://ghost.{$this->base}", 'http://example.com'] as $origin) {
            $this->get("{$origin}/admin/forgot-password")->assertNotFound();
            $this->post("{$origin}/admin/forgot-password", ['email' => 'ann@example.com'])->assertNotFound();
            $this->get("{$origin}/admin/reset-password/token")->assertNotFound();
        }
    }

    private function queuedUrl(): string
    {
        $jobs = Queue::pushed(SendPasswordResetEmailJob::class);

        $this->assertCount(1, $jobs);

        return $jobs->first()->resetUrl;
    }

    private function user(): User
    {
        $user = User::factory()->create(['password' => Hash::make('secret-password')]);
        $user->assignRole(RoleEnum::Admin->value);

        return $user;
    }
}
