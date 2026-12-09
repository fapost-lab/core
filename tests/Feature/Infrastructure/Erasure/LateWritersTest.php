<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Channels\Models\Channel;
use App\Domains\Conversation\Contracts\ConversationStoreInterface;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\Enums\DeliveryStatus;
use App\Domains\Conversation\Enums\MessageContentType;
use App\Domains\Conversation\Enums\MessageDirection;
use App\Domains\Conversation\Enums\MessageOrigin;
use App\Domains\Conversation\Enums\MessageSenderType;
use App\Domains\Conversation\Jobs\FetchConversationMediaJob;
use App\Domains\Conversation\Jobs\PersistConversationMessageJob;
use App\Domains\Conversation\Models\Conversation;
use App\Domains\Media\Contracts\MediaIngestorInterface;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaFile;
use App\Domains\Media\Models\MediaFolder;
use App\Domains\Tenancy\Settings\TenantSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;

/**
 * A writer that was queued before its owner was deleted must leave nothing behind when it runs after the erasure:
 * the store refuses a message for a thread that is gone, the persist job drops such an entry without a retry or a
 * trace of its text, and the media fetch neither downloads for a missing message nor keeps a file it can no longer name.
 */
final class LateWritersTest extends ErasureTestCase
{
    private const string SECRET = 'a-private-sentence-9931';

    public function test_a_message_appended_to_a_thread_that_the_cascade_removed_leaves_nothing(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $contact   = $this->contact();
        $thread    = $this->thread($contact, $assistant, $channel);

        $store = $this->app->make(ConversationStoreInterface::class);
        $entry = $this->entry((string) $assistant->getKey(), (string) $contact->getKey(), (string) $channel->getKey());

        // The owner goes; the thread goes with it, as the foreign key does it.
        Channel::withoutEvents(fn () => $channel->delete());
        $this->assertNull(Conversation::query()->find($thread->getKey()));

        $this->assertNull($store->appendMessage((string) $thread->getKey(), $entry));
        $this->assertSame(0, DB::table('conversation_messages')->count());
    }

    public function test_a_message_for_a_live_thread_is_stored_with_its_aggregates(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $contact   = $this->contact();
        $thread    = $this->thread($contact, $assistant, $channel);

        $store = $this->app->make(ConversationStoreInterface::class);
        $id    = $store->appendMessage((string) $thread->getKey(), $this->entry((string) $assistant->getKey(), (string) $contact->getKey(), (string) $channel->getKey()));

        $this->assertNotNull($id);
        $this->assertSame(1, DB::table('conversation_messages')->count());
        $this->assertSame(1, (int) DB::table('conversations')->where('id', $thread->getKey())->value('message_count'));
    }

    public function test_persisting_after_the_owner_was_deleted_neither_throws_nor_writes_nor_logs_the_text(): void
    {
        Bus::fake();
        $this->tenantLogging();

        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $contact   = $this->contact();
        $entry     = $this->entry((string) $assistant->getKey(), (string) $contact->getKey(), (string) $channel->getKey());

        $contact->delete();

        Log::spy();

        $this->app->call([new PersistConversationMessageJob($entry), 'handle']);

        $this->assertSame(0, DB::table('conversation_messages')->count());
        $this->assertSame(0, DB::table('conversations')->count());
        Bus::assertNotDispatched(FetchConversationMediaJob::class);

        Log::shouldHaveReceived('info')->once()->withArgs(
            fn (string $message, array $context): bool => 'conversation.persist.owner_gone' === $message
                && (string) $channel->getKey() === $context['channel_id']
                && (string) $contact->getKey() === $context['contact_id']
                && ! str_contains(json_encode($context), self::SECRET),
        );
    }

    public function test_a_fetch_for_a_message_that_is_gone_downloads_nothing(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $before    = MediaFile::query()->count();

        $this->app->instance(MediaIngestorInterface::class, $this->ingestor(function (): MediaFile {
            $this->fail('Nothing may be downloaded for a message that no longer exists.');
        }));

        $this->runFetch((string) $channel->getKey(), (string) Str::uuid());

        $this->assertSame($before, MediaFile::query()->count());
    }

