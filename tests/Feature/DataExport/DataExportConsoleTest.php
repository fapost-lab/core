<?php

declare(strict_types=1);

namespace Tests\Feature\DataExport;

use App\Domains\Audit\Models\ActivityEntry;
use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Models\User;
use App\Domains\Staff\Services\PlatformSupportUserService;
use App\Domains\Staff\Support\SupportAccessSession;
use App\Infrastructure\DataExport\Enums\ExportStatus;
use App\Infrastructure\DataExport\Jobs\BuildWorkspaceExportJob;
use App\Infrastructure\DataExport\WorkspaceExport;
use Carbon\CarbonImmutable;
use Fapost\Foundation\Tenancy\Contracts\TenantAccessModeInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeTenantAccessMode;

/**
 * The export page and its endpoints: only an administrator of the workspace may use them (the platform support user
 * and every other staff member are refused, a guest is sent to sign in), asking and deleting the file work in a stopped
 * workspace while other writes are refused, and the archive is streamed through the protected route, never by a link.
 */
final class DataExportConsoleTest extends DataExportTestCase
{
    public function test_a_guest_is_sent_to_sign_in_everywhere(): void
    {
        $this->get($this->url())->assertRedirect();
        $this->getJson($this->url('/status'))->assertUnauthorized();
        $this->post($this->url())->assertRedirect();
        $this->get($this->url('/' . $this->exportRecord()->getKey() . '/download'))->assertRedirect();
    }

    public function test_only_an_admin_of_the_workspace_may_use_it(): void
    {
        $export = $this->exportRecord();

        $editor = User::factory()->create();
        $editor->assignRole(RoleEnum::ContentManager->value);

        foreach ([$editor] as $user) {
            $this->actingAs($user)->get($this->url())->assertForbidden();
            $this->actingAs($user)->getJson($this->url('/status'))->assertForbidden();
            $this->actingAs($user)->post($this->url())->assertForbidden();
            $this->actingAs($user)->get($this->url("/{$export->getKey()}/download"))->assertForbidden();
            $this->actingAs($user)->delete($this->url("/{$export->getKey()}"))->assertForbidden();
        }

        $this->assertSame(1, WorkspaceExport::query()->count());
    }

    public function test_the_platform_support_user_is_refused_though_it_holds_the_admin_role(): void
    {
        config(['tenancy.support_access.enabled' => true]);
        $session = [SupportAccessSession::KEY => [
            'entry_id'       => 'entry-1',
            'operator_name'  => 'Olga',
            'operator_email' => 'olga@example.com',
            'expires_at'     => now()->addHour()->toIso8601String(),
        ]];
        $support = $this->app->make(PlatformSupportUserService::class)->ensure();
        $export  = $this->exportRecord();

        $this->assertTrue($support->isAdmin());

        $this->actingAs($support)->withSession($session)->get($this->url())->assertForbidden();
        $this->actingAs($support)->withSession($session)->getJson($this->url('/status'))->assertForbidden();
        $this->actingAs($support)->withSession($session)->post($this->url())->assertForbidden();
        $this->actingAs($support)->withSession($session)->get($this->url("/{$export->getKey()}/download"))->assertForbidden();
        $this->actingAs($support)->withSession($session)->delete($this->url("/{$export->getKey()}"))->assertForbidden();
    }

