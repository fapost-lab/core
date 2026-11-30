<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Flow;

use App\Domains\Flow\Models\FlowLog;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Models\FlowSessionHistoryEntry;
use App\Domains\Flow\Retention\ErasedSessions;
use App\Domains\Flow\Retention\FlowSessionEraser;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Infrastructure\Erasure\ErasureTestCase;

/**
 * Erasing sessions removes the named sessions with their history and logs and names the files their state and history
 * carried; a neighbour's session, another tenant's and a session not named stay.
 */
final class FlowSessionEraserTest extends ErasureTestCase
{
    private FlowSessionEraser $eraser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eraser = $this->app->make(FlowSessionEraser::class);
    }

    public function test_the_named_sessions_go_with_their_history_and_logs_and_the_neighbour_stays(): void
    {
        $assistant = $this->assistant();
        $mine      = $this->flowSession($this->contact(), $assistant, ['state' => ['photo' => [['media_file_id' => $stateFile = (string) Str::uuid()]]]]);
        $neighbour = $this->flowSession($this->contact(), $this->assistant());

        $this->trace($mine, ['media_file_id' => $historyFile = (string) Str::uuid()]);
        $this->trace($neighbour, ['media_file_id' => (string) Str::uuid()]);

        $result = $this->eraser->erase(self::TENANT_ID, [(string) $mine->getKey()]);

        $this->assertSame(1, $result->sessions);
        $this->assertSame(1, $result->history);
        $this->assertSame(1, $result->logs);
        $this->assertEqualsCanonicalizing([$stateFile, $historyFile], $result->mediaFileIds);
        $this->assertNull(FlowSession::query()->find($mine->getKey()));
        $this->assertNotNull(FlowSession::query()->find($neighbour->getKey()));
        $this->assertSame(1, FlowSessionHistoryEntry::query()->where('session_id', $neighbour->getKey())->count());
        $this->assertSame(1, FlowLog::query()->where('session_id', $neighbour->getKey())->count());
        $this->assertSame(0, FlowLog::query()->where('session_id', $mine->getKey())->count());
    }

    public function test_an_empty_list_deletes_nothing_and_a_repeat_changes_nothing(): void
    {
        $session = $this->flowSession($this->contact(), $this->assistant());
        $this->trace($session);

        $this->assertEquals(ErasedSessions::none(), $this->eraser->erase(self::TENANT_ID, []));
        $this->assertNotNull(FlowSession::query()->find($session->getKey()));

        $this->assertSame(1, $this->eraser->erase(self::TENANT_ID, [(string) $session->getKey()])->sessions);
        $this->assertEquals(ErasedSessions::none(), $this->eraser->erase(self::TENANT_ID, [(string) $session->getKey()]));
    }

    public function test_a_session_of_another_tenant_is_not_erased_even_when_named(): void
    {
        $session = $this->flowSession($this->contact(), $this->assistant());

        $this->assertEquals(ErasedSessions::none(), $this->eraser->erase(self::OTHER_TENANT_ID, [(string) $session->getKey()]));
        $this->assertNotNull(FlowSession::query()->find($session->getKey()));
    }

    public function test_the_record_closure_runs_in_the_batch_s_transaction(): void
    {
        $session = $this->flowSession($this->contact(), $this->assistant());

        try {
            $this->eraser->erase(self::TENANT_ID, [(string) $session->getKey()], function (): void {
                throw new RuntimeException('the caller failed');
            });
            $this->fail('The failure must reach the caller.');
        } catch (RuntimeException) {
            // Rolled back with the batch.
        }

        $this->assertNotNull(FlowSession::query()->find($session->getKey()));
    }

    public function test_contactless_runs_started_by_an_event_about_the_contact_are_found_with_their_chain(): void
    {
        $assistant = $this->assistant();
        $contactId = (string) Str::uuid();

        $root  = $this->flowSession(null, $assistant, ['trigger_payload' => ['flow' => ['event' => ['contact_id' => $contactId, 'tag' => 'vip']]]]);
        $child = $this->flowSession(null, $assistant, ['parent_session_id' => $root->getKey(), 'parent_resume_node_id' => 'sub']);
        $other = $this->flowSession(null, $assistant, ['trigger_payload' => ['flow' => ['event' => ['contact_id' => (string) Str::uuid()]]]]);

        $ids = $this->eraser->contactlessRunIds(self::TENANT_ID, $contactId, 10);

        $this->assertEqualsCanonicalizing([(string) $root->getKey(), (string) $child->getKey()], $ids);
        $this->assertSame([], $this->eraser->contactlessRunIds(self::OTHER_TENANT_ID, $contactId, 10));
        $this->assertSame([], $this->eraser->contactlessRunIds(self::TENANT_ID, $contactId, 0));

        $this->eraser->erase(self::TENANT_ID, $ids);

        $this->assertNotNull(FlowSession::query()->find($other->getKey()));
        $this->assertSame([], $this->eraser->contactlessRunIds(self::TENANT_ID, $contactId, 10));
    }

    public function test_the_files_of_a_contact_s_sessions_are_read_before_the_contact_goes(): void
    {
        $contact = $this->contact();
        $session = $this->flowSession($contact, $this->assistant(), ['state' => ['a' => ['media_file_id' => $file = (string) Str::uuid()]]]);
        $this->flowSession($this->contact(), $this->assistant(), ['state' => ['a' => ['media_file_id' => (string) Str::uuid()]]]);
        $this->trace($session, ['not-a-file' => 'x']);

        $this->assertSame([$file], $this->eraser->mediaFileIdsOfContact(self::TENANT_ID, (string) $contact->getKey()));
    }
}
