<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Conversation\Store\Postgres\ConversationPartitionManager;
use App\Domains\Conversation\Store\Postgres\PostgresConversationEraser;
use App\Domains\Flow\Contracts\AfterCommitDispatcherInterface;
use App\Domains\Flow\Repositories\FlowTriggerRepository;
use App\Domains\Flow\Repositories\FlowWebhookEndpointRepository;
use App\Domains\Flow\Retention\AssistantFlowEraser;
use App\Domains\Flow\Retention\FlowSessionEraser;
use App\Domains\Flow\Retention\OrphanedFlowFinder;
use App\Domains\Flow\Retention\OrphanedSessionFinder;
use App\Domains\Flow\Schedule\ScheduleClock;
use App\Domains\Flow\Schedule\ScheduleRegistrySync;
use App\Domains\Grouping\Retention\ContentGroupEraser;
use App\Domains\Media\Contracts\MediaServiceInterface;
use App\Domains\Tenancy\Contracts\FlowScheduleRegistryInterface;
use App\Infrastructure\Erasure\DataErasure;
use App\Infrastructure\Erasure\Enums\ErasureOwnerType;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\ErasureRunner;
use App\Infrastructure\Erasure\ErasureTuning;
use App\Infrastructure\Erasure\OrphanCollector;
use App\Infrastructure\Erasure\OrphanSweep;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Tests\TestCase;

/**
 * The orphan sweep's PostgreSQL statements against a real PostgreSQL (the default run is sqlite, so this skips there):
 * the skip scan over `thread_idx`, the walk over the monthly partitions of the current schema only, the JSON path of
 * a run's trigger payload, and the erasure of what was found. A throwaway schema holds every table the sweep reads or
 * writes; a second schema holds partitions with the same names, which a walk of the first must not see.
 *
 * Orphan and live threads are spread over three monthly partitions, one orphan thread holds thousands of messages,
 * and no partition may be dropped or detached by the sweep.
 */
#[Group('pgsql')]
final class OrphanSweepPgsqlTest extends TestCase
{
    private const string SCHEMA = 'orph_test';

    private const string OTHER_SCHEMA = 'orph_test_other';

    private const string TENANT = '00000000-0000-0000-0000-000000000001';

    private const array MONTHS = ['2026_01' => '2026-01-15 10:00:00+00', '2026_02' => '2026-02-15 10:00:00+00', '2026_03' => '2026-03-15 10:00:00+00'];

    private const array BOUNDS = ['2026_01' => ['2026-01-01', '2026-02-01'], '2026_02' => ['2026-02-01', '2026-03-01'], '2026_03' => ['2026-03-01', '2026-04-01']];

    private string $originalSearchPath = '';

    protected function setUp(): void
    {
        parent::setUp();

        if ('pgsql' !== DB::connection()->getDriverName()) {
            $this->markTestSkipped('Requires a PostgreSQL connection.');
        }

        $this->originalSearchPath = (string) DB::selectOne('SHOW search_path')->search_path;

        foreach ([self::SCHEMA, self::OTHER_SCHEMA] as $schema) {
            DB::statement("DROP SCHEMA IF EXISTS {$schema} CASCADE");
            DB::statement("CREATE SCHEMA {$schema}");
        }

        DB::statement('SET search_path TO ' . self::OTHER_SCHEMA);
        $this->createMessageTables();

        DB::statement('SET search_path TO ' . self::SCHEMA);
        $this->createMessageTables();
        $this->createTables();
    }

    protected function tearDown(): void
    {
        Mockery::close();

        if ('pgsql' === DB::connection()->getDriverName()) {
            DB::statement("SET search_path TO {$this->originalSearchPath}");
            DB::statement('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE');
            DB::statement('DROP SCHEMA IF EXISTS ' . self::OTHER_SCHEMA . ' CASCADE');
        }

        parent::tearDown();
    }