    public function test_a_file_downloaded_for_a_message_erased_meanwhile_is_deleted(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $contact   = $this->contact();
        $thread    = $this->thread($contact, $assistant, $channel);
        $messageId = $this->message($thread, [['provider_file_id' => 'AgAC', 'status' => 'pending']]);
        $created   = null;

        $this->app->instance(MediaIngestorInterface::class, $this->ingestor(function () use ($messageId, &$created): MediaFile {
            // The erasure takes the message while the file downloads.
            DB::table('conversation_messages')->where('id', $messageId)->delete();

            return $created = $this->mediaFile(MediaSource::Conversation);
        }));

        $this->runFetch((string) $channel->getKey(), $messageId);

        $this->assertNotNull($created);
        $this->assertNull(MediaFile::query()->withTrashed()->find($created->getKey()));
    }

    public function test_a_file_downloaded_for_a_live_message_is_kept_and_named_by_it(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $thread    = $this->thread($this->contact(), $assistant, $channel);
        $messageId = $this->message($thread, [['provider_file_id' => 'AgAC', 'status' => 'pending']]);
        $created   = null;

        $this->app->instance(MediaIngestorInterface::class, $this->ingestor(function () use (&$created): MediaFile {
            return $created = $this->mediaFile(MediaSource::Conversation);
        }));

        $this->runFetch((string) $channel->getKey(), $messageId);

        $this->assertNotNull(MediaFile::query()->find($created->getKey()));
        $this->assertStringContainsString((string) $created->getKey(), (string) DB::table('conversation_messages')->where('id', $messageId)->value('media'));
    }

    private function runFetch(string $channelId, string $messageId): void
    {
        $job = new FetchConversationMediaJob(
            tenantId: self::TENANT_ID,
            messageId: $messageId,
            channelId: $channelId,
            media: [['provider_file_id' => 'AgAC', 'kind' => 'photo', 'status' => 'pending']],
        );

        $this->app->call([$job, 'handle']);
    }

    /**
     * @param  callable(): MediaFile  $ingest
     */
    private function ingestor(callable $ingest): MediaIngestorInterface
    {
        return new class ($ingest) implements MediaIngestorInterface {
            public function ingestUpload(\Illuminate\Http\UploadedFile $file, MediaSource $source, ?MediaFolder $folder = null): MediaFile
            {
                throw new LogicException('Not used here.');
            }

            /** @param callable(): MediaFile $ingest */
            public function __construct(private $ingest)
            {
            }

            public function ingestFromChannel(
                Channel $channel,
                string $providerFileId,
                ?MediaFolder $folder = null,
                ?string $uploadedBy = null,
                MediaSource $source = MediaSource::InputNode,
                ?string $providerKind = null,
            ): MediaFile {
                return ($this->ingest)();
            }
        };
    }

    private function tenantLogging(): void
    {
        $settings                       = new TenantSettings();
        $settings->conversation_logging = true;
        $settings->save();
        $this->app->forgetScopedInstances();
    }

    private function entry(string $assistantId, string $contactId, string $channelId): MessageLogEntry
    {
        return new MessageLogEntry(
            tenantId: self::TENANT_ID,
            assistantId: $assistantId,
            contactId: $contactId,
            channelId: $channelId,
            platform: 'telegram',
            direction: MessageDirection::Inbound,
            senderType: MessageSenderType::Contact,
            contentType: MessageContentType::Text,
            text: self::SECRET,
            payload: [],
            media: [],
            providerMessageId: null,
            replyToProviderMessageId: null,
            origin: MessageOrigin::Flow,
            originRef: [],
            idempotencyKey: 'update-1',
            status: DeliveryStatus::Received,
            occurredAt: CarbonImmutable::now('UTC'),
        );
    }
}
