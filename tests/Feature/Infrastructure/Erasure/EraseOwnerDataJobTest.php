<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Models\FlowLog;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Models\FlowSessionHistoryEntry;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaBlob;
use App\Domains\Media\Models\MediaFile;
use App\Domains\Media\Models\MediaFileReference;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Infrastructure\Erasure\Contracts\OwnerErasureInterface;
use App\Infrastructure\Erasure\DataErasure;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\ErasureOwner;
use App\Infrastructure\Erasure\Jobs\EraseOwnerDataJob;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The erasure job removes a deleted owner's data in segments, keeps every neighbour's, and can be stopped, repeated and
 * resumed without erasing twice or losing its place. Data is built straight in the tables; the erasure is begun the way
 * an owner's delete does it, inside a transaction and before the owner's `delete()`.
 */
final class EraseOwnerDataJobTest extends ErasureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'erasure.settle_delay_minutes'   => 0,
            'erasure.segment_budget_seconds' => 40,
        ]);
    }

    public function test_a_contact_s_data_is_erased_and_a_neighbour_s_is_not(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $contact   = $this->contact();
        $neighbour = $this->contact();

        $threadA = $this->thread($contact, $assistant, $channel);
        $threadB = $this->thread($contact, $this->assistant(), $this->channel($assistant));
        $kept    = $this->thread($neighbour, $assistant, $channel);

        $received      = $this->mediaFile(MediaSource::Conversation);
        $inputted      = $this->mediaFile(MediaSource::InputNode);
        $uploaded      = $this->mediaFile(MediaSource::Upload);
        $used          = $this->mediaFile(MediaSource::Conversation);
        $neighbourFile = $this->mediaFile(MediaSource::Conversation);

        MediaFileReference::query()->create(['media_file_id' => $used->getKey(), 'reference_type' => 'flow_definition', 'reference_id' => (string) Str::uuid(), 'snapshot' => []]);

        $this->message($threadA, [['media_file_id' => (string) $received->getKey()], ['media_file_id' => (string) $uploaded->getKey()]]);
        $this->message($threadB, [['media_file_id' => (string) $used->getKey()]]);
        $this->message($threadB);
        $this->message($kept, [['media_file_id' => (string) $neighbourFile->getKey()]]);
        $this->notification($threadA);
        $this->notification($threadB);
        $this->notification($kept);

        $conversationSession = $this->flowSession($contact, $assistant, ['state' => ['photo' => [['media_file_id' => (string) $inputted->getKey()]]]]);
        $this->trace($conversationSession);
        $neighbourSession = $this->flowSession($neighbour, $assistant);
        $this->trace($neighbourSession);

        $event = ['flow' => ['event' => ['contact_id' => (string) $contact->getKey()]]];
        $run   = $this->flowSession(null, $assistant, ['trigger_payload' => $event]);
        $this->trace($run);
        $strangerRun = $this->flowSession(null, $assistant, ['trigger_payload' => ['flow' => ['event' => ['contact_id' => (string) $neighbour->getKey()]]]]);

        $erasure = $this->beginAndDelete(ErasureOwner::contact((string) $contact->getKey()), fn () => $contact->delete());

        $this->assertSame(ErasureStatus::Pending, $erasure->fresh()->status);
        $this->runUntilDone($erasure);

        $done = $erasure->fresh();
        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertNotNull($done->finished_at);
        $this->assertSame(0, DB::table('data_erasure_targets')->count());
        $this->assertSame(3, $done->counts['messages']);
        $this->assertSame(2, $done->counts['notifications']);
        $this->assertSame(1, $done->counts['sessions'], 'The contact\'s own session cascaded with it; the job erases its contactless run and nothing more.');
        $this->assertSame(0, $this->messageCount((string) $contact->getKey()));
        $this->assertSame(1, $this->messageCount((string) $neighbour->getKey()));
        $this->assertSame(1, DB::table('notifications')->count());
        $this->assertNull(FlowSession::query()->find($run->getKey()));
        $this->assertNotNull(FlowSession::query()->find($strangerRun->getKey()));
        $this->assertNotNull(FlowSession::query()->find($neighbourSession->getKey()));
        $this->assertSame(1, FlowSessionHistoryEntry::query()->where('session_id', $neighbourSession->getKey())->count());

        $this->assertNull(MediaFile::query()->withTrashed()->find($received->getKey()), 'A received file goes.');
        $this->assertNull(MediaFile::query()->withTrashed()->find($inputted->getKey()), 'An input-node file named by the contact\'s session goes.');
        $this->assertNotNull(MediaFile::query()->find($uploaded->getKey()), 'An upload is never erased, whoever sent its id.');
        $this->assertNotNull(MediaFile::query()->find($used->getKey()), 'A file a flow refers to stays.');
        $this->assertNotNull(MediaFile::query()->find($neighbourFile->getKey()));
    }

    public function test_an_assistant_s_threads_and_all_its_sessions_are_erased(): void
    {
        $assistant = $this->assistant();
        $other     = $this->assistant();
        $channel   = $this->channel($assistant);
        $contact   = $this->contact();
        $mine      = $this->thread($contact, $assistant, $channel);
        $theirs    = $this->thread($contact, $other, $this->channel($other));

        $file = $this->mediaFile(MediaSource::Conversation);
        $this->message($mine, [['media_file_id' => (string) $file->getKey()]]);
        $this->message($mine);
        $this->message($theirs);
        $this->notification($mine);

        $conversation = $this->flowSession($contact, $assistant);
        $contactless  = $this->flowSession(null, $assistant);
        $this->trace($conversation);
        $this->trace($contactless);
        $theirSession = $this->flowSession($contact, $other);
        $this->trace($theirSession);

        $erasure = $this->beginAndDelete(ErasureOwner::assistant((string) $assistant->getKey()), function () use ($assistant): void {
            // The cascade through the model's events would reach the webhook registry's Redis; the foreign keys do the same.
            Channel::query()->where('assistant_id', $assistant->getKey())->toBase()->delete();
            Assistant::withoutEvents(fn () => $assistant->delete());
        });

        $this->assertNull(FlowSession::query()->find($contactless->getKey())?->assistant_id, 'Without a snapshot the run would be orphaned.');

        $this->runUntilDone($erasure);

        $done = $erasure->fresh();
        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertSame(2, $done->counts['messages']);
        $this->assertSame(2, $done->counts['sessions']);
        $this->assertNull(FlowSession::query()->find($conversation->getKey()));
        $this->assertNull(FlowSession::query()->find($contactless->getKey()));
        $this->assertNotNull(FlowSession::query()->find($theirSession->getKey()));
        $this->assertSame(1, FlowLog::query()->where('session_id', $theirSession->getKey())->count());
        $this->assertSame(1, $this->messageCount((string) $contact->getKey()));
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertNull(MediaFile::query()->withTrashed()->find($file->getKey()));
        $this->assertNotNull(Contact::query()->find($contact->getKey()));
    }

    public function test_a_channel_s_threads_are_erased_and_its_assistant_s_other_data_stays(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $sibling   = $this->channel($assistant);
        $contact   = $this->contact();
        $mine      = $this->thread($contact, $assistant, $channel);
        $theirs    = $this->thread($contact, $assistant, $sibling);
        $this->message($mine);
        $this->message($theirs);
        $session = $this->flowSession($contact, $assistant);
        $this->trace($session);

        $erasure = $this->beginAndDelete(ErasureOwner::channel((string) $channel->getKey()), fn () => Channel::withoutEvents(fn () => $channel->delete()));
        $this->runUntilDone($erasure);

        $this->assertSame(ErasureStatus::Done, $erasure->fresh()->status);
        $this->assertSame(1, $erasure->fresh()->counts['messages']);
        $this->assertSame(1, DB::table('conversation_messages')->count());
        $this->assertSame(0, $this->messageCount(conversationId: (string) $mine->getKey()));
        $this->assertNotNull(FlowSession::query()->find($session->getKey()));
        $this->assertNotNull(Channel::query()->find($sibling->getKey()));
        $this->assertNotNull(Assistant::query()->find($assistant->getKey()));
    }

    public function test_a_small_budget_stops_the_segment_and_the_next_one_goes_on_from_the_saved_position(): void
    {
        config(['erasure.segment_budget_seconds' => 0, 'erasure.message_batch' => 2, 'erasure.thread_batch' => 1]);

        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $threads   = [];

        foreach (range(1, 3) as $ignored) {
            $threads[] = $thread = $this->thread($this->contact(), $assistant, $channel);

            foreach (range(1, 3) as $n) {
                $this->message($thread);
            }
        }

        $erasure = $this->beginAndDelete(ErasureOwner::channel((string) $channel->getKey()), fn () => Channel::withoutEvents(fn () => $channel->delete()));

        Queue::fake();
        $this->handle($erasure);

        $partial = $erasure->fresh();
        $this->assertSame(ErasureStatus::Running, $partial->status);
        $this->assertSame('messages', $partial->step);
        $this->assertSame(2, $partial->counts['messages'], 'Exactly one batch ran in a segment with no budget.');
        $this->assertNull($partial->lease_until, 'The lease is given back.');
        Queue::assertPushed(EraseOwnerDataJob::class, 1);

        $segments = 1;

        while (ErasureStatus::Done !== $erasure->fresh()->status && $segments < 60) {
            Queue::fake();
            $this->handle($erasure);
            ++$segments;
        }

        $done = $erasure->fresh();
        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertSame(9, $done->counts['messages']);
        $this->assertSame(0, DB::table('conversation_messages')->count());
        $this->assertGreaterThan(3, $segments);
    }

    public function test_repeating_a_segment_from_an_old_position_changes_no_result_and_no_count(): void
    {
        config(['erasure.message_batch' => 2, 'erasure.thread_batch' => 1]);

        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $first     = $this->thread($this->contact(), $assistant, $channel);
        $second    = $this->thread($this->contact(), $assistant, $channel);
        $neighbour = $this->thread($this->contact(), $assistant, $this->channel($assistant));

        foreach ([$first, $first, $first, $second, $second, $neighbour] as $thread) {
            $this->message($thread);
        }

        $erasure = $this->beginAndDelete(ErasureOwner::channel((string) $channel->getKey()), fn () => Channel::withoutEvents(fn () => $channel->delete()));
        $this->runUntilDone($erasure);

        $counts = $erasure->fresh()->counts;
        $this->assertSame(5, $counts['messages']);

        // A worker died after the work but before its position was saved: the same segment is led again from the start.
        $erasure->forceFill(['status' => ErasureStatus::Running, 'step' => 'messages', 'cursor' => null, 'finished_at' => null])->save();
        DB::table('data_erasure_targets')->insertOrIgnore([
            ['erasure_id' => $erasure->getKey(), 'kind' => 'conversation', 'target_id' => (string) $first->getKey()],
            ['erasure_id' => $erasure->getKey(), 'kind' => 'conversation', 'target_id' => (string) $second->getKey()],
        ]);

        $this->runUntilDone($erasure);

        $again = $erasure->fresh();
        $this->assertSame(ErasureStatus::Done, $again->status);
        $this->assertSame($counts, $again->counts, 'Nothing was left to delete, so nothing is counted again.');
        $this->assertSame(1, DB::table('conversation_messages')->count());
        $this->assertSame(1, $this->messageCount(conversationId: (string) $neighbour->getKey()));
    }

    public function test_a_file_in_the_contact_s_own_attributes_goes_with_it_even_with_no_history_and_a_neighbour_s_stays(): void
    {
        $contact   = $this->contact();
        $neighbour = $this->contact();
        $mine      = $this->mediaFile(MediaSource::InputNode);
        $theirs    = $this->mediaFile(MediaSource::InputNode);

        $contact->forceFill(['attributes' => ['photo' => [['media_file_id' => (string) $mine->getKey()]]]])->save();
        $neighbour->forceFill(['attributes' => ['photo' => [['media_file_id' => (string) $theirs->getKey()]]]])->save();

        $this->assertSame(0, FlowSessionHistoryEntry::query()->count());

        $erasure = $this->beginAndDelete(ErasureOwner::contact((string) $contact->getKey()), fn () => $contact->delete());
        $this->runUntilDone($erasure);

        $this->assertNull(MediaFile::query()->withTrashed()->find($mine->getKey()));
        $this->assertNull(MediaBlob::query()->find($mine->blob_id), 'The file\'s own blob goes with it.');
        $this->assertNotNull(MediaFile::query()->find($theirs->getKey()));
        $this->assertNotNull(MediaBlob::query()->find($theirs->blob_id));
        $this->assertSame(1, $erasure->fresh()->counts['media_files']);
    }

    public function test_an_assistant_erasure_keeps_a_file_a_surviving_contact_still_names(): void
    {
        $assistant = $this->assistant();
        $contact   = $this->contact();
        $kept      = $this->mediaFile(MediaSource::InputNode);
        $gone      = $this->mediaFile(MediaSource::InputNode);

        $contact->forceFill(['attributes' => ['photo' => [['media_file_id' => (string) $kept->getKey()]]]])->save();

        $session = $this->flowSession($contact, $assistant);
        $this->trace($session, ['media_file_id' => (string) $kept->getKey()]);
        $this->trace($session, ['media_file_id' => (string) $gone->getKey()]);

        $erasure = $this->beginAndDelete(ErasureOwner::assistant((string) $assistant->getKey()), fn () => Assistant::withoutEvents(fn () => $assistant->delete()));
        $this->runUntilDone($erasure);

        $this->assertNotNull(MediaFile::query()->find($kept->getKey()), 'The contact still names it.');
        $this->assertNull(MediaFile::query()->withTrashed()->find($gone->getKey()));
        $this->assertNull(FlowSession::query()->find($session->getKey()));
    }

    public function test_the_closing_pass_also_removes_a_contactless_run_that_appeared_after_the_first_pass(): void
    {
        config(['erasure.settle_delay_minutes' => 10]);

        $assistant = $this->assistant();
        $contact   = $this->contact();
        $erasure   = $this->beginAndDelete(ErasureOwner::contact((string) $contact->getKey()), fn () => $contact->delete());

        for ($segment = 0; $segment < 20 && ErasureStatus::Settling !== $erasure->fresh()->status; ++$segment) {
            Queue::fake();
            $this->handle($erasure);
        }

        $this->assertSame(ErasureStatus::Settling, $erasure->fresh()->status);

        $late = $this->flowSession(null, $assistant, ['trigger_payload' => ['flow' => ['event' => ['contact_id' => (string) $contact->getKey()]]]]);
        $this->trace($late);
        $erasure->forceFill(['settle_after' => now()->subSecond()])->save();

        $this->runUntilDone($erasure);

        $this->assertSame(ErasureStatus::Done, $erasure->fresh()->status);
        $this->assertNull(FlowSession::query()->find($late->getKey()));
    }

    public function test_the_lease_is_above_the_job_timeout_and_below_the_redis_retry_after(): void
    {
        $this->assertGreaterThan(60, config('erasure.lease_seconds'));
        $this->assertLessThan(90, config('erasure.lease_seconds'));
    }

    public function test_the_job_exits_when_another_worker_holds_the_lease(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $this->message($this->thread($this->contact(), $assistant, $channel));

        $erasure = $this->beginAndDelete(ErasureOwner::channel((string) $channel->getKey()), fn () => Channel::withoutEvents(fn () => $channel->delete()));
        $erasure->forceFill(['lease_until' => now()->addMinute()])->save();

        Queue::fake();
        $this->handle($erasure);

        $held = $erasure->fresh();
        $this->assertSame(ErasureStatus::Pending, $held->status);
        $this->assertSame(0, $held->counts['messages']);
        $this->assertSame(1, DB::table('conversation_messages')->count());
        $this->assertNotNull($held->lease_until, 'The other worker\'s lease is left alone.');
        Queue::assertNothingPushed();

        $erasure->forceFill(['lease_until' => now()->subSecond()])->save();
        $this->handle($erasure);

        $this->assertSame(0, DB::table('conversation_messages')->count(), 'An expired lease is taken over.');
    }

    public function test_a_failed_erasure_is_queued_again_by_resume_and_finishes(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $this->message($this->thread($this->contact(), $assistant, $channel));

        $erasure = $this->beginAndDelete(ErasureOwner::channel((string) $channel->getKey()), fn () => Channel::withoutEvents(fn () => $channel->delete()));

        $this->inTenant(fn () => (new EraseOwnerDataJob(self::TENANT_ID, (string) $erasure->getKey()))->failed(new RuntimeException('a SQL message that quotes a phone number')));

        $failed = $erasure->fresh();
        $this->assertSame(ErasureStatus::Failed, $failed->status);
        $this->assertSame(1, $failed->attempts);
        $this->assertSame(RuntimeException::class, $failed->last_error);

        Queue::fake();
        $this->artisan('erasures:resume')->assertSuccessful();
        Queue::assertPushed(EraseOwnerDataJob::class, fn (EraseOwnerDataJob $job): bool => (string) $erasure->getKey() === $job->erasureId && 'data.erasure' === $job->queue);

        $this->runUntilDone($erasure);

        $this->assertSame(ErasureStatus::Done, $erasure->fresh()->status);
        $this->assertSame(0, DB::table('conversation_messages')->count());
    }

    public function test_resume_leaves_alone_a_young_erasure_a_finished_one_and_one_that_gave_up_unless_asked_by_id(): void
    {
        $young  = $this->plainErasure(ErasureStatus::Running, now());
        $idle   = $this->plainErasure(ErasureStatus::Running, now()->subHour());
        $done   = $this->plainErasure(ErasureStatus::Done, now()->subHour());
        $gaveUp = $this->plainErasure(ErasureStatus::Failed, now()->subHour(), attempts: 10);

        Queue::fake();
        $this->artisan('erasures:resume --tenant=main')->assertSuccessful();

        Queue::assertPushed(EraseOwnerDataJob::class, 1);
        Queue::assertPushed(EraseOwnerDataJob::class, fn (EraseOwnerDataJob $job): bool => (string) $idle->getKey() === $job->erasureId);

        Queue::fake();
        $this->artisan('erasures:resume', ['--tenant' => 'main', '--id' => (string) $gaveUp->getKey()])->assertSuccessful();
        Queue::assertPushed(EraseOwnerDataJob::class, fn (EraseOwnerDataJob $job): bool => (string) $gaveUp->getKey() === $job->erasureId);

        $this->assertNotNull($young);
        $this->assertNotNull($done);
    }

    public function test_status_lists_the_erasures_without_anything_but_ids_and_numbers(): void
    {
        $erasure = $this->plainErasure(ErasureStatus::Failed, now(), attempts: 2);

        $this->artisan('erasures:status --tenant=main')
            ->expectsOutputToContain('1 erasure(s)')
            ->expectsOutputToContain((string) $erasure->getKey())
            ->assertSuccessful();
    }

    public function test_a_tenant_that_is_gone_ends_the_job_quietly(): void
    {
        Queue::fake();

        $job = new EraseOwnerDataJob((string) Str::uuid(), (string) Str::uuid());
        $this->app->call([$job, 'handle']);

        Queue::assertNothingPushed();
    }

    public function test_on_the_sync_connection_a_real_dispatch_runs_to_done_without_waiting_for_the_settle_delay(): void
    {
        config(['queue.default' => 'sync', 'erasure.settle_delay_minutes' => 10]);

        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $mine      = $this->thread($this->contact(), $assistant, $channel);
        $kept      = $this->thread($this->contact(), $assistant, $this->channel($assistant));
        $this->message($mine);
        $this->message($kept);

        // A delayed dispatch runs at once on the sync driver; a closing pass that waited would queue itself forever.
        $this->inTenant(function () use ($channel): void {
            DB::transaction(function () use ($channel): void {
                $this->app->make(OwnerErasureInterface::class)->begin(ErasureOwner::channel((string) $channel->getKey()), null);
                Channel::withoutEvents(fn () => $channel->delete());
            });
        });

        $erasure = DataErasure::query()->where('owner_id', $channel->getKey())->firstOrFail();

        $this->assertSame(ErasureStatus::Done, $erasure->status);
        $this->assertSame(0, $this->messageCount(conversationId: (string) $mine->getKey()));
        $this->assertSame(1, $this->messageCount(conversationId: (string) $kept->getKey()));
    }

    public function test_the_job_is_queued_on_its_own_queue_and_is_unique_per_erasure(): void
    {
        $job = new EraseOwnerDataJob(self::TENANT_ID, 'erasure-1');

        $this->assertSame('data.erasure', $job->queue);
        $this->assertSame('erasure-1', $job->uniqueId());
        $this->assertSame(60, $job->timeout);
        $this->assertSame(3, $job->tries);
        $this->assertSame([30, 120], $job->backoff());
        $this->assertContains('data.erasure', config('horizon.defaults.low.queue'));
    }

    public function test_beginning_for_a_missing_owner_is_refused(): void
    {
        $this->inTenant(function (): void {
            $service = $this->app->make(OwnerErasureInterface::class);

            try {
                $service->begin(ErasureOwner::contact((string) Str::uuid()), null);
                $this->fail('A missing owner must be refused.');
            } catch (RuntimeException) {
                $this->assertSame(0, DataErasure::query()->count());
            }
        });
    }

    public function test_a_rolled_back_deletion_leaves_no_record_and_the_job_waits_for_the_commit(): void
    {
        Queue::fake();
        $contact = $this->contact();

        try {
            $this->inTenant(fn () => DB::transaction(function () use ($contact): void {
                $this->app->make(OwnerErasureInterface::class)->begin(ErasureOwner::contact((string) $contact->getKey()), null);

                throw new RuntimeException('the delete failed');
            }));
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame(0, DataErasure::query()->count());
        $this->assertSame(0, DB::table('data_erasure_targets')->count());

        // The fake queue ignores the commit; the real one holds an `afterCommit` job back, so a rollback drops it.
        Queue::assertPushed(EraseOwnerDataJob::class, fn (EraseOwnerDataJob $job): bool => true === $job->afterCommit);
    }

    /**
     * Begins the erasure and deletes the owner in one transaction, as an owner's delete does, with the job queued after.
     *
     * @param  Closure(): mixed  $delete
     */
    private function beginAndDelete(ErasureOwner $owner, Closure $delete): DataErasure
    {
        Queue::fake();

        /** @var DataErasure $erasure */
        $erasure = $this->inTenant(fn (): DataErasure => DB::transaction(function () use ($owner, $delete): DataErasure {
            $erasureId = $this->app->make(OwnerErasureInterface::class)->begin($owner, null);
            $delete();

            return DataErasure::query()->findOrFail($erasureId);
        }));

        Queue::assertPushed(EraseOwnerDataJob::class, 1);

        return $erasure;
    }

    private function handle(DataErasure $erasure): void
    {
        $this->app->call([new EraseOwnerDataJob(self::TENANT_ID, (string) $erasure->getKey()), 'handle']);
    }

    private function runUntilDone(DataErasure $erasure): void
    {
        for ($segment = 0; $segment < 100; ++$segment) {
            Queue::fake();
            $this->handle($erasure);

            if ([] === Queue::pushed(EraseOwnerDataJob::class)->all()) {
                return;
            }
        }

        $this->fail('The erasure did not finish in 100 segments.');
    }

    private function plainErasure(ErasureStatus $status, DateTimeInterface $updatedAt, int $attempts = 0): DataErasure
    {
        $erasure = DataErasure::query()->create([
            'tenant_id'    => self::TENANT_ID,
            'owner_type'   => 'channel',
            'owner_id'     => (string) Str::uuid(),
            'requested_at' => now(),
            'status'       => $status,
            'attempts'     => $attempts,
        ]);

        DB::table('data_erasures')->where('id', $erasure->getKey())->update(['updated_at' => $updatedAt]);

        return $erasure;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     *
     * @return T
     */
    private function inTenant(Closure $callback): mixed
    {
        $tenant = $this->app->make(TenantRepositoryInterface::class)->getById(self::TENANT_ID);

        return $this->app->make(TenantSwitcher::class)->runForTenant($tenant, $callback);
    }
}
