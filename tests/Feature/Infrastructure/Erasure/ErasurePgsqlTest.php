<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Conversation\Store\Postgres\ConversationPartitionManager;
use App\Domains\Conversation\Store\Postgres\PostgresConversationEraser;
use App\Domains\Flow\Retention\AssistantFlowEraser;
use App\Domains\Flow\Retention\FlowSessionEraser;
use App\Domains\Flow\Retention\OrphanedFlowFinder;
use App\Domains\Flow\Retention\OrphanedSessionFinder;
use App\Domains\Grouping\Retention\ContentGroupEraser;
use App\Domains\Media\Contracts\MediaServiceInterface;
use App\Infrastructure\Erasure\DataErasure;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\ErasureRunner;
use App\Infrastructure\Erasure\ErasureTuning;
use App\Infrastructure\Erasure\OrphanCollector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Tests\TestCase;

/**
 * The erasure's PostgreSQL statements against a real PostgreSQL: the default test run uses sqlite, so this skips there.
 * A throwaway schema holds the tables the erasure touches, with `conversation_messages` and `flow_logs` partitioned by
 * month the way a tenant schema's are. Messages of a contact and of an assistant's threads are spread over three
 * partitions beside a neighbour's; the erasure must delete exactly the owner's rows in batches (row-value keys,
 * `SET LOCAL lock_timeout`, `FOR UPDATE`), delete the thread notifications by their `jsonb` field and the contactless
 * runs by the JSON path of their trigger payload, take the `flow_logs` of the sessions by partition, delete the
 * assistant's flow groups, leave every partition in place and leave the neighbour untouched. An assistant's erasure
 * also erases its flows: draft, triggers (with their run state), webhook address and the versions no session holds,
 * with their persistent buttons, call-graph edges, template usages and media references; a version a surviving
 * session runs stays.
 */
#[Group('pgsql')]
final class ErasurePgsqlTest extends TestCase
{
    private const string SCHEMA = 'er_test';

    private const string TENANT = '00000000-0000-0000-0000-000000000001';

    private const array MONTHS = ['2026_01' => '2026-01-15 10:00:00+00', '2026_02' => '2026-02-15 10:00:00+00', '2026_03' => '2026-03-15 10:00:00+00'];

    private string $originalSearchPath = '';

    protected function setUp(): void
    {
        parent::setUp();

        if ('pgsql' !== DB::connection()->getDriverName()) {
            $this->markTestSkipped('Requires a PostgreSQL connection.');
        }

        $this->originalSearchPath = (string) DB::selectOne('SHOW search_path')->search_path;

        DB::statement('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE');
        DB::statement('CREATE SCHEMA ' . self::SCHEMA);
        DB::statement('SET search_path TO ' . self::SCHEMA);

        $this->createTables();
    }

    protected function tearDown(): void
    {
        Mockery::close();

        if ('pgsql' === DB::connection()->getDriverName()) {
            DB::statement("SET search_path TO {$this->originalSearchPath}");
            DB::statement('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE');
        }

        parent::tearDown();
    }

    public function test_a_contact_s_messages_notifications_and_contactless_runs_are_erased_and_the_neighbour_s_stay(): void
    {
        $contact   = $this->uuid(1);
        $neighbour = $this->uuid(2);
        $threadA   = $this->uuid(11);
        $threadB   = $this->uuid(12);
        $kept      = $this->uuid(13);

        foreach (array_values(self::MONTHS) as $at) {
            $this->message($threadA, $contact, $at);
            $this->message($threadB, $contact, $at);
            $this->message($kept, $neighbour, $at);
        }

        $this->notification($threadA);
        $this->notification($kept);

        $run      = $this->flowSession(21, null, ['flow' => ['event' => ['contact_id' => $contact]]]);
        $child    = $this->flowSession(22, null, null, $run);
        $stranger = $this->flowSession(23, null, ['flow' => ['event' => ['contact_id' => $neighbour]]]);
        $this->history($run);
        $this->history($stranger);
        $this->flowLog($run, '2026-01-20 10:00:00+00');
        $this->flowLog($child, '2026-02-20 10:00:00+00');
        $this->flowLog($stranger, '2026-03-20 10:00:00+00');

        $erasure = $this->erasure('contact', $contact);
        $this->target($erasure, 'conversation', $threadA);

        $partitions = $this->messagePartitions();
        $flowLogs   = $this->flowLogPartitions();

        $this->runToDone($erasure);

        $this->assertSame(0, DB::table('conversation_messages')->where('contact_id', $contact)->count());
        $this->assertSame(3, DB::table('conversation_messages')->where('contact_id', $neighbour)->count());
        $this->assertSame(1, DB::table('notifications')->count(), 'Only the erased thread\'s notification goes.');
        $this->assertSame([$stranger], DB::table('flow_sessions')->whereNull('contact_id')->pluck('id')->all());
        $this->assertSame(0, DB::table('flow_session_history')->where('session_id', $run)->count());
        $this->assertSame(1, DB::table('flow_session_history')->where('session_id', $stranger)->count());
        $this->assertSame([$stranger], DB::table('flow_logs')->pluck('session_id')->all());
        $this->assertSame($partitions, $this->messagePartitions(), 'Deleting rows never drops a partition.');
        $this->assertSame($flowLogs, $this->flowLogPartitions());
        $this->assertSame(6, $erasure->fresh()->counts['messages']);
    }