    public function test_the_walk_covers_every_partition_of_the_current_schema_only(): void
    {
        $this->seedData();

        $eraser = new PostgresConversationEraser(app('db'), new ConversationPartitionManager(app('db')));
        $found  = [];
        $cursor = null;
        $pages  = 0;

        do {
            $page   = $eraser->orphanedThreadIds(self::TENANT, $cursor, 2);
            $cursor = $page->cursor;
            $found  = [...$found, ...$page->ids];
            ++$pages;
        } while (null !== $cursor && $pages < 50);

        $this->assertNull($cursor, 'The walk ends.');
        $this->assertEqualsCanonicalizing([$this->uuid(12), $this->uuid(13)], array_values(array_unique($found)));
        $this->assertNotContains($this->uuid(11), $found, 'A live thread is never named.');
        $this->assertNotContains($this->uuid(14), $found, 'The other schema\'s thread is not in this tenant\'s walk.');

        $count = $eraser->countThreadMessages(self::TENANT, [$this->uuid(12), $this->uuid(13)]);
        $this->assertSame(3003, $count->messages);
    }

    public function test_the_sweep_erases_the_orphans_of_every_partition_and_keeps_the_live_rows(): void
    {
        $this->seedData();

        // Through begin(): the advisory lock, stopForFlows and the cancel UPDATE all run on PostgreSQL.
        Queue::fake();
        $erasure = $this->sweep()->begin(self::TENANT);

        $this->assertSame(ErasureOwnerType::Orphans, $erasure->owner_type);
        $this->assertSame($erasure->getKey(), $this->sweep()->begin(self::TENANT)->getKey(), 'A second begin finds the sweep under way.');
        $this->assertSame(0, DB::table('flow_triggers')->where('flow_id', $this->uuid(51))->where('is_active', true)->count(), 'The flows of a deleted assistant are switched off at once.');
        $this->assertSame('cancelled', DB::table('flow_sessions')->where('id', $this->uuid(38))->value('status'));
        $this->assertSame('pending', DB::table('flow_sessions')->where('id', $this->uuid(39))->value('status'), 'A living assistant\'s pending run stays.');

        $partitions = $this->messagePartitions();

        $this->runToDone($erasure);

        $this->assertSame(0, DB::table('conversation_messages')->whereIn('conversation_id', [$this->uuid(12), $this->uuid(13)])->count());
        $this->assertSame(3, DB::table('conversation_messages')->where('conversation_id', $this->uuid(11))->count());
        $this->assertSame($partitions, $this->messagePartitions(), 'Deleting rows never drops a partition.');
        $this->assertSame(1, DB::table(self::OTHER_SCHEMA . '.conversation_messages')->count(), 'Another schema\'s rows are not touched.');

        $this->assertSame([$this->uuid(21)], DB::table('notifications')->pluck('id')->all());

        // Sessions: S1 and the run about a missing contact go, with their traces; the ambiguous and the live stay.
        $this->assertEqualsCanonicalizing(
            [$this->uuid(33), $this->uuid(34), $this->uuid(35), $this->uuid(37), $this->uuid(39)],
            DB::table('flow_sessions')->pluck('id')->all(),
        );
        $this->assertSame([$this->uuid(34)], DB::table('flow_logs')->pluck('session_id')->unique()->values()->all());

        // Flows: the deleted assistant's flow, trigger, version and group go; the live assistant's stay.
        $this->assertEqualsCanonicalizing([$this->uuid(52), $this->uuid(53)], DB::table('flow_drafts')->pluck('flow_id')->all(), 'The flow of a run still going waits for the next sweep.');
        $this->assertSame(0, DB::table('flow_triggers')->where('flow_id', $this->uuid(51))->count());
        $this->assertSame(1, DB::table('flow_triggers')->where('flow_id', $this->uuid(52))->count());
        $this->assertEqualsCanonicalizing([$this->uuid(62), $this->uuid(63)], DB::table('content_groups')->pluck('id')->all(), 'A group of a remaining draft stays.');

        $counts = $erasure->fresh()->counts;
        $this->assertSame(3003, $counts['messages']);
        $this->assertSame(1, $counts['notifications']);
        $this->assertSame(4, $counts['sessions']);
        $this->assertSame(1, $counts['flows']);
    }

