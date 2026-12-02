<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Audit\Contracts\AuditTrailInterface;
use App\Domains\Audit\DTOs\AuditRecord;
use App\Domains\Audit\Models\ActivityEntry;
use App\Domains\Contact\Contracts\ContactServiceInterface;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Models\FlowLog;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Models\FlowSessionHistoryEntry;
use App\Domains\Media\Enums\MediaSource;
use App\Infrastructure\Erasure\DataErasure;
use App\Infrastructure\Erasure\Enums\ErasureOwnerType;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * Deleting a contact through its service erases its conversations in every assistant and channel, the files in them,
 * its sessions and the contactless runs started by events about it — and nothing of anyone else's.
 */
final class ContactErasureTest extends OwnerErasureTestCase
{
    public function test_deleting_a_contact_erases_all_its_data_and_keeps_every_neighbours(): void
    {
        $assistantA = $this->assistant();
        $assistantB = $this->assistant();
        $channelA   = $this->channel($assistantA);
        $channelB   = $this->channel($assistantB);

        $contact = Contact::factory()->forTenant(self::TENANT_ID)->create([
            'external_id' => 'secret-handle-4417',
            'meta'        => ['first_name' => 'Zebediah', 'phone' => '+15550004417'],
        ]);
        $neighbour = $this->contact();

        $threadA = $this->thread($contact, $assistantA, $channelA);
        $threadB = $this->thread($contact, $assistantB, $channelB);
        $kept    = $this->thread($neighbour, $assistantA, $channelA);

        $shared    = $this->blobOnDisk();
        $own       = $this->fileOnDisk();
        $sharedOwn = $this->fileOnDisk(MediaSource::Conversation, $shared);
        $sharedNb  = $this->fileOnDisk(MediaSource::Conversation, $shared);
        $nbFile    = $this->fileOnDisk();
        $inputFile = $this->fileOnDisk(MediaSource::InputNode);

        $this->message($threadA, [['media_file_id' => (string) $own->getKey()]]);
        $this->message($threadB, [['media_file_id' => (string) $sharedOwn->getKey()]]);
        $this->message($threadB);
        $this->message($kept, [['media_file_id' => (string) $sharedNb->getKey()], ['media_file_id' => (string) $nbFile->getKey()]]);
        // A row of another tenant that happens to carry the contact's id is not this tenant's to erase.
        $foreignTenantMessage = $this->message($threadA, null, self::OTHER_TENANT_ID);
        $this->notification($threadA);
        $this->notification($threadB);
        $this->notification($kept);

        $session = $this->flowSession($contact, $assistantA, ['state' => ['photo' => [['media_file_id' => (string) $inputFile->getKey()]]]]);
        $this->trace($session);
        $neighbourSession = $this->flowSession($neighbour, $assistantA);
        $this->trace($neighbourSession);

        $about      = $this->flowSession(null, $assistantA, ['trigger_payload' => ['flow' => ['event' => ['contact_id' => (string) $contact->getKey()]]]]);
        $aboutOther = $this->flowSession(null, $assistantA, ['trigger_payload' => ['flow' => ['event' => ['contact_id' => (string) $neighbour->getKey()]]]]);
        $this->trace($about);
        $this->trace($aboutOther);

        $erasure = $this->deleteAndTakeErasure(fn () => $this->app->make(ContactServiceInterface::class)->delete($contact, null));
        $this->assertNull(Contact::query()->find($contact->getKey()));

        $done = $this->runUntilDone($erasure);

        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertSame(ErasureOwnerType::Contact, $done->owner_type);
        $this->assertSame((string) $contact->getKey(), $done->owner_id);
        $this->assertSame(3, $done->counts['messages']);
        $this->assertSame(2, $done->counts['notifications']);

        $this->assertSame(0, $this->messageCount((string) $contact->getKey()) - 1, 'Only the foreign tenant row stays.');
        $this->assertSame(1, DB::table('conversation_messages')->where('id', $foreignTenantMessage)->count());
        $this->assertSame(1, $this->messageCount((string) $neighbour->getKey()));
        $this->assertSame(1, DB::table('notifications')->count());

        $this->assertNull(FlowSession::query()->find($session->getKey()));
        $this->assertNull(FlowSession::query()->find($about->getKey()), 'A run started by an event about the contact goes.');
        $this->assertSame(0, FlowSessionHistoryEntry::query()->whereIn('session_id', [$session->getKey(), $about->getKey()])->count());
        $this->assertSame(0, FlowLog::query()->whereIn('session_id', [$session->getKey(), $about->getKey()])->count());
        $this->assertNotNull(FlowSession::query()->find($aboutOther->getKey()), 'A run about another contact stays.');
        $this->assertNotNull(FlowSession::query()->find($neighbourSession->getKey()));
        $this->assertSame(1, FlowSessionHistoryEntry::query()->where('session_id', $neighbourSession->getKey())->count());
        $this->assertSame(1, FlowLog::query()->where('session_id', $neighbourSession->getKey())->count());

        $this->assertFalse($this->rowExists($own));
        $this->assertFalse($this->bytesExist($own), 'A blob only the contact used is removed from the disk.');
        $this->assertFalse($this->rowExists($inputFile));
        $this->assertFalse($this->bytesExist($inputFile));
        $this->assertFalse($this->rowExists($sharedOwn));
        $this->assertTrue($this->rowExists($sharedNb));
        $this->assertTrue($this->bytesExist($sharedNb), 'A blob a neighbour still uses stays on the disk.');
        $this->assertTrue($this->rowExists($nbFile));
        $this->assertTrue($this->bytesExist($nbFile));

        $raw = (string) json_encode([
            DataErasure::query()->get()->map->getAttributes(),
            ActivityEntry::query()->get()->map->getAttributes(),
        ]);
        foreach (['secret-handle-4417', 'Zebediah', '+15550004417'] as $personal) {
            $this->assertStringNotContainsString($personal, $raw);
        }

        $entry = ActivityEntry::query()->where('description', 'contact.deleted')->sole();
        $this->assertSame((string) $contact->getKey(), $entry->subject_id);
    }

    public function test_the_erasure_records_who_asked_for_it(): void
    {
        $contact = $this->contact();

        $erasure = $this->deleteAndTakeErasure(fn () => $this->app->make(ContactServiceInterface::class)->delete($contact, self::TENANT_ID));

        $this->assertSame(self::TENANT_ID, $erasure->requested_by);
        $this->assertSame(ErasureStatus::Pending, $erasure->status);
    }

    /**
     * The job is dispatched `afterCommit`; the queue fake does not honour that, so what is asserted is the record.
     */
    public function test_a_deletion_that_rolls_back_leaves_no_erasure_record(): void
    {
        Queue::fake();

        $contact = $this->contact();
        $thread  = $this->thread($contact, $this->assistant(), $this->channel($this->assistant()));
        $this->message($thread);

        // The audit entry is written inside the service's transaction, between the erasure and the delete.
        $this->app->instance(AuditTrailInterface::class, new class () implements AuditTrailInterface {
            public function record(AuditRecord $record): void
            {
                throw new RuntimeException('The audit store is down.');
            }
        });

        try {
            $this->inTenant(fn () => $this->app->make(ContactServiceInterface::class)->delete($contact, null));
            $this->fail('The exception was expected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The audit store is down.', $exception->getMessage());
        }

        $this->assertNotNull(Contact::query()->find($contact->getKey()));
        $this->assertSame(0, DataErasure::query()->count());
        $this->assertSame(1, $this->messageCount((string) $contact->getKey()));
    }
}
