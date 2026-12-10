<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Conversation\Contracts\ConversationEraserInterface;
use App\Domains\Conversation\Models\Conversation;
use App\Domains\Flow\Contracts\FlowTriggerRepositoryInterface;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Enums\FlowTriggerType;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Models\FlowTrigger;
use App\Domains\Flow\Models\FlowWebhookEndpoint;
use App\Domains\Grouping\Models\ContentGroup;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaFileReference;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Infrastructure\Erasure\DataErasure;
use App\Infrastructure\Erasure\Enums\ErasureOwnerType;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\Jobs\EraseOwnerDataJob;
use App\Infrastructure\Erasure\OrphanCollector;
use App\Infrastructure\Erasure\OrphanCounts;
use App\Infrastructure\Erasure\OrphanSweep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * The orphan sweep finds what deleting a contact, an assistant or a channel left behind before the erasure existed —
 * threads' messages, notifications, sessions, flows — erases exactly that, and leaves every row that still has its
 * owner. Data is built straight in the tables: owners are "deleted" by never creating the row they would point at.
 */
final class OrphanSweepTest extends OwnerErasureTestCase
{
    public function test_the_dry_run_counts_every_kind_of_orphan_and_writes_nothing(): void
    {
        $this->world();

        $before = $this->snapshot();

        $counts = $this->inTenant(fn (): OrphanCounts => $this->app->make(OrphanSweep::class)->count(self::TENANT_ID));

        $this->assertSame($this->expectedCounts(), array_diff_key($counts->toArray(), ['seconds' => 0]));
        $this->assertSame($before, $this->snapshot(), 'A dry run writes nothing.');
        $this->assertSame(0, DataErasure::query()->count());
        $this->assertSame(0, DB::table('data_erasure_targets')->count());
    }