    public function test_an_admin_sees_the_empty_page_then_asks_and_sees_it_building(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)->get($this->url())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Console/DataExport/Index')
            ->where('current', null)
            ->where('ttlDays', 7)
            ->where('urls.request', '/admin/data-export')
            ->where('urls.status', '/admin/data-export/status')
            ->etc());

        $this->actingAs($admin)->post($this->url())->assertRedirect('/admin/data-export');

        Queue::assertPushed(BuildWorkspaceExportJob::class, 1);

        $this->actingAs($admin)->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page
            ->where('current.status', 'queued')
            ->where('current.requestedBy', $admin->email)
            ->where('current.downloadUrl', null)
            ->where('current.deleteUrl', null)
            ->etc());

        $this->actingAs($admin)->getJson($this->url('/status'))->assertOk()->assertJsonPath('export.status', 'queued');

        // Two clicks leave one export and one job.
        $this->actingAs($admin)->post($this->url())->assertRedirect();
        $this->assertSame(1, WorkspaceExport::query()->count());
        Queue::assertPushed(BuildWorkspaceExportJob::class, 1);
    }

    public function test_the_navigation_lists_the_page_for_admins_only(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole(RoleEnum::ContentManager->value);

        $this->actingAs($this->admin())->get($this->panelUrl('/admin'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('navigation.groups', fn ($groups): bool => str_contains(json_encode($groups, JSON_THROW_ON_ERROR), 'console.admin.data-export.index'))
            ->etc());

        $this->actingAs($editor)->get($this->panelUrl('/admin'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('navigation', fn ($navigation): bool => ! str_contains(json_encode($navigation, JSON_THROW_ON_ERROR), 'data-export'))
            ->etc());
    }

    public function test_a_ready_export_is_streamed_as_an_attachment_and_audited(): void
    {
        $export = $this->readyExport('ZIPBYTES');

        $response = $this->actingAs($this->admin())->get($this->url("/{$export->getKey()}/download"));

        $response->assertOk();
        $this->assertSame('ZIPBYTES', $response->streamedContent());
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertMatchesRegularExpression('/-export-\d{4}-\d{2}-\d{2}\.zip/', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertContains('data_export.downloaded', ActivityEntry::query()->pluck('description')->all());
    }

    public function test_a_file_that_is_not_ready_expired_malformed_or_unknown_is_not_found(): void
    {
        $admin = $this->admin();

        $queued = $this->exportRecord();
        $this->actingAs($admin)->get($this->url("/{$queued->getKey()}/download"))->assertNotFound();
        $queued->delete();

        $expired = $this->readyExport('x', CarbonImmutable::now()->subMinute());
        $this->actingAs($admin)->get($this->url("/{$expired->getKey()}/download"))->assertNotFound();

        $this->actingAs($admin)->get($this->url('/not-a-uuid/download'))->assertNotFound();
        $this->actingAs($admin)->get($this->url('/00000000-0000-0000-0000-0000000000aa/download'))->assertNotFound();
        $this->actingAs($admin)->delete($this->url('/not-a-uuid'))->assertNotFound();
    }

    public function test_deleting_the_file_removes_it_and_the_record_and_a_new_export_may_follow(): void
    {
        Queue::fake();
        $admin  = $this->admin();
        $export = $this->readyExport('x');

        $this->actingAs($admin)->delete($this->url("/{$export->getKey()}"))->assertRedirect('/admin/data-export');

        $this->assertNull(WorkspaceExport::query()->find($export->getKey()));
        $this->assertFalse($this->installationHas('tenants/' . self::TENANT_ID . "/exports/{$export->getKey()}.zip"));
        $this->assertContains('data_export.deleted', ActivityEntry::query()->pluck('description')->all());

        $this->actingAs($admin)->post($this->url())->assertRedirect();
        $this->assertSame(1, WorkspaceExport::query()->count());
    }

    public function test_a_build_in_progress_cannot_be_deleted(): void
    {
        $building = $this->exportRecord(ExportStatus::Building);

        $this->actingAs($this->admin())->delete($this->url("/{$building->getKey()}"))->assertRedirect();

        $this->assertNotNull(WorkspaceExport::query()->find($building->getKey()));
    }

    public function test_a_stopped_workspace_may_ask_and_delete_the_file_while_other_writes_stay_refused(): void
    {
        Queue::fake();
        $this->app->instance(TenantAccessModeInterface::class, FakeTenantAccessMode::stopped());
        $admin  = $this->admin();
        $export = $this->readyExport('x');

        $this->actingAs($admin)->get($this->url())->assertOk();
        $this->actingAs($admin)->get($this->url("/{$export->getKey()}/download"))->assertOk();
        $this->actingAs($admin)->delete($this->url("/{$export->getKey()}"))->assertRedirect();
        $this->actingAs($admin)->post($this->url())->assertRedirect();
        Queue::assertPushed(BuildWorkspaceExportJob::class, 1);

        // The same stop still refuses every other write.
        $this->actingAs($admin)->postJson('/media/folders', ['name' => 'Projects'])->assertStatus(423);
    }

    public function test_the_routes_are_throttled(): void
    {
        $routes = [
            'console.admin.data-export.status'   => 'throttle:60,1',
            'console.admin.data-export.store'    => 'throttle:6,60',
            'console.admin.data-export.download' => 'throttle:30,1',
            'console.admin.data-export.destroy'  => 'throttle:30,1',
        ];

        foreach ($routes as $name => $throttle) {
            $this->assertContains($throttle, app('router')->getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
    }

    public function test_the_texts_exist_in_every_language_alike(): void
    {
        $keys = static fn (string $locale, string $path): array => array_keys(Arr::dot((array) Arr::get(require lang_path("{$locale}/console.php"), $path)));

        foreach (['data_export', 'tenant_settings.delete', 'workspace_deletion'] as $path) {
            foreach (['ru', 'uk'] as $locale) {
                $this->assertEqualsCanonicalizing($keys('en', $path), $keys($locale, $path), "console.{$path} in {$locale}");
            }
        }

        foreach (['en', 'ru', 'uk'] as $locale) {
            $actions = (array) (require lang_path("{$locale}/audit.php"))['actions']['data_export'];

            $this->assertSame(['requested', 'downloaded', 'deleted'], array_keys($actions), $locale);
        }
    }

    private function readyExport(string $bytes, ?CarbonImmutable $expiresAt = null): WorkspaceExport
    {
        $export = $this->exportRecord(ExportStatus::Ready, attributes: ['expires_at' => $expiresAt ?? CarbonImmutable::now()->addDays(3), 'size_bytes' => mb_strlen($bytes), 'finished_at' => CarbonImmutable::now()]);
        $key    = 'tenants/' . self::TENANT_ID . '/exports/' . $export->getKey() . '.zip';

        $this->storeOnInstallationDisk($key, $bytes);
        $export->forceFill(['path' => $key])->save();

        return $export;
    }

    private function url(string $suffix = ''): string
    {
        return $this->panelUrl('/admin/data-export' . $suffix);
    }
}
