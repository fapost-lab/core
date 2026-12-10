<?php

declare(strict_types=1);

namespace Tests\Feature\DataExport;

use App\Domains\Contact\Models\Contact;
use App\Domains\Contact\Models\ContactGroup;
use App\Domains\Contact\Models\ContactTag;
use App\Domains\Flow\Enums\FlowRunKind;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaBlob;
use App\Domains\Media\Models\MediaFile;
use App\Domains\Staff\Models\User;
use App\Domains\Staff\Services\PlatformSupportUserService;
use App\Infrastructure\DataExport\Exceptions\ExportTooLargeException;
use App\Infrastructure\DataExport\ExportArchiveBuilder;
use Carbon\CarbonImmutable;
use Fapost\Foundation\Media\Enums\MediaKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * What an archive holds: the entities as JSON lines, the contacts as a spreadsheet with formulas defused, the media
 * the installation stores copied and the rest listed, the platform support user absent, and the manifest that says
 * what was left out.
 */
final class ExportArchiveBuilderTest extends DataExportTestCase
{
    public function test_the_archive_holds_the_manifest_the_entities_and_the_contacts_sheet(): void
    {
        $contact = Contact::factory()->forTenant(self::TENANT_ID)->create(['external_id' => '555', 'attributes' => ['plan' => 'pro', 'tags' => ['a']]]);

        [$files, $built] = $this->build();

        $manifest = json_decode($files['manifest.json'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $manifest['format_version']);
        $this->assertSame(['id' => self::TENANT_ID, 'slug' => $this->tenant()->getSlug()], $manifest['tenant']);
        $this->assertSame(['solution tables'], $manifest['not_included']);
        $this->assertStringContainsString('not a point-in-time snapshot', mb_strtolower($manifest['note']));
        $this->assertStringEndsWith('Z', $manifest['started_at']);
        $this->assertStringEndsWith('Z', $manifest['finished_at']);

        $excluded = array_column($manifest['excluded'], 'reason', 'entity');

        foreach (['limit_refusals', 'credentials', 'api_tokens', 'media_files (in the trash)'] as $entity) {
            $this->assertArrayHasKey($entity, $excluded);
            $this->assertNotSame('', $excluded[$entity]);
        }

        $rows = $this->jsonl($files, 'contacts');

        $this->assertCount(1, $rows);
        $this->assertSame($contact->getKey(), $rows[0]['id']);
        $this->assertSame(['plan' => 'pro', 'tags' => ['a']], $rows[0]['attributes'], 'JSON columns leave as objects, not strings.');
        $this->assertArrayNotHasKey('tenant_id', $rows[0]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $rows[0]['created_at']);
        $this->assertSame(1, $built->counts['entities']['contacts']);
        $this->assertContains('data/contacts.csv', array_keys($files));
    }

    public function test_the_platform_support_user_and_its_roles_are_not_exported(): void
    {
        $admin   = $this->admin();
        $support = $this->app->make(PlatformSupportUserService::class)->ensure();

        [$files] = $this->build();

        $users = array_column($this->jsonl($files, 'users'), 'id');

        $this->assertContains($admin->getKey(), $users);
        $this->assertNotContains($support->getKey(), $users);
        $this->assertSame([], array_values(array_filter(
            $this->jsonl($files, 'model_has_roles'),
            static fn (array $row): bool => $row['model_id'] === $support->getKey(),
        )));
        $this->assertNotEmpty(array_filter($this->jsonl($files, 'model_has_roles'), static fn (array $row): bool => $row['model_id'] === $admin->getKey()));
        $this->assertArrayNotHasKey('password', $this->jsonl($files, 'users')[0]);
        $this->assertStringNotContainsString($support->email, implode('', $files));
    }

    public function test_contacts_csv_joins_groups_and_tags_and_defuses_formulas(): void
    {
        $contact = Contact::factory()->forTenant(self::TENANT_ID)->create(['external_id' => '=HYPERLINK("http://evil")', 'meta' => ['name' => '+cmd']]);
        $plain   = Contact::factory()->forTenant(self::TENANT_ID)->create(['external_id' => '777']);
        $beta    = ContactGroup::query()->create(['tenant_id' => self::TENANT_ID, 'name' => 'Beta']);
        $alpha   = ContactGroup::query()->create(['tenant_id' => self::TENANT_ID, 'name' => 'Alpha']);

        DB::table('contact_group_members')->insert([
            ['contact_group_id' => $beta->getKey(), 'contact_id' => $contact->getKey()],
            ['contact_group_id' => $alpha->getKey(), 'contact_id' => $contact->getKey()],
        ]);
        ContactTag::query()->create(['contact_id' => $contact->getKey(), 'tag' => 'vip', 'tagged_at' => now()]);
        ContactTag::query()->create(['contact_id' => $contact->getKey(), 'tag' => '@lead', 'tagged_at' => now()]);

        [$files] = $this->build();

        $csv = $files['data/contacts.csv'];
        $this->assertStringStartsWith("\u{FEFF}id,platform,external_id", $csv);

        $rows = array_map('str_getcsv', array_filter(explode("\n", mb_substr($csv, 1)), static fn (string $line): bool => '' !== $line));
        $byId = [];

        foreach (array_slice($rows, 1) as $row) {
            $byId[$row[0]] = $row;
        }

        $this->assertCount(2, $byId);
        // A cell a spreadsheet would read as a formula gets a leading quote.
        $this->assertSame("'=HYPERLINK(\"http://evil\")", $byId[$contact->getKey()][2]);
        $this->assertSame('Alpha;Beta', $byId[$contact->getKey()][5]);
        $this->assertSame("'@lead;vip", $byId[$contact->getKey()][6]);
        $this->assertSame('777', $byId[$plain->getKey()][2]);
        $this->assertSame('', $byId[$plain->getKey()][5]);
    }

    public function test_media_of_the_installation_is_copied_stored_uncompressed_and_the_rest_is_listed(): void
    {
        $copied = $this->mediaFile('local', 'tenants/' . self::TENANT_ID . '/image/2026-12/aa/one.png', 'Plan A.png', 'PNG-BYTES');
        $this->storeOnInstallationDisk('tenants/' . self::TENANT_ID . '/image/2026-12/aa/one.png', 'PNG-BYTES');
        $client  = $this->mediaFile('tenant', 'client-bucket/key/two.pdf', 'Contract.pdf', 'x');
        $missing = $this->mediaFile('local', 'tenants/' . self::TENANT_ID . '/document/2026-12/bb/gone.pdf', 'Gone.pdf', 'x');
        $trashed = $this->mediaFile('local', 'tenants/' . self::TENANT_ID . '/image/2026-12/cc/trash.png', 'Trash.png', 'x');
        $trashed->delete();
        $this->storeOnInstallationDisk('tenants/' . self::TENANT_ID . '/image/2026-12/cc/trash.png', 'TRASH-BYTES');

        [$files, $built] = $this->build();

        $manifest = json_decode($files['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
        $name     = 'media/' . $copied->getKey() . '-Plan_A.png';

        $this->assertSame('PNG-BYTES', $files[$name]);
        $this->assertSame([$name], array_column($manifest['media']['copied'], 'path'));
        $this->assertSame([$client->getKey()], array_column($manifest['media']['in_own_storage'], 'file_id'));
        $this->assertSame('client-bucket/key/two.pdf', $manifest['media']['in_own_storage'][0]['storage_path']);
        $this->assertSame([$missing->getKey()], array_column($manifest['media']['missing'], 'file_id'), 'A file that is gone is listed, not an error.');
        $this->assertSame(['copied' => 1, 'in_own_storage' => 1, 'missing' => 1], $built->counts['media']);
        $this->assertStringNotContainsString('TRASH-BYTES', implode('', $files));
        $this->assertNotContains($trashed->getKey(), array_column($this->jsonl($files, 'media_files'), 'id'));
        $this->assertNotContains('x', array_column($this->jsonl($files, 'media_blobs'), 'storage_path'));
        $this->assertArrayNotHasKey('storage_path', $this->jsonl($files, 'media_blobs')[0]);

        $zip = new ZipArchive();
        $zip->open($built->zipPath);
        $this->assertSame(ZipArchive::CM_STORE, $zip->statName($name)['comp_method'], 'Media are stored without compression.');
        $zip->close();
    }

    public function test_a_file_deleted_while_the_export_runs_does_not_break_the_archive(): void
    {
        // The row says it is stored locally, the object is gone: exactly the race of a cleanup during the build.
        $file = $this->mediaFile('local', 'tenants/' . self::TENANT_ID . '/image/2026-12/dd/late.png', 'Late.png', 'x');

        [$files] = $this->build();

        $manifest = json_decode($files['manifest.json'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([$file->getKey()], array_column($manifest['media']['missing'], 'file_id'));
    }

    public function test_messages_and_logs_are_read_through_the_domain_ports(): void
    {
        $contact = Contact::factory()->forTenant(self::TENANT_ID)->create();
        $thread  = (string) Str::uuid();
        $session = FlowSession::query()->create([
            'tenant_id'          => self::TENANT_ID,
            'contact_id'         => $contact->getKey(),
            'flow_definition_id' => FlowDefinition::query()->create([
                'tenant_id' => self::TENANT_ID, 'flow_id' => (string) Str::uuid(), 'version' => 1, 'name' => 'F',
                'nodes'     => [], 'edges' => [], 'is_active' => true,
            ])->getKey(),
            'flow_version' => 1,
            'status'       => FlowSessionStatus::Active,
            'run_kind'     => FlowRunKind::Conversation,
            'state'        => [],
        ]);

        foreach (range(1, 3) as $i) {
            DB::table('conversation_messages')->insert([
                'id'              => (string) Str::ulid()->toRfc4122(),
                'tenant_id'       => self::TENANT_ID,
                'conversation_id' => $thread,
                'contact_id'      => $contact->getKey(),
                'assistant_id'    => (string) Str::uuid(),
                'channel_id'      => (string) Str::uuid(),
                'direction'       => 'inbound',
                'sender_type'     => 'contact',
                'content_type'    => 'text',
                'text'            => "hello {$i}",
                'payload'         => json_encode(['n' => $i]),
                'status'          => 'received',
                'origin'          => 'contact',
                'idempotency_key' => "secret-key-{$i}",
                'created_at'      => CarbonImmutable::now()->toDateTimeString(),
            ]);
            DB::table('flow_logs')->insert([
                'id'           => (string) Str::ulid()->toRfc4122(),
                'session_id'   => $session->getKey(),
                'node_id'      => 'n' . $i,
                'node_type'    => 'send_message',
                'node_version' => 1,
                'status'       => 'executed',
                'resolved'     => json_encode(['k' => $i]),
                'created_at'   => CarbonImmutable::now()->toDateTimeString(),
            ]);
        }

        config(['data_export.chunk' => 2]);

        [$files, $built] = $this->build();

        $messages = $this->jsonl($files, 'conversation_messages');

        $this->assertSame(['hello 1', 'hello 2', 'hello 3'], array_column($messages, 'text'), 'Keyset batches of two read all three, in id order.');
        $this->assertSame(['n' => 1], $messages[0]['payload']);
        $this->assertArrayNotHasKey('idempotency_key', $messages[0]);
        $this->assertCount(3, $this->jsonl($files, 'flow_logs'));
        $this->assertSame(['k' => 2], $this->jsonl($files, 'flow_logs')[1]['resolved']);
        $this->assertSame(3, $built->counts['entities']['conversation_messages']);
    }

    public function test_a_workspace_over_the_ceiling_is_refused_before_anything_is_copied(): void
    {
        $this->mediaFile('local', 'tenants/' . self::TENANT_ID . '/image/2026-12/ee/big.png', 'Big.png', 'x', 4096);
        $this->storeOnInstallationDisk('tenants/' . self::TENANT_ID . '/image/2026-12/ee/big.png', str_repeat('a', 4096));
        config(['data_export.max_bytes' => 1024]);

        $this->expectException(ExportTooLargeException::class);

        $this->app->make(ExportArchiveBuilder::class)->build($this->tenant(), (string) Str::uuid(), CarbonImmutable::now());
    }

    public function test_the_running_total_is_held_to_the_ceiling_too(): void
    {
        foreach (range(1, 20) as $i) {
            Contact::factory()->forTenant(self::TENANT_ID)->create(['external_id' => (string) $i, 'attributes' => ['note' => str_repeat('x', 200)]]);
        }

        config(['data_export.max_bytes' => 2000]);

        $this->expectException(ExportTooLargeException::class);

        $this->app->make(ExportArchiveBuilder::class)->build($this->tenant(), (string) Str::uuid(), CarbonImmutable::now());
    }

    public function test_the_ceiling_counts_bytes_not_characters(): void
    {
        foreach (range(1, 20) as $i) {
            Contact::factory()->forTenant(self::TENANT_ID)->create(['external_id' => (string) $i, 'attributes' => ['note' => str_repeat('Привіт, світ! ', 40)]]);
        }

        // Everything the builder counts: the data files, less the CSV's byte-order mark, which it writes uncounted.
        $built = $this->app->make(ExportArchiveBuilder::class)->build($this->tenant(), (string) Str::uuid(), CarbonImmutable::now());
        $files = json_decode($this->unzip($built->zipPath)['manifest.json'], true, 512, JSON_THROW_ON_ERROR)['files'];
        $bytes = array_sum(array_column($files, 'bytes')) - 3;

        config(['data_export.max_bytes' => $bytes]);
        $this->app->make(ExportArchiveBuilder::class)->build($this->tenant(), (string) Str::uuid(), CarbonImmutable::now());

        config(['data_export.max_bytes' => $bytes - 1]);
        $this->expectException(ExportTooLargeException::class);

        $this->app->make(ExportArchiveBuilder::class)->build($this->tenant(), (string) Str::uuid(), CarbonImmutable::now());
    }

    public function test_a_path_in_a_media_name_cannot_escape_the_archive(): void
    {
        $this->assertSame('passwd', ExportArchiveBuilder::safeName('../../etc/passwd'));
        $this->assertSame('passwd', ExportArchiveBuilder::safeName('..\\..\\passwd'));
        $this->assertSame('file', ExportArchiveBuilder::safeName('...'));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]+$/', ExportArchiveBuilder::safeName('Отчёт 2026.pdf'));
    }

    /**
     * @return array{0: array<string, string>, 1: \App\Infrastructure\DataExport\BuiltArchive}
     */
    private function build(): array
    {
        $built = $this->app->make(ExportArchiveBuilder::class)->build($this->tenant(), (string) Str::uuid(), CarbonImmutable::now());

        return [$this->unzip($built->zipPath), $built];
    }

    private function mediaFile(string $disk, string $path, string $name, string $content, int $size = 10): MediaFile
    {
        $blob = MediaBlob::query()->create([
            'tenant_id'    => self::TENANT_ID,
            'content_hash' => hash('sha256', $path . $content),
            'storage_path' => $path,
            'storage_disk' => $disk,
            'size'         => $size,
            'mime_type'    => 'application/octet-stream',
        ]);

        return MediaFile::query()->create([
            'tenant_id' => self::TENANT_ID,
            'blob_id'   => $blob->getKey(),
            'name'      => $name,
            'kind'      => MediaKind::Document,
            'metadata'  => [],
            'source'    => MediaSource::Upload,
        ]);
    }
}
