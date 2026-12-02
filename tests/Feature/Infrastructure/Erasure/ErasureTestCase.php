<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\Contact;
use App\Domains\Conversation\Models\Conversation;
use App\Domains\Flow\Enums\FlowRunKind;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowLog;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Models\FlowSessionHistoryEntry;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaBlob;
use App\Domains\Media\Models\MediaFile;
use Carbon\CarbonImmutable;
use Fapost\Foundation\Media\Enums\MediaKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\FeatureTestCase;

/**
 * Builds the rows an erasure test needs: owners, threads with messages, sessions with history and logs, media files.
 * Everything is created straight in the tenant's tables (the owners' services are not involved), so a test sets up an
 * owner and a neighbour and looks only at what the erasure removed.
 */
abstract class ErasureTestCase extends FeatureTestCase
{
    protected const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    protected const string OTHER_TENANT_ID = '00000000-0000-0000-0000-0000000000ff';

    private ?FlowDefinition $definition = null;

    protected function contact(): Contact
    {
        return Contact::factory()->forTenant(self::TENANT_ID)->create();
    }

    protected function assistant(): Assistant
    {
        return Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
    }

    protected function channel(Assistant $assistant): Channel
    {
        return Channel::withoutEvents(fn (): Channel => Channel::factory()->create([
            'assistant_id' => $assistant->getKey(),
            'tenant_id'    => self::TENANT_ID,
        ]));
    }

    protected function thread(Contact $contact, Assistant $assistant, Channel $channel): Conversation
    {
        return Conversation::query()->create([
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $assistant->getKey(),
            'contact_id'   => $contact->getKey(),
            'channel_id'   => $channel->getKey(),
            'platform'     => 'telegram',
        ]);
    }

    /**
     * @param  list<array<string, mixed>>|null  $media
     */
    protected function message(Conversation $thread, ?array $media = null, ?string $tenantId = null): string
    {
        $id = (string) Str::uuid();

        DB::table('conversation_messages')->insert([
            'id'              => $id,
            'tenant_id'       => $tenantId ?? self::TENANT_ID,
            'conversation_id' => $thread->getKey(),
            'contact_id'      => $thread->contact_id,
            'assistant_id'    => $thread->assistant_id,
            'channel_id'      => $thread->channel_id,
            'direction'       => 'inbound',
            'sender_type'     => 'contact',
            'content_type'    => 'text',
            'text'            => 'hello',
            'media'           => null === $media ? null : json_encode($media),
            'status'          => 'delivered',
            'origin'          => 'flow',
            'created_at'      => CarbonImmutable::now()->format('Y-m-d H:i:sP'),
        ]);

        return $id;
    }

    protected function messageCount(?string $contactId = null, ?string $conversationId = null): int
    {
        return DB::table('conversation_messages')
            ->when(null !== $contactId, fn ($query) => $query->where('contact_id', $contactId))
            ->when(null !== $conversationId, fn ($query) => $query->where('conversation_id', $conversationId))
            ->count();
    }

    protected function notification(Conversation $thread): string
    {
        $id = (string) Str::uuid();

        DB::table('notifications')->insert([
            'id'              => $id,
            'type'            => 'conversation.message',
            'notifiable_type' => 'staff',
            'notifiable_id'   => (string) Str::uuid(),
            'data'            => json_encode(['conversation_id' => $thread->getKey(), 'contact' => 'Someone']),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return $id;
    }

    protected function mediaFile(MediaSource $source = MediaSource::Conversation, ?MediaBlob $blob = null): MediaFile
    {
        $blob ??= MediaBlob::query()->create([
            'tenant_id'    => self::TENANT_ID,
            'content_hash' => hash('sha256', (string) Str::uuid()),
            'storage_path' => 'tenants/test/media/' . Str::uuid() . '.jpg',
            'storage_disk' => 'local',
            'size'         => 10,
            'mime_type'    => 'image/jpeg',
        ]);

        return MediaFile::query()->create([
            'tenant_id' => self::TENANT_ID,
            'blob_id'   => $blob->id,
            'name'      => 'file.jpg',
            'kind'      => MediaKind::Image,
            'metadata'  => [],
            'source'    => $source,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function flowSession(?Contact $contact, ?Assistant $assistant, array $attributes = []): FlowSession
    {
        $this->definition ??= FlowDefinition::query()->create([
            'tenant_id' => self::TENANT_ID,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Erasure',
            'nodes'     => [['id' => 'end', 'type' => 'end', 'version' => 1, 'config' => ['status' => 'success']]],
            'edges'     => [],
            'is_active' => true,
        ]);

        return FlowSession::query()->create([
            'tenant_id'          => self::TENANT_ID,
            'assistant_id'       => $assistant?->getKey(),
            'contact_id'         => $contact?->getKey(),
            'flow_definition_id' => $this->definition->getKey(),
            'flow_version'       => 1,
            'status'             => FlowSessionStatus::Active,
            'run_kind'           => null === $contact ? FlowRunKind::Automation : FlowRunKind::Conversation,
            'state'              => [],
            ...$attributes,
        ]);
    }

    /**
     * A session with a history entry and a log, as a run leaves them.
     *
     * @param  array<string, mixed>  $newValue
     */
    protected function trace(FlowSession $session, array $newValue = []): void
    {
        FlowSessionHistoryEntry::query()->create([
            'tenant_id'  => $session->tenant_id,
            'session_id' => $session->getKey(),
            'node_id'    => 'input',
            'event_type' => 'state_change',
            'path'       => 'flow.answer',
            'new_value'  => $newValue,
            'created_at' => now(),
        ]);

        FlowLog::query()->create([
            'session_id'   => $session->getKey(),
            'node_id'      => 'end',
            'node_type'    => 'end',
            'node_version' => 1,
            'status'       => 'terminal',
            'created_at'   => now(),
        ]);
    }
}
