<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Conversation\Contracts\ConversationEraserInterface;
use App\Domains\Conversation\DTO\ErasedMessages;
use App\Domains\Conversation\Store\Postgres\PostgresConversationEraser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The transcript eraser deletes only the rows of the contact or threads it is given, in the tenant it is given, and
 * names the media files they carried. The neighbour's rows — another contact, another thread, another tenant — stay.
 */
final class PostgresConversationEraserTest extends ErasureTestCase
{
    private ConversationEraserInterface $eraser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eraser = $this->app->make(ConversationEraserInterface::class);
    }

    public function test_the_port_is_bound_to_the_postgres_driver(): void
    {
        $this->assertInstanceOf(PostgresConversationEraser::class, $this->eraser);
    }

    public function test_a_contact_s_messages_go_and_a_neighbour_s_stay(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $mine      = $this->contact();
        $other     = $this->contact();
        $myThread  = $this->thread($mine, $assistant, $channel);
        $neighbour = $this->thread($other, $assistant, $channel);

        $fileId = (string) Str::uuid();
        $this->message($myThread, [['media_file_id' => $fileId, 'kind' => 'photo']]);
        $this->message($myThread);
        $kept = $this->message($neighbour, [['media_file_id' => (string) Str::uuid()]]);
        // The same contact id in another tenant is not this tenant's row.
        $foreign = $this->message($myThread, null, self::OTHER_TENANT_ID);

        $result = $this->eraser->deleteContactMessages(self::TENANT_ID, (string) $mine->getKey(), 100);

        $this->assertSame(2, $result->deleted);
        $this->assertSame([$fileId], $result->mediaFileIds);
        $this->assertFalse($result->lockTimedOut);
        $this->assertSame(1, $this->messageCount((string) $other->getKey()));
        $this->assertTrue(DB::table('conversation_messages')->where('id', $kept)->exists());
        $this->assertTrue(DB::table('conversation_messages')->where('id', $foreign)->exists());
    }

    public function test_a_batch_deletes_at_most_the_limit_and_the_next_one_goes_on(): void
    {
        $assistant = $this->assistant();
        $contact   = $this->contact();
        $thread    = $this->thread($contact, $assistant, $this->channel($assistant));

        foreach (range(1, 5) as $ignored) {
            $this->message($thread);
        }

        $this->assertSame(2, $this->eraser->deleteContactMessages(self::TENANT_ID, (string) $contact->getKey(), 2)->deleted);
        $this->assertSame(3, $this->messageCount((string) $contact->getKey()));
        $this->assertSame(3, $this->eraser->deleteContactMessages(self::TENANT_ID, (string) $contact->getKey(), 10)->deleted);
        $this->assertSame(0, $this->eraser->deleteContactMessages(self::TENANT_ID, (string) $contact->getKey(), 10)->deleted);
    }

    public function test_threads_messages_go_by_the_thread_ids_given_and_no_others(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $contact   = $this->contact();
        $other     = $this->contact();
        $first     = $this->thread($contact, $assistant, $channel);
        $second    = $this->thread($other, $assistant, $channel);
        $neighbour = $this->thread($this->contact(), $assistant, $channel);

        $this->message($first);
        $this->message($second, [['media_file_id' => $id = (string) Str::uuid()]]);
        $this->message($neighbour);

        $result = $this->eraser->deleteThreadMessages(self::TENANT_ID, [(string) $first->getKey(), (string) $second->getKey()], 100);

        $this->assertSame(2, $result->deleted);
        $this->assertSame([$id], $result->mediaFileIds);
        $this->assertSame(1, $this->messageCount(conversationId: (string) $neighbour->getKey()));
        $this->assertSame(1, DB::table('conversation_messages')->count());
    }

    public function test_an_empty_list_or_a_zero_limit_deletes_nothing(): void
    {
        $assistant = $this->assistant();
        $thread    = $this->thread($this->contact(), $assistant, $this->channel($assistant));
        $this->message($thread);
        $this->notification($thread);

        $this->assertSame(0, $this->eraser->deleteThreadMessages(self::TENANT_ID, [], 100)->deleted);
        $this->assertSame(0, $this->eraser->deleteThreadNotifications([]));
        $this->assertSame(0, $this->eraser->deleteContactMessages(self::TENANT_ID, (string) $thread->contact_id, 0)->deleted);

        $this->assertSame(1, DB::table('conversation_messages')->count());
        $this->assertSame(1, DB::table('notifications')->count());
    }

    public function test_the_media_is_reported_in_the_same_transaction_as_the_delete(): void
    {
        $assistant = $this->assistant();
        $contact   = $this->contact();
        $thread    = $this->thread($contact, $assistant, $this->channel($assistant));
        $this->message($thread, [['media_file_id' => (string) Str::uuid()]]);

        $levels = [];

        try {
            $this->eraser->deleteContactMessages(self::TENANT_ID, (string) $contact->getKey(), 10, function (ErasedMessages $erased) use (&$levels): void {
                $levels[] = DB::transactionLevel();

                throw new RuntimeException('the caller failed');
            });
            $this->fail('The caller failure must reach the caller.');
        } catch (RuntimeException) {
            // The failure rolled the batch back with it.
        }

        $this->assertNotEmpty($levels);
        $this->assertSame(1, $this->messageCount((string) $contact->getKey()), 'A failed record rolls the delete back.');
    }

    public function test_notifications_of_the_threads_go_and_others_stay(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $mine      = $this->thread($this->contact(), $assistant, $channel);
        $other     = $this->thread($this->contact(), $assistant, $channel);

        $this->notification($mine);
        $this->notification($mine);
        $kept = $this->notification($other);

        $this->assertSame(2, $this->eraser->deleteThreadNotifications([(string) $mine->getKey()]));
        $this->assertSame([$kept], DB::table('notifications')->pluck('id')->all());
    }
}