    private function seedData(): void
    {
        // Live owners.
        DB::table('assistants')->insert([['id' => $this->uuid(5), 'tenant_id' => self::TENANT]]);
        DB::table('contacts')->insert([['id' => $this->uuid(1), 'tenant_id' => self::TENANT]]);
        DB::table('conversations')->insert([['id' => $this->uuid(11), 'tenant_id' => self::TENANT]]);

        // A live thread and two orphan threads over three partitions; thread 12 holds a thousand messages a month.
        foreach (array_values(self::MONTHS) as $at) {
            $this->messages($this->uuid(11), 1, $at);
            $this->messages($this->uuid(12), 1000, $at);
            $this->messages($this->uuid(13), 1, $at);
        }

        // The other schema has a message of a thread without a row, in a partition of the same name.
        DB::table(self::OTHER_SCHEMA . '.conversation_messages')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => self::TENANT, 'conversation_id' => $this->uuid(14), 'contact_id' => $this->uuid(1), 'created_at' => '2026-02-15 10:00:00+00',
        ]);

        DB::table('notifications')->insert([
            ['id' => $this->uuid(20), 'data' => json_encode(['conversation_id' => $this->uuid(12)])],
            ['id' => $this->uuid(21), 'data' => json_encode(['conversation_id' => $this->uuid(11)])],
        ]);

        // Flows: a deleted assistant's (draft names an assistant with no row) and a live one's.
        DB::table('flow_definitions')->insert([
            ['id' => $this->uuid(41), 'tenant_id' => self::TENANT, 'flow_id' => $this->uuid(51), 'version' => 1, 'is_active' => true],
            ['id' => $this->uuid(42), 'tenant_id' => self::TENANT, 'flow_id' => $this->uuid(52), 'version' => 1, 'is_active' => true],
        ]);
        DB::table('flow_drafts')->insert([
            ['id' => $this->uuid(71), 'tenant_id' => self::TENANT, 'flow_id' => $this->uuid(51), 'assistant_id' => $this->uuid(6), 'content_group_id' => null],
            ['id' => $this->uuid(72), 'tenant_id' => self::TENANT, 'flow_id' => $this->uuid(52), 'assistant_id' => $this->uuid(5), 'content_group_id' => null],
        ]);
        DB::table('flow_triggers')->insert([
            ['id' => $this->uuid(81), 'tenant_id' => self::TENANT, 'assistant_id' => null, 'flow_id' => $this->uuid(51), 'is_active' => true],
            ['id' => $this->uuid(82), 'tenant_id' => self::TENANT, 'assistant_id' => $this->uuid(5), 'flow_id' => $this->uuid(52), 'is_active' => true],
        ]);
        DB::table('content_groups')->insert([
            ['id' => $this->uuid(61), 'tenant_id' => self::TENANT, 'assistant_id' => $this->uuid(6)],
            ['id' => $this->uuid(62), 'tenant_id' => self::TENANT, 'assistant_id' => $this->uuid(5)],
        ]);

        // A flow whose run is still going (kept with the run for the next sweep) and a pending run of the erased flow.
        DB::table('flow_definitions')->insert(['id' => $this->uuid(43), 'tenant_id' => self::TENANT, 'flow_id' => $this->uuid(53), 'version' => 1, 'is_active' => true]);
        DB::table('flow_drafts')->insert(['id' => $this->uuid(73), 'tenant_id' => self::TENANT, 'flow_id' => $this->uuid(53), 'assistant_id' => $this->uuid(6), 'content_group_id' => $this->uuid(63)]);
        DB::table('content_groups')->insert(['id' => $this->uuid(63), 'tenant_id' => self::TENANT, 'assistant_id' => $this->uuid(6)]);

        // Sessions: S1 (a contact, no assistant), a run about a contact with no row and its child, an ambiguous
        // contactless root (its flow's assistant is alive) and a live session.
        $this->flowSession(31, $this->uuid(1), null, 41, 'conversation', null);
        $this->flowSession(32, null, null, 41, 'automation', json_encode(['flow' => ['event' => ['contact_id' => $this->uuid(99)]]]));
        $this->flowSession(34, null, null, 42, 'automation', json_encode(['flow' => ['event' => ['contact_id' => $this->uuid(1)]]]));
        $this->flowSession(33, null, null, 42, 'automation', null);
        $this->flowSession(35, $this->uuid(1), $this->uuid(5), 42, 'conversation', null);
        $this->flowSession(37, null, null, 43, 'automation', null, 'active', now());
        $this->flowSession(38, null, null, 41, 'automation', null, 'pending', now());
        $this->flowSession(39, null, $this->uuid(5), 41, 'automation', null, 'pending', now());
        DB::table('flow_sessions')->insert([
            'id'       => $this->uuid(36), 'tenant_id' => self::TENANT, 'flow_definition_id' => $this->uuid(41), 'parent_session_id' => $this->uuid(32),
            'run_kind' => 'automation', 'status' => 'completed', 'updated_at' => now()->subDays(3),
        ]);

        foreach ([31, 32, 36, 34] as $n) {
            DB::table('flow_session_history')->insert(['id' => (string) Str::uuid(), 'tenant_id' => self::TENANT, 'session_id' => $this->uuid($n)]);
            DB::table('flow_logs')->insert(['id' => (string) Str::uuid(), 'session_id' => $this->uuid($n), 'created_at' => '2026-02-20 10:00:00+00']);
        }
    }

    private function sweep(): OrphanSweep
    {
        $conversations = new PostgresConversationEraser(app('db'), new ConversationPartitionManager(app('db')));
        $triggers      = new FlowTriggerRepository(app(ScheduleClock::class));

        $flows = new AssistantFlowEraser(
            app('db'),
            $triggers,
            new FlowWebhookEndpointRepository(),
            // The landlord registry is not part of this schema: the after-commit callback is dropped.
            new ScheduleRegistrySync(
                Mockery::mock(FlowScheduleRegistryInterface::class)->shouldIgnoreMissing(),
                $triggers,
                new class () implements AfterCommitDispatcherInterface {
                    public function afterCommit(callable $callback): void
                    {
                    }
                },
            ),
        );

        return new OrphanSweep(app('db'), $conversations, new OrphanedSessionFinder(app('db')), new OrphanedFlowFinder(app('db')), $flows, app(ContentGroupEraser::class), app('cache'), new NullLogger());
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
            new ErasureTuning(40.0, 90, 500, 10, 10, 10, 10, 0, 15, 10),
            new OrphanCollector(app('db'), $conversations, new OrphanedSessionFinder(app('db')), new OrphanedFlowFinder(app('db'))),
        );

        for ($segment = 0; $segment < 100; ++$segment) {
            if (! $runner->runSegment((string) $erasure->getKey())->continues) {
                break;
            }
        }

        $this->assertSame(ErasureStatus::Done, $erasure->fresh()->status);
    }

    private function messages(string $conversationId, int $number, string $at): void
    {
        DB::statement(
            'INSERT INTO conversation_messages (id, tenant_id, conversation_id, contact_id, created_at)
             SELECT gen_random_uuid(), ?::uuid, ?::uuid, ?::uuid, ?::timestamptz + (g || \' seconds\')::interval FROM generate_series(1, ?) g',
            [self::TENANT, $conversationId, $this->uuid(1), $at, $number],
        );
    }

    private function flowSession(int $n, ?string $contactId, ?string $assistantId, int $definition, string $runKind, ?string $payload, string $status = 'completed', ?DateTimeInterface $updatedAt = null): void
    {
        DB::table('flow_sessions')->insert([
            'id'                 => $this->uuid($n),
            'tenant_id'          => self::TENANT,
            'contact_id'         => $contactId,
            'assistant_id'       => $assistantId,
            'flow_definition_id' => $this->uuid($definition),
            'run_kind'           => $runKind,
            'status'             => $status,
            'trigger_payload'    => $payload,
            'updated_at'         => $updatedAt ?? now()->subDays(3),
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

    private function createMessageTables(): void
    {
        DB::statement('CREATE TABLE conversation_messages (
            id uuid NOT NULL, tenant_id uuid NOT NULL, conversation_id uuid NOT NULL, contact_id uuid NOT NULL,
            media jsonb NULL, created_at timestamptz NOT NULL, PRIMARY KEY (id, created_at)
        ) PARTITION BY RANGE (created_at)');
        DB::statement('CREATE INDEX conversation_messages_thread_idx ON conversation_messages (conversation_id, created_at)');
        DB::statement('CREATE INDEX conversation_messages_contact_idx ON conversation_messages (tenant_id, contact_id, created_at)');

        foreach (self::BOUNDS as $suffix => [$from, $to]) {
            DB::statement("CREATE TABLE conversation_messages_{$suffix} PARTITION OF conversation_messages FOR VALUES FROM ('{$from} 00:00:00+00') TO ('{$to} 00:00:00+00')");
        }
    }

    private function createTables(): void
    {
        DB::statement('CREATE TABLE flow_logs (
            id uuid NOT NULL, session_id uuid NOT NULL, created_at timestamptz NOT NULL, PRIMARY KEY (id, created_at)
        ) PARTITION BY RANGE (created_at)');

        foreach (self::BOUNDS as $suffix => [$from, $to]) {
            DB::statement("CREATE TABLE flow_logs_{$suffix} PARTITION OF flow_logs FOR VALUES FROM ('{$from} 00:00:00+00') TO ('{$to} 00:00:00+00')");
        }

        DB::statement('CREATE TABLE assistants (id uuid PRIMARY KEY, tenant_id uuid NOT NULL)');
        DB::statement('CREATE TABLE contacts (id uuid PRIMARY KEY, tenant_id uuid NOT NULL, attributes jsonb NULL)');
        DB::statement('CREATE TABLE conversations (id uuid PRIMARY KEY, tenant_id uuid NOT NULL)');
        DB::statement('CREATE TABLE notifications (id uuid PRIMARY KEY, data text NOT NULL)');

        DB::statement('CREATE TABLE flow_sessions (
            id uuid PRIMARY KEY, tenant_id uuid NOT NULL, assistant_id uuid NULL, contact_id uuid NULL, flow_definition_id uuid NOT NULL,
            run_kind varchar(16) NOT NULL, status varchar(32) NOT NULL DEFAULT \'pending\', parent_session_id uuid NULL,
            trigger_payload jsonb NULL, state jsonb NULL, segment_id uuid NULL, version bigint NOT NULL DEFAULT 0, updated_at timestamp NULL
        )');
        DB::statement('CREATE TABLE flow_session_history (
            id uuid PRIMARY KEY, tenant_id uuid NOT NULL, session_id uuid NOT NULL, new_value jsonb NULL
        )');

        DB::statement('CREATE TABLE flow_definitions (
            id uuid PRIMARY KEY, tenant_id uuid NOT NULL, flow_id uuid NOT NULL, version integer NOT NULL DEFAULT 1, is_active boolean NOT NULL DEFAULT false
        )');
        DB::statement('CREATE TABLE flow_drafts (id uuid PRIMARY KEY, tenant_id uuid NOT NULL, flow_id uuid NOT NULL UNIQUE, assistant_id uuid NOT NULL, content_group_id uuid NULL, kind varchar(20) NOT NULL DEFAULT \'flow\')');
        DB::statement('CREATE TABLE flow_triggers (
            id uuid PRIMARY KEY, tenant_id uuid NOT NULL, assistant_id uuid NULL, flow_id uuid NOT NULL, is_active boolean NOT NULL DEFAULT true,
            next_run_at timestamp NULL, updated_at timestamp NULL
        )');
        DB::statement('CREATE TABLE content_groups (id uuid PRIMARY KEY, tenant_id uuid NOT NULL, assistant_id uuid NULL)');
        DB::statement('CREATE TABLE flow_webhook_endpoints (id uuid PRIMARY KEY, tenant_id uuid NOT NULL, flow_id uuid NOT NULL)');
        DB::statement('CREATE TABLE persistent_inline_buttons (id uuid PRIMARY KEY, tenant_id varchar NOT NULL, flow_definition_id uuid NOT NULL)');
        DB::statement('CREATE TABLE media_file_references (id uuid PRIMARY KEY, media_file_id uuid NOT NULL, reference_type varchar NOT NULL, reference_id uuid NOT NULL)');
        DB::statement('CREATE TABLE media_files (id uuid PRIMARY KEY, tenant_id uuid NOT NULL, source varchar NOT NULL, created_at timestamp NULL)');
        DB::statement('CREATE TABLE form_uploads (id uuid PRIMARY KEY, tenant_id uuid NOT NULL, media_file_id uuid NOT NULL)');
        // Asked by Forms' group members when the sweep counts what an orphan group still holds.
        DB::statement('CREATE TABLE forms (id uuid PRIMARY KEY, tenant_id uuid NOT NULL, assistant_id uuid NOT NULL, content_group_id uuid NULL)');

        // The erasure's own tables come from their migration, so the statements run against the real columns.
        (require base_path('database/migrations/tenant/2026_11_30_300001_create_data_erasures_table.php'))->up();
    }
}