    public function test_an_assistant_s_thread_messages_and_sessions_are_erased_and_the_neighbour_s_stay(): void
    {
        $contact = $this->uuid(1);
        $mine    = $this->uuid(11);
        $theirs  = $this->uuid(12);

        foreach (array_values(self::MONTHS) as $at) {
            $this->message($mine, $contact, $at);
            $this->message($mine, $contact, $at);
            $this->message($theirs, $contact, $at);
        }

        $flow      = $this->uuid(41);
        $unused    = $this->definition(43, $flow, 1);
        $held      = $this->definition(44, $flow, 2);
        $neighbour = $this->uuid(51);
        $kept      = $this->definition(53, $neighbour, 1);

        DB::table('flow_drafts')->insert([
            ['id' => $this->uuid(42), 'tenant_id' => self::TENANT, 'flow_id' => $flow, 'assistant_id' => $this->uuid(5)],
            ['id' => $this->uuid(52), 'tenant_id' => self::TENANT, 'flow_id' => $neighbour, 'assistant_id' => $this->uuid(6)],
        ]);
        $this->trigger(45, $this->uuid(5), $flow);
        $this->trigger(54, $this->uuid(6), $neighbour);
        DB::table('flow_trigger_states')->insert([
            ['id' => $this->uuid(46), 'trigger_id' => $this->uuid(45)],
            ['id' => $this->uuid(55), 'trigger_id' => $this->uuid(54)],
        ]);
        DB::table('flow_webhook_endpoints')->insert([
            ['id' => $this->uuid(47), 'tenant_id' => self::TENANT, 'flow_id' => $flow, 'trigger_id' => $this->uuid(45), 'token' => 'token-own'],
            ['id' => $this->uuid(56), 'tenant_id' => self::TENANT, 'flow_id' => $neighbour, 'trigger_id' => $this->uuid(54), 'token' => 'token-neighbour'],
        ]);
        DB::table('flow_callgraph_edges')->insert([
            ['caller_flow_id' => $flow, 'callee_flow_id' => $this->uuid(60), 'caller_definition_id' => $unused],
            ['caller_flow_id' => $neighbour, 'callee_flow_id' => $this->uuid(60), 'caller_definition_id' => $kept],
        ]);
        DB::table('flow_template_usages')->insert([
            ['host_flow_id' => $flow, 'host_definition_id' => $unused, 'template_flow_id' => $this->uuid(61)],
            ['host_flow_id' => $neighbour, 'host_definition_id' => $kept, 'template_flow_id' => $this->uuid(61)],
        ]);
        DB::table('persistent_inline_buttons')->insert([
            ['id' => $this->uuid(48), 'tenant_id' => self::TENANT, 'flow_definition_id' => $unused],
            ['id' => $this->uuid(57), 'tenant_id' => self::TENANT, 'flow_definition_id' => $kept],
        ]);
        DB::table('media_file_references')->insert([
            ['id' => $this->uuid(49), 'media_file_id' => $this->uuid(62), 'reference_type' => 'flow_definition', 'reference_id' => $unused],
            ['id' => $this->uuid(58), 'media_file_id' => $this->uuid(62), 'reference_type' => 'flow_definition', 'reference_id' => $kept],
        ]);

        // The erased assistant's session runs the version no one else holds: its erasure has to come before the flow's.
        $session     = $this->flowSession(21, $contact, null, null, $unused);
        $contactless = $this->flowSession(22, null, null);
        $other       = $this->flowSession(23, $contact, null, null, $held);

        foreach ([$session, $contactless, $other] as $id) {
            $this->history($id);
        }

        $this->flowLog($session, '2026-01-20 10:00:00+00');
        $this->flowLog($session, '2026-02-20 10:00:00+00');
        $this->flowLog($contactless, '2026-03-20 10:00:00+00');
        $this->flowLog($other, '2026-01-21 10:00:00+00');

        DB::table('content_groups')->insert([
            ['id' => $this->uuid(31), 'tenant_id' => self::TENANT, 'assistant_id' => $this->uuid(5)],
            ['id' => $this->uuid(32), 'tenant_id' => self::TENANT, 'assistant_id' => $this->uuid(6)],
        ]);

        $erasure = $this->erasure('assistant', $this->uuid(5));
        $this->target($erasure, 'conversation', $mine);
        $this->target($erasure, 'session', $session);
        $this->target($erasure, 'session', $contactless);
        $this->target($erasure, 'flow', $flow);

        $partitions = $this->messagePartitions();
        $flowLogs   = $this->flowLogPartitions();

        $this->runToDone($erasure);

        $this->assertSame(0, DB::table('conversation_messages')->where('conversation_id', $mine)->count());
        $this->assertSame(3, DB::table('conversation_messages')->where('conversation_id', $theirs)->count());
        $this->assertSame([$other], DB::table('flow_sessions')->pluck('id')->all());
        $this->assertSame(1, DB::table('flow_session_history')->count());
        $this->assertSame([$other], DB::table('flow_logs')->pluck('session_id')->all());
        $this->assertSame($partitions, $this->messagePartitions());
        $this->assertSame($flowLogs, $this->flowLogPartitions());
        $this->assertSame(6, $erasure->fresh()->counts['messages']);
        $this->assertSame(2, $erasure->fresh()->counts['sessions']);
        $this->assertSame(1, $erasure->fresh()->counts['flows']);
        $this->assertSame(1, $erasure->fresh()->counts['flow_versions']);

        $this->assertSame([$this->uuid(52)], DB::table('flow_drafts')->pluck('id')->all(), 'The erased flow\'s draft goes, the neighbour\'s stays.');
        $this->assertSame([$this->uuid(54)], DB::table('flow_triggers')->pluck('id')->all());
        $this->assertSame([$this->uuid(55)], DB::table('flow_trigger_states')->pluck('id')->all());
        $this->assertSame([$this->uuid(56)], DB::table('flow_webhook_endpoints')->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$held, $kept], DB::table('flow_definitions')->pluck('id')->all(), 'The version no session holds goes; the one a surviving session runs stays.');
        $this->assertSame([$kept], DB::table('flow_callgraph_edges')->pluck('caller_definition_id')->all());
        $this->assertSame([$kept], DB::table('flow_template_usages')->pluck('host_definition_id')->all());
        $this->assertSame([$this->uuid(57)], DB::table('persistent_inline_buttons')->pluck('id')->all());
        $this->assertSame([$kept], DB::table('media_file_references')->pluck('reference_id')->all());
        $this->assertSame([$this->uuid(32)], DB::table('content_groups')->pluck('id')->all(), 'Only the erased assistant\'s flow group goes.');
    }

    private function runToDone(DataErasure $erasure): void
    {
        $conversations = new PostgresConversationEraser(app('db'), new ConversationPartitionManager(app('db')));

        $runner = new ErasureRunner(
            app('db'),
            $conversations,
            new FlowSessionEraser(app('db')),
            app(AssistantFlowEraser::class),
            app(ContentGroupEraser::class),
            Mockery::mock(MediaServiceInterface::class),
            new NullLogger(),
            new ErasureTuning(40.0, 90, 2, 1, 1, 1, 1, 0, 15, 10),
            new OrphanCollector(app('db'), $conversations, new OrphanedSessionFinder(app('db')), new OrphanedFlowFinder(app('db'))),
        );

        for ($segment = 0; $segment < 100; ++$segment) {
            if (! $runner->runSegment((string) $erasure->getKey())->continues) {
                break;
            }
        }

        $this->assertSame(ErasureStatus::Done, $erasure->fresh()->status);
    }

    private function erasure(string $type, string $ownerId): DataErasure
    {
        return DataErasure::query()->create([
            'tenant_id'    => self::TENANT,
            'owner_type'   => $type,
            'owner_id'     => $ownerId,
            'requested_at' => now(),
            'status'       => ErasureStatus::Pending,
        ]);
    }

    private function target(DataErasure $erasure, string $kind, string $id): void
    {
        DB::table('data_erasure_targets')->insert(['erasure_id' => $erasure->getKey(), 'kind' => $kind, 'target_id' => $id]);
    }

    private function message(string $conversationId, string $contactId, string $at): void
    {
        DB::table('conversation_messages')->insert([
            'id'              => (string) Str::uuid(),
            'tenant_id'       => self::TENANT,
            'conversation_id' => $conversationId,
            'contact_id'      => $contactId,
            'created_at'      => $at,
        ]);
    }

    private function notification(string $conversationId): void
    {
        DB::table('notifications')->insert([
            'id'   => (string) Str::uuid(),
            'data' => json_encode(['conversation_id' => $conversationId]),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function flowSession(int $n, ?string $contactId, ?array $payload, ?string $parent = null, ?string $definitionId = null): string
    {
        $id = $this->uuid($n);

        DB::table('flow_sessions')->insert([
            'id'                 => $id,
            'tenant_id'          => self::TENANT,
            'contact_id'         => $contactId,
            'run_kind'           => null === $contactId ? 'automation' : 'conversation',
            'parent_session_id'  => $parent,
            'flow_definition_id' => $definitionId,
            'trigger_payload'    => null === $payload ? null : json_encode($payload),
        ]);

        return $id;
    }

    private function definition(int $n, string $flowId, int $version): string
    {
        $id = $this->uuid($n);

        DB::table('flow_definitions')->insert(['id' => $id, 'tenant_id' => self::TENANT, 'flow_id' => $flowId, 'version' => $version]);

        return $id;
    }

    private function trigger(int $n, string $assistantId, string $flowId): void
    {
        DB::table('flow_triggers')->insert(['id' => $this->uuid($n), 'tenant_id' => self::TENANT, 'assistant_id' => $assistantId, 'flow_id' => $flowId]);
    }

    private function history(string $sessionId): void
    {
        DB::table('flow_session_history')->insert([
            'id'         => (string) Str::uuid(),
            'tenant_id'  => self::TENANT,
            'session_id' => $sessionId,
        ]);
    }

    private function flowLog(string $sessionId, string $at): void
    {
        DB::table('flow_logs')->insert([
            'id'         => (string) Str::uuid(),
            'session_id' => $sessionId,
            'created_at' => $at,
        ]);
    }

    private function uuid(int $n): string
    {
        return sprintf('00000000-0000-0000-0000-%012d', $n);
    }

    /**
     * @return list<string>
     */
    private function messagePartitions(): array
    {
        return (new ConversationPartitionManager(app('db')))->listMonthlyPartitions();
    }

    /**
     * @return list<string>
     */
    private function flowLogPartitions(): array
    {
        /** @var list<string> $names */
        $names = DB::table('pg_class as c')
            ->join('pg_inherits as i', 'i.inhrelid', '=', 'c.oid')
            ->join('pg_class as p', 'p.oid', '=', 'i.inhparent')
            ->join('pg_namespace as n', 'n.oid', '=', 'p.relnamespace')
            ->where('n.nspname', self::SCHEMA)
            ->where('p.relname', 'flow_logs')
            ->orderBy('c.relname')
            ->pluck('c.relname')
            ->all();

        return $names;
    }

    private function createTables(): void
    {
        DB::statement('CREATE TABLE conversation_messages (
            id uuid NOT NULL, tenant_id uuid NOT NULL, conversation_id uuid NOT NULL, contact_id uuid NOT NULL,
            media jsonb NULL, created_at timestamptz NOT NULL, PRIMARY KEY (id, created_at)
        ) PARTITION BY RANGE (created_at)');
        DB::statement('CREATE INDEX conversation_messages_thread_idx ON conversation_messages (conversation_id, created_at)');
        DB::statement('CREATE INDEX conversation_messages_contact_idx ON conversation_messages (tenant_id, contact_id, created_at)');

        DB::statement('CREATE TABLE flow_logs (
            id uuid NOT NULL, session_id uuid NOT NULL, created_at timestamptz NOT NULL, PRIMARY KEY (id, created_at)
        ) PARTITION BY RANGE (created_at)');

        $bounds = ['2026_01' => ['2026-01-01', '2026-02-01'], '2026_02' => ['2026-02-01', '2026-03-01'], '2026_03' => ['2026-03-01', '2026-04-01']];

        foreach ($bounds as $suffix => [$from, $to]) {
            DB::statement("CREATE TABLE conversation_messages_{$suffix} PARTITION OF conversation_messages FOR VALUES FROM ('{$from} 00:00:00+00') TO ('{$to} 00:00:00+00')");
            DB::statement("CREATE TABLE flow_logs_{$suffix} PARTITION OF flow_logs FOR VALUES FROM ('{$from} 00:00:00+00') TO ('{$to} 00:00:00+00')");
        }

        DB::statement('CREATE TABLE notifications (id uuid PRIMARY KEY, data text NOT NULL)');

        // The flows step's tables: the foreign keys that decide the order of the deletes are the real ones.
        DB::statement('CREATE TABLE flow_drafts (
            id uuid PRIMARY KEY, tenant_id uuid NOT NULL, flow_id uuid NOT NULL, assistant_id uuid NULL, content_group_id uuid NULL
        )');
        DB::statement('CREATE TABLE flow_definitions (
            id uuid PRIMARY KEY, tenant_id uuid NOT NULL, flow_id uuid NOT NULL, version integer NOT NULL, UNIQUE (flow_id, version)
        )');
        DB::statement('CREATE TABLE flow_triggers (
            id uuid PRIMARY KEY, tenant_id uuid NOT NULL, assistant_id uuid NULL, flow_id uuid NOT NULL
        )');
        DB::statement('CREATE TABLE flow_trigger_states (
            id uuid PRIMARY KEY, trigger_id uuid NOT NULL UNIQUE REFERENCES flow_triggers (id) ON DELETE CASCADE
        )');
        DB::statement('CREATE TABLE flow_webhook_endpoints (
            id uuid PRIMARY KEY, tenant_id uuid NOT NULL, flow_id uuid NOT NULL, trigger_id uuid NOT NULL UNIQUE, token varchar(64) NOT NULL UNIQUE
        )');
        DB::statement('CREATE TABLE persistent_inline_buttons (
            id uuid PRIMARY KEY, tenant_id uuid NOT NULL, flow_definition_id uuid NOT NULL
        )');
        DB::statement('CREATE TABLE flow_callgraph_edges (
            caller_flow_id uuid NOT NULL, callee_flow_id uuid NOT NULL,
            caller_definition_id uuid NOT NULL REFERENCES flow_definitions (id) ON DELETE CASCADE,
            PRIMARY KEY (caller_flow_id, callee_flow_id, caller_definition_id)
        )');
        DB::statement('CREATE TABLE flow_template_usages (
            host_flow_id uuid NOT NULL, host_definition_id uuid NOT NULL REFERENCES flow_definitions (id) ON DELETE CASCADE,
            template_flow_id uuid NOT NULL, PRIMARY KEY (host_definition_id, template_flow_id)
        )');
        DB::statement('CREATE TABLE media_file_references (
            id uuid PRIMARY KEY, media_file_id uuid NOT NULL, reference_type varchar(32) NOT NULL, reference_id uuid NOT NULL
        )');

        DB::statement('CREATE TABLE flow_sessions (
            id uuid PRIMARY KEY, tenant_id uuid NOT NULL, contact_id uuid NULL, run_kind varchar(16) NOT NULL,
            parent_session_id uuid NULL, trigger_payload jsonb NULL, state jsonb NULL,
            flow_definition_id uuid NULL REFERENCES flow_definitions (id) ON DELETE RESTRICT
        )');
        DB::statement('CREATE TABLE content_groups (id uuid PRIMARY KEY, tenant_id uuid NOT NULL, assistant_id uuid NULL)');
        DB::statement('CREATE TABLE flow_session_history (
            id uuid PRIMARY KEY, tenant_id uuid NOT NULL, session_id uuid NOT NULL, new_value jsonb NULL
        )');

        // The erasure's own tables come from their migration, so the statements run against the real columns.
        (require base_path('database/migrations/tenant/2026_11_30_300001_create_data_erasures_table.php'))->up();
    }
}