    public function test_the_sweep_erases_every_orphan_and_keeps_everything_that_has_an_owner(): void
    {
        $w = $this->world();

        $done = $this->runUntilDone($this->begin());

        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertSame(ErasureOwnerType::Orphans, $done->owner_type);
        $this->assertSame(self::TENANT_ID, $done->owner_id);

        // Threads: the orphan thread's messages and notification go; the live thread's stay.
        $this->assertSame(0, $this->messageCount(conversationId: $w['orphanThread']));
        $this->assertSame(2, $this->messageCount(conversationId: $w['liveThread']));
        $this->assertSame(0, $this->notificationCount($w['orphanThread']));
        $this->assertSame(1, $this->notificationCount($w['liveThread']));

        // Sessions: S1, S2 with its child, the idle S2 and S4 go; S3, the running run and every owned session stay.
        foreach (['s1', 's2', 's2child', 's2idle', 's4'] as $gone) {
            $this->assertNull(FlowSession::query()->find($w[$gone]), "{$gone} is erased");
        }

        foreach (['live', 'liveChild', 's3', 's3child', 's3NoDraft', 's2running', 's4Live', 'otherTenant'] as $kept) {
            $this->assertNotNull(FlowSession::query()->find($w[$kept]), "{$kept} stays");
        }

        $this->assertSame(0, DB::table('flow_session_history')->whereIn('session_id', [$w['s1'], $w['s2'], $w['s2child']])->count());
        $this->assertSame(1, DB::table('flow_session_history')->where('session_id', $w['live'])->count());
        $this->assertSame(1, DB::table('flow_logs')->where('session_id', $w['live'])->count());

        // Flows: the deleted assistant's go with their triggers, webhook address, group; the live ones stay.
        $gone = $w['goneFlow'];
        $this->assertSame(0, FlowDraft::query()->where('flow_id', $gone['flow_id'])->count());
        $this->assertSame(0, FlowTrigger::query()->where('flow_id', $gone['flow_id'])->count());
        $this->assertNull(FlowDefinition::query()->find($gone['definition']));
        $this->assertNull(ContentGroup::query()->find($gone['group']));
        $this->assertNull(FlowWebhookEndpoint::query()->find($gone['endpoint']));
        $this->assertNotNull(FlowDefinition::query()->find($w['held']), 'A version a surviving session runs stays.');

        $this->assertSame(1, FlowDraft::query()->where('flow_id', $w['runningFlow']['flow_id'])->count(), 'A flow with a run still going waits for the next sweep, so the run stays provable.');

        // Another tenant's rows are never named, counted or touched.
        $this->assertSame(1, DB::table('conversation_messages')->where('id', $w['otherMessage'])->count());
        $this->assertNotNull(FlowDraft::query()->find($w['otherDraft']));
        $this->assertNotNull(ContentGroup::query()->find($w['otherGroup']));
        $this->assertNotNull(FlowTrigger::query()->find($w['otherTrigger']));

        $live = $w['liveFlow'];
        $this->assertSame(1, FlowDraft::query()->where('flow_id', $live['flow_id'])->count());
        $this->assertSame(2, FlowTrigger::query()->where('flow_id', $live['flow_id'])->where('is_active', true)->count());
        $this->assertNotNull(FlowDefinition::query()->find($live['definition']));
        $this->assertNotNull(ContentGroup::query()->find($live['group']));
        $this->assertNotNull(FlowWebhookEndpoint::query()->find($live['endpoint']));
        $this->assertNotNull(FlowTrigger::query()->find($w['ambiguousTrigger']), 'A trigger with no assistant and no draft is not provably an orphan.');

        // Media: files only the erased rows used go, every other file stays.
        $this->assertFalse($this->rowExists($w['received']));
        $this->assertFalse($this->bytesExist($w['received']));
        $this->assertFalse($this->rowExists($w['inputFile']));
        $this->assertFalse($this->rowExists($w['sharedOfOrphan']));
        $this->assertTrue($this->rowExists($w['uploaded']), 'A library file is never erased.');
        $this->assertTrue($this->rowExists($w['referenced']), 'A file a flow refers to stays.');
        $this->assertTrue($this->rowExists($w['sharedOfLive']));
        $this->assertTrue($this->bytesExist($w['sharedOfLive']), 'Bytes a live message still uses stay.');
        $this->assertTrue($this->rowExists($w['liveFile']));

        $this->assertSame(2, $done->counts['messages']);
        $this->assertSame(1, $done->counts['notifications']);
        $this->assertSame(5, $done->counts['sessions']);
        $this->assertSame(3, $done->counts['history']);
        $this->assertSame(1, $done->counts['flows']);
        $this->assertSame(1, $done->counts['flow_versions']);

        // A second look finds nothing left to erase of what was erased.
        $after = $this->inTenant(fn (): OrphanCounts => $this->app->make(OrphanSweep::class)->count(self::TENANT_ID));

        $this->assertSame(0, $after->threads + $after->messages + $after->notifications + $after->sessionsWithContact + $after->sessionsOfDeletedFlows + $after->runsOfDeletedContacts + $after->groupsOfDeletedAssistants);
        $this->assertSame(1, $after->flowsOfDeletedAssistants, 'Only the flow of the run that is still going remains.');
        $this->assertSame(1, $after->notFinishedSkipped);
        $this->assertSame(2, $after->ambiguousKept, 'Ambiguous sessions are still only counted.');
        $this->assertSame(1, $after->ambiguousTriggersKept);
    }

    public function test_beginning_stops_the_flows_of_deleted_assistants_before_the_job_runs(): void
    {
        $w = $this->world();

        $pending = $this->contactless($w['goneFlow']['definition'], FlowSessionStatus::Pending);

        $this->assertNotEmpty($this->dueScheduleIds());

        $this->begin();

        $gone = $w['goneFlow'];
        $this->assertFalse(FlowTrigger::query()->where('flow_id', $gone['flow_id'])->where('is_active', true)->exists());
        $this->assertNull(FlowWebhookEndpoint::query()->find($gone['endpoint']));
        $this->assertNotContains($gone['schedule'], $this->dueScheduleIds(), 'The schedule of a deleted assistant stops firing.');
        $this->assertContains($w['liveFlow']['schedule'], $this->dueScheduleIds());
        $this->assertSame(FlowSessionStatus::Cancelled, FlowSession::query()->find($pending)?->status);

        $this->assertSame(2, FlowTrigger::query()->where('flow_id', $w['liveFlow']['flow_id'])->where('is_active', true)->count());
        $this->assertSame(1, FlowDraft::query()->where('flow_id', $gone['flow_id'])->count(), 'Nothing is deleted until the job runs.');
    }

