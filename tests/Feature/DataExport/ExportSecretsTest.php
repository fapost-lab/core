<?php

declare(strict_types=1);

namespace Tests\Feature\DataExport;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Enums\FlowRunKind;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Staff\Models\User;
use App\Infrastructure\DataExport\ExportArchiveBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one promise of an export that cannot be taken back: no secret leaves. A unique marker is written into every
 * column and table that holds a secret, the archive is built and unpacked, and the markers are looked for in the bytes
 * of every file in it — the data files, the manifest and the contacts sheet alike.
 */
final class ExportSecretsTest extends DataExportTestCase
{
    /** @var array<string, string> where each marker was written */
    private array $markers = [];

    public function test_no_secret_appears_in_any_file_of_the_archive(): void
    {
        $this->seedSecrets();

        $this->assertGreaterThan(20, count($this->markers), 'The test seeds a marker for every secret column.');

        $built = $this->app->make(ExportArchiveBuilder::class)->build($this->tenant(), (string) Str::uuid(), CarbonImmutable::now());
        $files = $this->unzip($built->zipPath);

        foreach ($files as $name => $bytes) {
            foreach ($this->markers as $marker => $where) {
                $this->assertStringNotContainsString($marker, $bytes, "The secret of {$where} appears in {$name}.");
            }
        }

        // The control: what is not secret about the same rows does leave, so the test would notice a missing export.
        $channels = $this->jsonl($files, 'channels');

        $this->assertSame('telegram', $channels[0]['type']);
        $this->assertSame(['id', 'assistant_id', 'type', 'is_active', 'webhook_status', 'webhook_status_at', 'created_at', 'updated_at'], array_keys($channels[0]));
        $this->assertSame(['id', 'flow_id', 'trigger_id', 'secret_rotated_at', 'created_at', 'updated_at'], array_keys($this->jsonl($files, 'flow_webhook_endpoints')[0]));
        $this->assertNotContains('password', array_keys($this->jsonl($files, 'users')[0]));

        foreach (['credentials', 'credential_oauth_grants', 'api_tokens', 'sessions', 'password_reset_tokens', 'user_activation_tokens', 'support_access_entries'] as $table) {
            $this->assertArrayNotHasKey("data/{$table}.jsonl", $files);
        }
    }

    private function seedSecrets(): void
    {
        $assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
        $contact   = Contact::factory()->forTenant(self::TENANT_ID)->create();
        $now       = CarbonImmutable::now()->toDateTimeString();

        DB::table('channels')->insert([
            'id'                  => (string) Str::uuid(),
            'assistant_id'        => $assistant->getKey(),
            'tenant_id'           => self::TENANT_ID,
            'type'                => 'telegram',
            'token'               => $this->marker('channels.token'),
            'secret_token'        => $this->marker('channels.secret_token'),
            'webhook_public_hash' => $this->marker('channels.webhook_public_hash'),
            'config'              => json_encode(['bot_name' => $this->marker('channels.config'), 'api_key' => $this->marker('channels.config.api_key')]),
            'is_active'           => true,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);

        $definition = FlowDefinition::query()->create([
            'tenant_id' => self::TENANT_ID, 'flow_id' => (string) Str::uuid(), 'version' => 1, 'name' => 'F',
            'nodes'     => [], 'edges' => [], 'is_active' => true,
        ]);
        $session = FlowSession::query()->create([
            'tenant_id'          => self::TENANT_ID, 'contact_id' => $contact->getKey(), 'assistant_id' => $assistant->getKey(),
            'flow_definition_id' => $definition->getKey(), 'flow_version' => 1, 'status' => FlowSessionStatus::Active,
            'run_kind'           => FlowRunKind::Conversation, 'state' => [],
        ]);
        $triggerId = (string) Str::uuid();

        DB::table('flow_triggers')->insert([
            'id'         => $triggerId, 'tenant_id' => self::TENANT_ID, 'assistant_id' => $assistant->getKey(),
            'flow_id'    => $definition->flow_id, 'type' => 'webhook', 'is_active' => true, 'priority' => 0, 'config' => '{}',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('flow_webhook_endpoints')->insert([
            'id'         => (string) Str::uuid(), 'tenant_id' => self::TENANT_ID, 'flow_id' => $definition->flow_id, 'trigger_id' => $triggerId,
            'token'      => $this->marker('flow_webhook_endpoints.token'), 'secret' => $this->marker('flow_webhook_endpoints.secret'),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('flow_questions')->insert([
            'id'           => (string) Str::uuid(), 'tenant_id' => self::TENANT_ID, 'token' => $this->marker('flow_questions.token'),
            'session_id'   => $session->getKey(), 'node_id' => 'ask', 'execution_key' => 'k', 'contact_id' => $contact->getKey(),
            'assistant_id' => $assistant->getKey(), 'buttons' => '[]', 'status' => 'pending', 'expires_at' => $now,
            'created_at'   => $now, 'updated_at' => $now,
        ]);

        $user = User::factory()->create();
        DB::table('users')->where('id', $user->getKey())->update([
            'password'       => $this->marker('users.password'),
            'remember_token' => $this->marker('users.remember_token'),
        ]);
        DB::table('user_activation_tokens')->insert([
            'id'         => (string) Str::uuid(), 'user_id' => $user->getKey(), 'token' => $this->marker('user_activation_tokens.token'),
            'expires_at' => $now, 'created_at' => $now,
        ]);
        DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => $this->marker('password_reset_tokens.token'), 'created_at' => $now]);
        DB::table('sessions')->insert([
            'id'      => (string) Str::uuid(), 'user_id' => $user->getKey(), 'ip_address' => '10.0.0.1', 'user_agent' => 'x',
            'payload' => $this->marker('sessions.payload'), 'last_activity' => time(),
        ]);
        DB::table('api_tokens')->insert([
            'id'        => (string) Str::uuid(), 'name' => 'ci', 'token_hash' => $this->marker('api_tokens.token_hash'), 'last_four' => 'abcd',
            'abilities' => '[]', 'created_by' => $user->getKey(), 'expires_at' => $now, 'created_at' => $now,
        ]);

        $credential = (string) Str::uuid();

        DB::table('credentials')->insert([
            'id'       => $credential, 'tenant_id' => self::TENANT_ID, 'name' => $this->marker('credentials.name'), 'type' => 'bearer',
            'settings' => json_encode(['header' => $this->marker('credentials.settings')]), 'allowed_hosts' => json_encode([$this->marker('credentials.allowed_hosts')]),
            'secret'   => $this->marker('credentials.secret'), 'secret_changed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('credential_oauth_grants')->insert([
            'credential_id' => $credential, 'tenant_id' => self::TENANT_ID, 'status' => 'connected',
            'access_token'  => $this->marker('credential_oauth_grants.access_token'), 'refresh_token' => $this->marker('credential_oauth_grants.refresh_token'),
            'granted_scope' => $this->marker('credential_oauth_grants.granted_scope'), 'connected_at' => $now, 'refreshed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('support_access_entries')->insert([
            'id'            => (string) Str::uuid(), 'operator_ref' => $this->marker('support_access_entries.operator_ref'),
            'operator_name' => $this->marker('support_access_entries.operator_name'), 'operator_email' => $this->marker('support_access_entries.operator_email'),
            'ip'            => '203.0.113.7', 'entered_at' => $now,
        ]);
    }

    private function marker(string $where): string
    {
        $marker = 'SECRETMARK' . mb_strtoupper(bin2hex(random_bytes(6)));

        $this->markers[$marker] = $where;

        return $marker;
    }
}
