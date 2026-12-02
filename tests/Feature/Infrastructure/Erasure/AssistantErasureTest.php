<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Assistant\Services\StaffAssistantService;
use App\Domains\Audit\Models\ActivityEntry;
use App\Domains\Channels\Models\Channel;
use App\Domains\Flow\Models\FlowLog;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Models\FlowSessionHistoryEntry;
use App\Domains\Media\Enums\MediaSource;
use App\Infrastructure\Erasure\DataErasure;
use App\Infrastructure\Erasure\Enums\ErasureOwnerType;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use Illuminate\Support\Facades\DB;

/**
 * Deleting an assistant through its service erases its conversations, files, sessions (contactless runs included),
 * history and logs, and starts one erasure for all of it: the channels the model deletes on the way start none.
 */
final class AssistantErasureTest extends OwnerErasureTestCase
{
    public function test_deleting_an_assistant_erases_its_data_and_keeps_every_neighbours(): void
    {
        $assistant = $this->assistant();
        $neighbour = $this->assistant();
        $channelA  = $this->channel($assistant);
        $channelB  = $this->channel($assistant);
        $channelN  = $this->channel($neighbour);

        $contact = $this->contact();

        $threadA = $this->thread($contact, $assistant, $channelA);
        $threadB = $this->thread($this->contact(), $assistant, $channelB);
        $kept    = $this->thread($contact, $neighbour, $channelN);

        $shared    = $this->blobOnDisk();
        $own       = $this->fileOnDisk();
        $sharedOwn = $this->fileOnDisk(MediaSource::Conversation, $shared);
        $sharedNb  = $this->fileOnDisk(MediaSource::Conversation, $shared);
        $nbFile    = $this->fileOnDisk();
        $inputFile = $this->fileOnDisk(MediaSource::InputNode);

        $this->message($threadA, [['media_file_id' => (string) $own->getKey()]]);
        $this->message($threadB, [['media_file_id' => (string) $sharedOwn->getKey()]]);
        $this->message($kept, [['media_file_id' => (string) $sharedNb->getKey()], ['media_file_id' => (string) $nbFile->getKey()]]);
        $this->notification($threadA);
        $this->notification($threadB);
        $this->notification($kept);

        $session     = $this->flowSession($contact, $assistant, ['state' => ['photo' => [['media_file_id' => (string) $inputFile->getKey()]]]]);
        $contactless = $this->flowSession(null, $assistant);
        $this->trace($session);
        $this->trace($contactless);
        $neighbourSession = $this->flowSession($contact, $neighbour);
        $this->trace($neighbourSession);
        $neighbourRun = $this->flowSession(null, $neighbour);

        $erasure = $this->deleteAndTakeErasure(fn () => $this->app->make(StaffAssistantService::class)->delete($assistant, self::TENANT_ID));

        $this->assertNull(Assistant::query()->find($assistant->getKey()));
        $this->assertSame(0, Channel::query()->where('assistant_id', $assistant->getKey())->count());
        $this->assertSame(1, DataErasure::query()->count(), 'The channels deleted with the assistant start no erasures of their own.');

        $done = $this->runUntilDone($erasure);

        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertSame(ErasureOwnerType::Assistant, $done->owner_type);
        $this->assertSame((string) $assistant->getKey(), $done->owner_id);
        $this->assertSame(self::TENANT_ID, $done->requested_by);
        $this->assertSame(2, $done->counts['messages']);
        $this->assertSame(2, $done->counts['notifications']);
        $this->assertSame(2, $done->counts['sessions']);

        $this->assertSame(0, DB::table('conversation_messages')->where('assistant_id', $assistant->getKey())->count());
        $this->assertSame(1, DB::table('conversation_messages')->where('assistant_id', $neighbour->getKey())->count());
        $this->assertSame(1, DB::table('notifications')->count());

        $this->assertNull(FlowSession::query()->find($session->getKey()));
        $this->assertNull(FlowSession::query()->find($contactless->getKey()), 'A contactless run of the assistant goes too.');
        $this->assertSame(0, FlowSessionHistoryEntry::query()->whereIn('session_id', [$session->getKey(), $contactless->getKey()])->count());
        $this->assertSame(0, FlowLog::query()->whereIn('session_id', [$session->getKey(), $contactless->getKey()])->count());
        $this->assertNotNull(FlowSession::query()->find($neighbourSession->getKey()));
        $this->assertNotNull(FlowSession::query()->find($neighbourRun->getKey()));
        $this->assertSame(1, FlowSessionHistoryEntry::query()->where('session_id', $neighbourSession->getKey())->count());
        $this->assertSame(1, FlowLog::query()->where('session_id', $neighbourSession->getKey())->count());

        $this->assertFalse($this->rowExists($own));
        $this->assertFalse($this->bytesExist($own));
        $this->assertFalse($this->rowExists($inputFile));
        $this->assertFalse($this->bytesExist($inputFile));
        $this->assertFalse($this->rowExists($sharedOwn));
        $this->assertTrue($this->bytesExist($sharedNb), 'A blob a neighbour still uses stays on the disk.');
        $this->assertTrue($this->rowExists($nbFile));
        $this->assertTrue($this->bytesExist($nbFile));

        $entry = ActivityEntry::query()->where('description', 'assistant.deleted')->sole();
        $this->assertSame((string) $assistant->getKey(), $entry->subject_id);
    }
}