    public function test_beginning_twice_leaves_one_record_and_a_finished_sweep_is_followed_by_a_new_one(): void
    {
        $this->world();

        Queue::fake();
        $first  = $this->inTenant(fn (): DataErasure => $this->app->make(OrphanSweep::class)->begin(self::TENANT_ID));
        $second = $this->inTenant(fn (): DataErasure => $this->app->make(OrphanSweep::class)->begin(self::TENANT_ID));

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(1, DataErasure::query()->count());
        Queue::assertPushed(EraseOwnerDataJob::class, 1);

        $this->runUntilDone($first);

        $third = $this->begin();
        $this->assertNotSame($first->getKey(), $third->getKey());
        $this->assertSame(2, DataErasure::query()->count());
    }

    public function test_repeating_the_collect_step_does_not_duplicate_the_snapshot(): void
    {
        $this->world();

        $erasure = $this->begin();

        $this->collectAll($erasure);
        $first = DB::table('data_erasure_targets')->where('erasure_id', $erasure->getKey())->orderBy('kind')->orderBy('target_id')->get()->all();

        $this->assertNotEmpty($first);

        // The same cursor again, as after a crash between a batch and the next.
        $erasure->forceFill(['cursor' => null])->save();
        $this->collectAll($erasure);
        $second = DB::table('data_erasure_targets')->where('erasure_id', $erasure->getKey())->orderBy('kind')->orderBy('target_id')->get()->all();

        $this->assertEquals($first, $second);
    }

    public function test_what_another_unfinished_erasure_holds_stays_with_it(): void
    {
        $w = $this->world();

        $other = DataErasure::query()->create([
            'tenant_id'    => self::TENANT_ID,
            'owner_type'   => ErasureOwnerType::Assistant,
            'owner_id'     => (string) Str::uuid(),
            'requested_at' => now(),
            'status'       => ErasureStatus::Running,
        ]);

        DB::table('data_erasure_targets')->insert([
            ['erasure_id' => $other->getKey(), 'kind' => 'conversation', 'target_id' => $w['orphanThread']],
            ['erasure_id' => $other->getKey(), 'kind' => 'session', 'target_id' => $w['s1']],
        ]);

        $erasure = $this->begin();
        $this->collectAll($erasure);

        $mine = DB::table('data_erasure_targets')->where('erasure_id', $erasure->getKey());

        $this->assertSame(0, (clone $mine)->where('target_id', $w['orphanThread'])->count());
        $this->assertSame(0, (clone $mine)->where('target_id', $w['s1'])->count());
        $this->assertSame(1, (clone $mine)->where('target_id', $w['s2'])->count());
    }

    public function test_a_running_run_and_its_flow_wait_for_the_next_sweep_and_go_once_it_is_idle(): void
    {
        $w = $this->world();

        $this->runUntilDone($this->begin());

        $this->assertNotNull(FlowSession::query()->find($w['s2running']));
        $this->assertSame(1, FlowDraft::query()->where('flow_id', $w['runningFlow']['flow_id'])->count());

        DB::table('flow_sessions')->where('id', $w['s2running'])->update(['updated_at' => now()->subDays(2)]);

        $second = $this->runUntilDone($this->begin());

        $this->assertSame(ErasureStatus::Done, $second->status);
        $this->assertNull(FlowSession::query()->find($w['s2running']));
        $this->assertSame(0, FlowDraft::query()->where('flow_id', $w['runningFlow']['flow_id'])->count());
        $this->assertNotNull(FlowSession::query()->find($w['s3']), 'An ambiguous root is still never erased.');
    }

    public function test_a_running_subflow_keeps_its_finished_root(): void
    {
        $w = $this->world();

        $child = $this->contactless($w['goneFlow']['definition'], FlowSessionStatus::Active, ['parent_session_id' => $w['s2']]);

        $this->runUntilDone($this->begin());

        $this->assertNotNull(FlowSession::query()->find($w['s2']), 'A chain with a running member stays whole.');
        $this->assertNotNull(FlowSession::query()->find($child));
    }

