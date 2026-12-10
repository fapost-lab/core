<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure;

use App\Domains\Conversation\Contracts\ConversationEraserInterface;
use App\Domains\Flow\Retention\AssistantFlowEraser;
use App\Domains\Flow\Retention\OrphanedFlowFinder;
use App\Domains\Flow\Retention\OrphanedSessionFinder;
use App\Domains\Grouping\Retention\ContentGroupEraser;
use App\Infrastructure\Erasure\Enums\ErasureOwnerType;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\Jobs\EraseOwnerDataJob;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The orphan sweep of one tenant: counts what earlier deletions of contacts, assistants and channels left behind, and
 * begins its erasure. Must run inside the tenant (the caller switched to it).
 *
 * {@see self::count()} reads and writes nothing. {@see self::begin()} takes the tenant's lock, returns the sweep
 * already under way if there is one, and otherwise — in one transaction — takes every flow of a deleted assistant out
 * of service (its triggers off, its schedules out of the registry, its webhook addresses gone, its runs not yet
 * started cancelled, so no schedule creates new orphans) and records an `orphans` erasure that the job then leads like
 * any other, from `collect`. The record's owner id is the tenant's: it holds no other data about whom was deleted.
 */
final readonly class OrphanSweep
{
    private const int FLOW_BATCH = 500;

    private const int LOCK_SECONDS = 30;

    public function __construct(
        private ConnectionResolverInterface $database,
        private ConversationEraserInterface $conversations,
        private OrphanedSessionFinder $sessions,
        private OrphanedFlowFinder $flows,
        private AssistantFlowEraser $flowEraser,
        private ContentGroupEraser $groups,
        private CacheFactory $cache,
        private LoggerInterface $logger,
    ) {
    }

    public function count(string $tenantId): OrphanCounts
    {
        $started = microtime(true);

        $threads       = 0;
        $messages      = 0;
        $withMedia     = 0;
        $notifications = 0;
        $cursor        = null;

        do {
            $page   = $this->conversations->orphanedThreadIds($tenantId, $cursor, 1000);
            $cursor = $page->cursor;
            $count  = $this->conversations->countThreadMessages($tenantId, $page->ids);

            $threads += count($page->ids);
            $messages += $count->messages;
            $withMedia += $count->withMedia;
        } while (null !== $cursor);

        $after = null;

        do {
            $page  = $this->conversations->orphanedNotificationThreadIds(1000, $after);
            $after = $page->cursor;
            $notifications += $this->conversations->countThreadNotifications($page->ids);
        } while (null !== $after);

        $sessions = $this->sessions->count($tenantId);

        $counts = new OrphanCounts(
            threads: $threads,
            messages: $messages,
            messagesWithMedia: $withMedia,
            notifications: $notifications,
            sessionsWithContact: $sessions->withContact,
            sessionsOfDeletedFlows: $sessions->ofDeletedFlows,
            runsOfDeletedContacts: $sessions->ofDeletedContacts,
            descendants: $sessions->descendants,
            history: $sessions->history,
            logs: $sessions->logs,
            ambiguousKept: $sessions->ambiguousKept,
            notFinishedSkipped: $sessions->notFinishedSkipped,
            flowsOfDeletedAssistants: $this->flows->countFlows($tenantId),
            activeTriggersOfDeletedAssistants: $this->flows->countActiveTriggers($tenantId),
            groupsOfDeletedAssistants: $this->groups->countOrphans($tenantId),
            ambiguousTriggersKept: $this->flows->countAmbiguousTriggers($tenantId),
            seconds: round(microtime(true) - $started, 2),
        );

        $this->logger->info('erasure.orphans.counted', ['tenant_id' => $tenantId, ...$counts->toArray()]);

        return $counts;
    }

    /**
     * Begins the sweep, or returns the one under way (any record of the tenant's `orphans` that is not done).
     */
    public function begin(string $tenantId): DataErasure
    {
        $connection = $this->database->connection();
        $pgsql      = 'pgsql' === $connection->getDriverName();
        $lock       = $pgsql ? null : $this->cache->store()->lock('erasure:orphans:' . $tenantId, self::LOCK_SECONDS);

        $lock?->block(self::LOCK_SECONDS);

        try {
            $erasure = $connection->transaction(function () use ($connection, $pgsql, $tenantId): DataErasure {
                if ($pgsql) {
                    $connection->statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['erasure:orphans:' . $tenantId]);
                }

                $existing = DataErasure::query()
                    ->where('tenant_id', $tenantId)
                    ->where('owner_type', ErasureOwnerType::Orphans->value)
                    ->where('status', '!=', ErasureStatus::Done->value)
                    ->orderBy('requested_at')
                    ->first();

                if (null !== $existing) {
                    return $existing;
                }

                $this->stopFlowsOfDeletedAssistants($tenantId);

                $erasure = DataErasure::query()->create([
                    'tenant_id'    => $tenantId,
                    'owner_type'   => ErasureOwnerType::Orphans,
                    'owner_id'     => $tenantId,
                    'requested_by' => null,
                    'requested_at' => CarbonImmutable::now(),
                    'status'       => ErasureStatus::Pending,
                    'counts'       => ['messages' => 0, 'media_files' => 0, 'sessions' => 0, 'history' => 0, 'logs' => 0, 'notifications' => 0, 'flows' => 0, 'flow_versions' => 0],
                    'attempts'     => 0,
                ]);

                $this->logger->info('erasure.orphans.begun', ['tenant_id' => $tenantId, 'erasure_id' => $erasure->getKey()]);

                EraseOwnerDataJob::dispatch($tenantId, (string) $erasure->getKey())->afterCommit();

                return $erasure;
            });
        } finally {
            $lock?->release();
        }

        return $erasure;
    }

    /**
     * Every flow of a deleted assistant, a batch at a time: from this commit none of their triggers fires.
     */
    private function stopFlowsOfDeletedAssistants(string $tenantId): void
    {
        $after = null;

        do {
            $ids   = $this->flows->nextFlowIds($tenantId, $after, self::FLOW_BATCH);
            $after = [] === $ids ? null : (string) end($ids);

            $this->flowEraser->stopFlows($tenantId, $ids);
        } while (self::FLOW_BATCH === count($ids));
    }
}
