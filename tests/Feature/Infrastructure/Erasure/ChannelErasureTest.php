<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Audit\Models\ActivityEntry;
use App\Domains\Channels\Models\Channel;
use App\Domains\Channels\Services\AssistantChannelService;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Models\FlowSessionHistoryEntry;
use App\Domains\Media\Enums\MediaSource;
use App\Infrastructure\Erasure\Enums\ErasureOwnerType;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a channel through its service erases the conversations of its threads and the files in them; the same
 * contact's conversations in the assistant's other channels, and its sessions, are not the channel's.
 */
final class ChannelErasureTest extends OwnerErasureTestCase
{
    public function test_deleting_a_channel_erases_its_threads_only(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $sibling   = $this->channel($assistant);
        $other     = $this->channel($this->assistant());

        $contact   = $this->contact();
        $neighbour = $this->contact();

        $threadHere    = $this->thread($contact, $assistant, $channel);
        $neighbourHere = $this->thread($neighbour, $assistant, $channel);
        $threadSibling = $this->thread($contact, $assistant, $sibling);
        $threadOther   = $this->thread($neighbour, $assistant, $other);

        $shared  = $this->blobOnDisk();
        $own     = $this->fileOnDisk();
        $here    = $this->fileOnDisk(MediaSource::Conversation, $shared);
        $sibFile = $this->fileOnDisk(MediaSource::Conversation, $shared);
        $kept    = $this->fileOnDisk();

        $this->message($threadHere, [['media_file_id' => (string) $own->getKey()], ['media_file_id' => (string) $here->getKey()]]);
        $this->message($neighbourHere);
        $this->message($threadSibling, [['media_file_id' => (string) $sibFile->getKey()]]);
        $this->message($threadOther, [['media_file_id' => (string) $kept->getKey()]]);
        $this->notification($threadHere);
        $this->notification($neighbourHere);
        $this->notification($threadSibling);

        $session = $this->flowSession($contact, $assistant);
        $this->trace($session);
        $contactless = $this->flowSession(null, $assistant);

        $erasure = $this->deleteAndTakeErasure(fn () => $this->app->make(AssistantChannelService::class)->delete($channel, self::TENANT_ID));
        $this->assertNull(Channel::query()->find($channel->getKey()));

        $done = $this->runUntilDone($erasure);

        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertSame(ErasureOwnerType::Channel, $done->owner_type);
        $this->assertSame((string) $channel->getKey(), $done->owner_id);
        $this->assertSame(self::TENANT_ID, $done->requested_by);
        $this->assertSame(2, $done->counts['messages']);
        $this->assertSame(2, $done->counts['notifications']);

        $this->assertSame(0, DB::table('conversation_messages')->where('channel_id', $channel->getKey())->count());
        $this->assertSame(1, $this->messageCount((string) $contact->getKey()), 'The same contact\'s messages in the other channel stay.');
        $this->assertSame(1, DB::table('conversation_messages')->where('channel_id', $sibling->getKey())->count());
        $this->assertSame(1, DB::table('conversation_messages')->where('channel_id', $other->getKey())->count());
        $this->assertSame(1, DB::table('notifications')->count());

        $this->assertFalse($this->rowExists($own));
        $this->assertFalse($this->bytesExist($own));
        $this->assertFalse($this->rowExists($here));
        $this->assertTrue($this->bytesExist($sibFile), 'A blob the sibling channel\'s file still uses stays on the disk.');
        $this->assertTrue($this->rowExists($sibFile));
        $this->assertTrue($this->rowExists($kept));
        $this->assertTrue($this->bytesExist($kept));

        $this->assertNotNull(FlowSession::query()->find($session->getKey()), 'A session belongs to the contact and the assistant, not the channel.');
        $this->assertSame(1, FlowSessionHistoryEntry::query()->where('session_id', $session->getKey())->count());
        $this->assertNotNull(FlowSession::query()->find($contactless->getKey()));

        $entry = ActivityEntry::query()->where('description', 'channel.deleted')->sole();
        $this->assertSame((string) $channel->getKey(), $entry->subject_id);
    }
}
