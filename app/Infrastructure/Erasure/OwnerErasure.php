<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure;

use App\Domains\Flow\Retention\AssistantFlowEraser;
use App\Domains\Flow\Retention\FlowSessionEraser;
use App\Domains\Media\Support\MediaFileIdScanner;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Infrastructure\Erasure\Contracts\OwnerErasureInterface;
use App\Infrastructure\Erasure\Enums\ErasureOwnerType;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\Enums\ErasureTargetKind;
use App\Infrastructure\Erasure\Jobs\EraseOwnerDataJob;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use LogicException;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Records the erasure of a deleted owner's data and takes the snapshot it works from, inside the caller's transaction.
 *
 * The owner's row is locked first: the job that persists a message inserts a thread with a foreign key to the owner,
 * which holds a share lock on it, so the deletion waits for that insert to commit and the snapshot sees the thread.
 * What the snapshot holds depends on the owner (see {@see self::snapshot()}); the owner's own `delete()` follows in
 * the caller, and the job is queued only when the transaction commits — a rolled-back deletion leaves no record and
 * no job. The snapshot and the log hold ids and counts only.
 */
final readonly class OwnerErasure implements OwnerErasureInterface
{
    private const array OWNER_TABLES = [
        'contact'   => 'contacts',
        'assistant' => 'assistants',
        'channel'   => 'channels',
    ];

    public function __construct(
        private ConnectionResolverInterface $database,
        private TenantContextInterface $tenantContext,
        private FlowSessionEraser $sessions,
        private AssistantFlowEraser $flows,
        private LoggerInterface $logger,
    ) {
    }

    public function begin(ErasureOwner $owner, ?string $staffUserId): string
    {
        $connection = $this->database->connection();

        if ($connection->transactionLevel() < 1) {
            throw new LogicException('An erasure begins inside the transaction that deletes the owner.');
        }

        if (ErasureOwnerType::Orphans === $owner->type) {
            throw new LogicException('An orphan sweep has no owner row; it is begun by OrphanSweep.');
        }

        $tenantId = $this->tenantContext->get()->getId();

        $locked = $connection->table(self::OWNER_TABLES[$owner->type->value])
            ->where('id', $owner->id)
            ->where('tenant_id', $tenantId)
            ->lockForUpdate()
            ->value('id');

        if (null === $locked) {
            throw new RuntimeException('The owner to erase does not exist in this tenant.');
        }

        $erasure = DataErasure::query()->create([
            'tenant_id'    => $tenantId,
            'owner_type'   => $owner->type,
            'owner_id'     => $owner->id,
            'requested_by' => $staffUserId,
            'requested_at' => CarbonImmutable::now(),
            'status'       => ErasureStatus::Pending,
            'counts'       => ['messages' => 0, 'media_files' => 0, 'sessions' => 0, 'history' => 0, 'logs' => 0, 'notifications' => 0, 'flows' => 0, 'flow_versions' => 0],
            'attempts'     => 0,
        ]);

        $snapshot = $this->snapshot($connection, $erasure, $owner, $tenantId);

        $this->logger->info('erasure.started', [
            'tenant_id'  => $tenantId,
            'erasure_id' => $erasure->getKey(),
            'owner_type' => $owner->type->value,
            'owner_id'   => $owner->id,
            'snapshot'   => array_map('count', $snapshot),
        ]);

        EraseOwnerDataJob::dispatch($tenantId, (string) $erasure->getKey())->afterCommit();

        return (string) $erasure->getKey();
    }

    /**
     * What the job needs that the deletion is about to remove:
     *
     * - a contact: the ids of its threads (their operator notifications) and the files its input-node answers named in
     *   its sessions' state and history and in the contact's own attributes (a contact variable) — the sessions go with the contact, and with them the only mention of the files — and
     *   the files it uploaded for form file fields, from its `form_uploads` rows (claimed or not), which go with the contact too.
     *   Its messages are found by the contact's id, so they need no snapshot;
     * - an assistant: the ids of its threads and of all its sessions, contactless runs included (they would be left
     *   with no assistant and be lost), the files uploaded for its forms (`form_uploads`), and the ids of its flows — which are taken out of service here, in the
     *   deleting transaction ({@see AssistantFlowEraser::stop()}), so none of its triggers fires after the commit;
     * - a channel: the ids of its threads.
     *
     * @return array<string, list<string>>
     */
    private function snapshot(ConnectionInterface $connection, DataErasure $erasure, ErasureOwner $owner, string $tenantId): array
    {
        $threadColumn = match ($owner->type) {
            ErasureOwnerType::Contact   => 'contact_id',
            ErasureOwnerType::Assistant => 'assistant_id',
            ErasureOwnerType::Channel   => 'channel_id',
            ErasureOwnerType::Orphans   => throw new LogicException('An orphan sweep has no owner row; it is begun by OrphanSweep.'),
        };

        /** @var list<string> $threads */
        $threads = $connection->table('conversations')
            ->where('tenant_id', $tenantId)
            ->where($threadColumn, $owner->id)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        $sessions = [];
        $media    = [];
        $flows    = [];

        if (ErasureOwnerType::Assistant === $owner->type) {
            // Triggers first: switching them off waits for a schedule claim in flight, so the run it created is
            // committed before the sessions are read and is in the snapshot (as FlowDraftService::delete orders it).
            $flows = $this->flows->stop($tenantId, $owner->id);

            /** @var list<string> $sessions */
            $sessions = $connection->table('flow_sessions')
                ->where('tenant_id', $tenantId)
                ->where('assistant_id', $owner->id)
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();
        }

        if (ErasureOwnerType::Assistant === $owner->type) {
            // The files contacts uploaded for the assistant's forms: the forms (and their `form_uploads` rows) go with the
            // assistant, and these rows are the only anchor of the files, so they are read before the deletion.
            $media = $connection->table('form_uploads')
                ->where('tenant_id', $tenantId)
                ->whereIn('form_id', $connection->table('forms')->where('tenant_id', $tenantId)->where('assistant_id', $owner->id)->select('id'))
                ->pluck('media_file_id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();
        }

        if (ErasureOwnerType::Contact === $owner->type) {
            $attributes = $connection->table('contacts')
                ->where('tenant_id', $tenantId)
                ->where('id', $owner->id)
                ->value('attributes');

            // The files the contact uploaded for a form's file field, claimed or not: the contact's deletion removes their
            // `form_uploads` rows (foreign key), the only anchor of the files, and this runs before it.
            $formFiles = $connection->table('form_uploads')
                ->where('tenant_id', $tenantId)
                ->where('contact_id', $owner->id)
                ->pluck('media_file_id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            $media = array_values(array_unique([
                ...$this->sessions->mediaFileIdsOfContact($tenantId, $owner->id),
                ...MediaFileIdScanner::fromJson($attributes),
                ...$formFiles,
            ]));
        }

        foreach ([
            ErasureTargetKind::Conversation->value => $threads,
            ErasureTargetKind::Session->value      => $sessions,
            ErasureTargetKind::MediaFile->value    => $media,
            ErasureTargetKind::Flow->value         => $flows,
        ] as $kind => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $connection->table('data_erasure_targets')->insertOrIgnore(array_map(
                    static fn (string $id): array => ['erasure_id' => $erasure->getKey(), 'kind' => $kind, 'target_id' => $id],
                    $chunk,
                ));
            }
        }

        return ['threads' => $threads, 'sessions' => $sessions, 'media_files' => $media, 'flows' => $flows];
    }
}