    public function test_a_run_that_wakes_up_after_the_snapshot_is_not_deleted_and_keeps_its_flow(): void
    {
        $w = $this->world();

        $erasure = $this->begin();
        $this->collectAll($erasure);

        // Idle for two days when collected; a message wakes it before the sessions step reaches it.
        DB::table('flow_sessions')->where('id', $w['s2idle'])->update(['updated_at' => now(), 'status' => FlowSessionStatus::WaitingInput->value]);

        $done = $this->runUntilDone($erasure);

        $this->assertNotNull(FlowSession::query()->find($w['s2idle']), 'A live run is never deleted mid-segment.');
        $this->assertGreaterThanOrEqual(1, $done->counts['not_finished_skipped']);
        $this->assertNull(FlowSession::query()->find($w['s2']), 'The finished runs of the same flow still go.');
        $this->assertSame(1, FlowDraft::query()->where('flow_id', $w['goneFlow']['flow_id'])->count(), 'Its flow waits for the next sweep.');
        $this->assertNotNull(ContentGroup::query()->find($w['goneFlow']['group']), 'The group of a remaining draft stays.');
    }

    public function test_a_root_that_appears_after_the_snapshot_keeps_its_flow(): void
    {
        $w = $this->world();

        $erasure = $this->begin();
        $this->collectAll($erasure);

        $late = $this->contactless($w['goneFlow']['definition'], FlowSessionStatus::Active);

        $this->runUntilDone($erasure);

        $this->assertNotNull(FlowSession::query()->find($late));
        $this->assertSame(1, FlowDraft::query()->where('flow_id', $w['goneFlow']['flow_id'])->count());
        $this->assertNotNull(ContentGroup::query()->find($w['goneFlow']['group']));
    }

    public function test_beginning_cancels_only_the_pending_runs_with_no_assistant(): void
    {
        $w = $this->world();

        $assistant = $this->assistant();
        $orphanRun = $this->contactless($w['goneFlow']['definition'], FlowSessionStatus::Pending);
        $liveRun   = (string) $this->flowSession(null, $assistant, [
            'flow_definition_id' => $w['goneFlow']['definition'],
            'status'             => FlowSessionStatus::Pending,
        ])->getKey();

        $this->begin();

        $this->assertSame(FlowSessionStatus::Cancelled, FlowSession::query()->find($orphanRun)?->status);
        $this->assertSame(FlowSessionStatus::Pending, FlowSession::query()->find($liveRun)?->status, 'A living assistant\'s own run is not cancelled.');
    }

    public function test_a_failed_sweep_under_way_is_reported_and_not_started_again(): void
    {
        $this->world();

        $slug    = $this->app->make(TenantRepositoryInterface::class)->getById(self::TENANT_ID)->getSlug();
        $erasure = $this->begin();
        $erasure->forceFill(['status' => ErasureStatus::Failed, 'attempts' => 1, 'last_error' => 'X'])->save();

        Queue::fake();

        $this->artisan('erasures:sweep-orphans', ['--tenant' => $slug, '--execute' => true, '--no-interaction' => true])
            ->expectsOutputToContain('erasures:resume --id=' . $erasure->getKey())
            ->assertFailed();

        $this->assertSame(1, DataErasure::query()->where('owner_type', ErasureOwnerType::Orphans->value)->count());
        Queue::assertNothingPushed();
    }

    public function test_the_threads_walk_covers_every_orphan_in_pages_and_skips_live_threads(): void
    {
        $orphans = [];

        for ($i = 0; $i < 5; ++$i) {
            $orphan = $this->orphanThread();
            $this->message($orphan);
            $orphans[] = (string) $orphan->getKey();
        }

        $live = $this->thread($this->contact(), $this->assistant(), $this->channel($this->assistant()));
        $this->message($live);

        $eraser = $this->app->make(ConversationEraserInterface::class);
        $found  = [];
        $cursor = null;
        $pages  = 0;

        do {
            $page   = $eraser->orphanedThreadIds(self::TENANT_ID, $cursor, 2);
            $cursor = $page->cursor;
            $found  = [...$found, ...$page->ids];
            ++$pages;
        } while (null !== $cursor && $pages < 20);

        sort($orphans);
        sort($found);

        $this->assertSame($orphans, $found);
        $this->assertGreaterThan(1, $pages);
        $this->assertNotContains((string) $live->getKey(), $found);
    }

    public function test_the_notification_walk_names_only_threads_without_a_row(): void
    {
        $orphan = $this->orphanThread();
        $live   = $this->thread($this->contact(), $this->assistant(), $this->channel($this->assistant()));

        $this->notification($orphan);
        $this->notification($orphan);
        $this->notification($live);

        $eraser = $this->app->make(ConversationEraserInterface::class);
        $page   = $eraser->orphanedNotificationThreadIds(100, null);

        $this->assertSame([(string) $orphan->getKey()], $page->ids);
        $this->assertNull($page->cursor);
        $this->assertSame(2, $eraser->countThreadNotifications($page->ids));
    }

    public function test_the_command_counts_by_default_and_erases_only_with_execute(): void
    {
        $this->world();

        $slug = $this->app->make(TenantRepositoryInterface::class)->getById(self::TENANT_ID)->getSlug();

        Queue::fake();

        $this->artisan('erasures:sweep-orphans', ['--tenant' => $slug])
            ->expectsOutputToContain("✔ {$slug}: threads=1 messages=2")
            ->assertSuccessful();

        $this->assertSame(0, DataErasure::query()->count());

        $this->artisan('erasures:sweep-orphans', ['--tenant' => $slug, '--execute' => true, '--no-interaction' => true])
            ->expectsOutputToContain("✔ {$slug}: erasure")
            ->assertSuccessful();

        $this->assertSame(1, DataErasure::query()->count());

        $this->artisan('erasures:sweep-orphans', ['--tenant' => $slug, '--execute' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame(1, DataErasure::query()->count(), 'A sweep under way is not started again.');
        Queue::assertPushed(EraseOwnerDataJob::class, 1);
    }

    public function test_declining_the_confirmation_erases_nothing(): void
    {
        $this->world();

        $slug = $this->app->make(TenantRepositoryInterface::class)->getById(self::TENANT_ID)->getSlug();

        $this->artisan('erasures:sweep-orphans', ['--tenant' => $slug, '--execute' => true])
            ->expectsConfirmation('Erase all of this? It cannot be undone.', 'no')
            ->assertFailed();

        $this->assertSame(0, DataErasure::query()->count());
    }

    public function test_an_unknown_tenant_fails(): void
    {
        $this->artisan('erasures:sweep-orphans', ['--tenant' => 'no-such-tenant'])->assertFailed();
    }

    /**
     * What the dry run of {@see self::world()} counts.
     *
     * @return array<string, int>
     */
    private function expectedCounts(): array
    {
        return [
            'threads'                               => 1,
            'messages'                              => 2,
            'messages_with_media'                   => 1,
            'notifications'                         => 1,
            'sessions_with_contact'                 => 1,
            'sessions_of_deleted_flows'             => 2,
            'runs_of_deleted_contacts'              => 1,
            'descendants'                           => 1,
            'history'                               => 3,
            'logs'                                  => 3,
            'ambiguous_kept'                        => 2,
            'not_finished_skipped'                  => 1,
            'flows_of_deleted_assistants'           => 2,
            'active_triggers_of_deleted_assistants' => 2,
            'groups_of_deleted_assistants'          => 1,
            'ambiguous_triggers_kept'               => 1,
        ];
    }

    /**
     * A tenant with live data of an assistant, a channel and a contact, and one orphan of every kind.
     *
     * @return array<string, mixed>
     */
    private function world(): array
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $contact   = $this->contact();
        $gone      = (string) Str::uuid();

        // Live data.
        $liveThread     = $this->thread($contact, $assistant, $channel);
        $liveFile       = $this->fileOnDisk();
        $sharedBlob     = $this->blobOnDisk();
        $sharedOfLive   = $this->fileOnDisk(MediaSource::Conversation, $sharedBlob);
        $sharedOfOrphan = $this->fileOnDisk(MediaSource::Conversation, $sharedBlob);
        $this->message($liveThread, [['media_file_id' => (string) $liveFile->getKey()], ['media_file_id' => (string) $sharedOfLive->getKey()]]);
        $this->message($liveThread);
        $this->notification($liveThread);

        $liveFlow = $this->flowOf((string) $assistant->getKey(), (string) $assistant->getKey());
        $live     = $this->flowSession($contact, $assistant, ['status' => FlowSessionStatus::Completed]);
        $this->trace($live);
        $liveChild = $this->flowSession($contact, $assistant, ['status' => FlowSessionStatus::Completed, 'parent_session_id' => $live->getKey()]);

        // A thread whose owner is gone, with every kind of file.
        $orphanThread = $this->orphanThread();
        $received     = $this->fileOnDisk();
        $uploaded     = $this->fileOnDisk(MediaSource::Upload);
        $referenced   = $this->fileOnDisk();
        MediaFileReference::query()->create(['media_file_id' => $referenced->getKey(), 'reference_type' => 'flow_definition', 'reference_id' => (string) Str::uuid(), 'snapshot' => []]);
        $this->message($orphanThread, [
            ['media_file_id' => (string) $received->getKey()],
            ['media_file_id' => (string) $uploaded->getKey()],
            ['media_file_id' => (string) $referenced->getKey()],
            ['media_file_id' => (string) $sharedOfOrphan->getKey()],
        ]);
        $this->message($orphanThread);
        $this->notification($orphanThread);

        // Flows of a deleted assistant (triggers keep no assistant after the foreign key nulled them).
        $goneFlow = $this->flowOf($gone, null);
        $held     = $this->version($goneFlow['flow_id'], 2);
        $this->flowSession($contact, $assistant, ['flow_definition_id' => $held->getKey(), 'flow_version' => 2, 'status' => FlowSessionStatus::Completed]);

        $ambiguous = new FlowTrigger();
        $ambiguous->forceFill([
            'id'           => mb_strtolower(Str::ulid()->toRfc4122()),
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => null,
            'flow_id'      => (string) Str::uuid(),
            'type'         => FlowTriggerType::Message,
            'is_active'    => true,
            'priority'     => 100,
            'config'       => ['keywords' => ['x'], 'phrases' => []],
        ])->save();

        // Sessions.
        $inputFile = $this->fileOnDisk(MediaSource::InputNode);
        $s1        = $this->flowSession($contact, null, ['status' => FlowSessionStatus::Completed, 'state' => ['photo' => [['media_file_id' => (string) $inputFile->getKey()]]]]);
        $this->trace($s1);

        $s2      = $this->contactless($goneFlow['definition']);
        $s2child = $this->contactless($goneFlow['definition'], FlowSessionStatus::Completed, ['parent_session_id' => $s2]);
        $this->trace($this->sessionModel($s2));
        $this->trace($this->sessionModel($s2child));
        $s2idle      = $this->contactless($goneFlow['definition']);
        $runningFlow = $this->bareFlow($gone);
        $s2running   = $this->contactless($runningFlow['definition'], FlowSessionStatus::Active);
        DB::table('flow_sessions')->where('id', $s2idle)->update(['updated_at' => now()->subDays(2), 'status' => FlowSessionStatus::Active->value]);

        $s3        = $this->contactless($liveFlow['definition']);
        $s3child   = $this->contactless((string) $held->getKey(), FlowSessionStatus::Completed, ['parent_session_id' => $s3]);
        $s3NoDraft = (string) $this->flowSession(null, null, ['status' => FlowSessionStatus::Completed])->getKey();

        $s4     = $this->flowSession(null, $assistant, ['status' => FlowSessionStatus::Completed, 'trigger_payload' => ['flow' => ['event' => ['contact_id' => (string) Str::uuid()]]]]);
        $s4Live = $this->flowSession(null, $assistant, ['status' => FlowSessionStatus::Completed, 'trigger_payload' => ['flow' => ['event' => ['contact_id' => (string) $contact->getKey()]]]]);

        // Another tenant's rows would match by shape (a thread without a row, a draft of a deleted assistant, a session
        // with a contact and no assistant); the tenant keeps every one of them out.
        $otherTenant  = $this->flowSession($contact, null, ['status' => FlowSessionStatus::Completed, 'tenant_id' => self::OTHER_TENANT_ID]);
        $otherThread  = $this->orphanThread();
        $otherMessage = $this->message($otherThread, null, self::OTHER_TENANT_ID);
        $otherDraft   = FlowDraft::factory()->create(['tenant_id' => self::OTHER_TENANT_ID, 'assistant_id' => (string) Str::uuid()]);
        $otherGroup   = ContentGroup::query()->create(['tenant_id' => self::OTHER_TENANT_ID, 'assistant_id' => (string) Str::uuid(), 'name' => 'Other']);
        $otherTrigger = new FlowTrigger();
        $otherTrigger->forceFill([
            'id'           => mb_strtolower(Str::ulid()->toRfc4122()),
            'tenant_id'    => self::OTHER_TENANT_ID,
            'assistant_id' => null,
            'flow_id'      => $otherDraft->flow_id,
            'type'         => FlowTriggerType::Message,
            'is_active'    => true,
            'priority'     => 100,
            'config'       => ['keywords' => ['y'], 'phrases' => []],
        ])->save();

        return [
            'liveThread'       => (string) $liveThread->getKey(),
            'orphanThread'     => (string) $orphanThread->getKey(),
            'liveFile'         => $liveFile,
            'received'         => $received,
            'uploaded'         => $uploaded,
            'referenced'       => $referenced,
            'inputFile'        => $inputFile,
            'sharedOfLive'     => $sharedOfLive,
            'sharedOfOrphan'   => $sharedOfOrphan,
            'liveFlow'         => $liveFlow,
            'goneFlow'         => $goneFlow,
            'held'             => (string) $held->getKey(),
            'ambiguousTrigger' => (string) $ambiguous->getKey(),
            'live'             => (string) $live->getKey(),
            'liveChild'        => (string) $liveChild->getKey(),
            's1'               => (string) $s1->getKey(),
            's2'               => $s2,
            's2child'          => $s2child,
            's2idle'           => $s2idle,
            's2running'        => $s2running,
            's3'               => $s3,
            's3child'          => $s3child,
            's3NoDraft'        => $s3NoDraft,
            's4'               => (string) $s4->getKey(),
            's4Live'           => (string) $s4Live->getKey(),
            'otherTenant'      => (string) $otherTenant->getKey(),
            'otherMessage'     => $otherMessage,
            'otherDraft'       => (string) $otherDraft->getKey(),
            'otherGroup'       => (string) $otherGroup->getKey(),
            'otherTrigger'     => (string) $otherTrigger->getKey(),
            'runningFlow'      => $runningFlow,
        ];
    }

    private function begin(): DataErasure
    {
        Queue::fake();

        $this->inTenant(fn (): DataErasure => $this->app->make(OrphanSweep::class)->begin(self::TENANT_ID));

        Queue::assertPushed(EraseOwnerDataJob::class, 1);

        return DataErasure::query()->where('owner_type', ErasureOwnerType::Orphans->value)->where('status', '!=', ErasureStatus::Done->value)->sole();
    }

    private function collectAll(DataErasure $erasure): void
    {
        $this->inTenant(function () use ($erasure): void {
            $collector = $this->app->make(OrphanCollector::class);

            for ($batch = 0; $batch < 100; ++$batch) {
                if ($collector->collectBatch($erasure)) {
                    return;
                }
            }

            $this->fail('The snapshot was not taken in 100 batches.');
        });
    }

    /**
     * A thread that had messages and lost its row, as deleting its assistant, channel or contact left it.
     */
    private function orphanThread(): Conversation
    {
        $assistant = $this->assistant();
        $thread    = $this->thread($this->contact(), $assistant, $this->channel($assistant));

        DB::table('conversations')->where('id', $thread->getKey())->delete();

        return $thread;
    }

    private function notificationCount(string $conversationId): int
    {
        return DB::table('notifications')->where('data', 'like', '%' . $conversationId . '%')->count();
    }

    /**
     * A flow with a draft of `$draftAssistantId`, one published version, a message trigger and a due schedule of
     * `$triggerAssistantId`, a webhook address and a group.
     *
     * @return array{flow_id: string, definition: string, schedule: string, endpoint: string, group: string}
     */
    private function flowOf(string $draftAssistantId, ?string $triggerAssistantId): array
    {
        $group = ContentGroup::query()->create(['tenant_id' => self::TENANT_ID, 'assistant_id' => $draftAssistantId, 'name' => 'Group']);

        $draft = FlowDraft::factory()->create([
            'tenant_id'        => self::TENANT_ID,
            'assistant_id'     => $draftAssistantId,
            'content_group_id' => $group->getKey(),
        ]);

        $flowId     = (string) $draft->flow_id;
        $definition = $this->version($flowId, 1);

        $schedule = '';

        foreach ([[FlowTriggerType::Message, ['keywords' => ['/start'], 'phrases' => []], null], [FlowTriggerType::Schedule, ['cron' => '0 9 * * *', 'timezone' => 'UTC'], CarbonImmutable::now()->subMinute()]] as [$type, $config, $next]) {
            $trigger = new FlowTrigger();
            $trigger->forceFill([
                'id'           => mb_strtolower(Str::ulid()->toRfc4122()),
                'tenant_id'    => self::TENANT_ID,
                'assistant_id' => $triggerAssistantId,
                'flow_id'      => $flowId,
                'type'         => $type,
                'is_active'    => true,
                'priority'     => 100,
                'config'       => $config,
                'next_run_at'  => $next,
            ])->save();

            if (FlowTriggerType::Schedule === $type) {
                $schedule = (string) $trigger->getKey();
            }
        }

        $endpoint = new FlowWebhookEndpoint();
        $endpoint->forceFill([
            'tenant_id'  => self::TENANT_ID,
            'flow_id'    => $flowId,
            'trigger_id' => mb_strtolower(Str::ulid()->toRfc4122()),
            'token'      => Str::random(64),
        ])->save();

        return [
            'flow_id'    => $flowId,
            'definition' => (string) $definition->getKey(),
            'schedule'   => $schedule,
            'endpoint'   => (string) $endpoint->getKey(),
            'group'      => (string) $group->getKey(),
        ];
    }

    /**
     * A flow of the given assistant id with a draft and one version, and nothing else.
     *
     * @return array{flow_id: string, definition: string}
     */
    private function bareFlow(string $assistantId): array
    {
        $draft = FlowDraft::factory()->create(['tenant_id' => self::TENANT_ID, 'assistant_id' => $assistantId]);

        return ['flow_id' => (string) $draft->flow_id, 'definition' => (string) $this->version((string) $draft->flow_id, 1)->getKey()];
    }

    private function version(string $flowId, int $version): FlowDefinition
    {
        return FlowDefinition::query()->create([
            'tenant_id' => self::TENANT_ID,
            'flow_id'   => $flowId,
            'version'   => $version,
            'name'      => 'Flow',
            'nodes'     => [['id' => 'end', 'type' => 'end', 'version' => 1, 'config' => ['status' => 'success']]],
            'edges'     => [],
            'is_active' => 1 === $version,
        ]);
    }

    /**
     * A session with no contact and no assistant that runs the given version, finished unless said otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function contactless(string $definitionId, FlowSessionStatus $status = FlowSessionStatus::Completed, array $attributes = []): string
    {
        return (string) $this->flowSession(null, null, [
            'flow_definition_id' => $definitionId,
            'status'             => $status,
            ...$attributes,
        ])->getKey();
    }

    private function sessionModel(string $id): FlowSession
    {
        return FlowSession::query()->findOrFail($id);
    }

    /**
     * @return list<string>
     */
    private function dueScheduleIds(): array
    {
        $ids = [];

        foreach ($this->app->make(FlowTriggerRepositoryInterface::class)->dueSchedules(self::TENANT_ID, CarbonImmutable::now(), 50) as $trigger) {
            $ids[] = (string) $trigger->getKey();
        }

        return $ids;
    }

    /**
     * Row counts of every table a sweep may touch, to show a dry run changed none.
     *
     * @return array<string, int>
     */
    private function snapshot(): array
    {
        $counts = [];

        foreach (['conversation_messages', 'notifications', 'flow_sessions', 'flow_session_history', 'flow_logs', 'flow_drafts', 'flow_definitions', 'content_groups', 'media_files'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        $counts['active_triggers'] = DB::table('flow_triggers')->where('is_active', true)->count();
        $counts['webhooks']        = DB::table('flow_webhook_endpoints')->count();

        return $counts;
    }
}
