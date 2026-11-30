<?php

declare(strict_types=1);

namespace App\Domains\Flow\Retention;

use App\Domains\Flow\Enums\FlowRunKind;
use App\Domains\Media\Support\MediaFileIdScanner;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Erases flow sessions that belong to a deleted owner: their history, their logs and the sessions themselves, in one
 * transaction a batch, and names the media files their state and history point at (a file an input node received).
 *
 * The caller names the sessions, from the snapshot an erasure took when the owner was deleted or from
 * {@see self::contactlessRunIds()}; every id is checked again against the tenant before anything goes, and an empty
 * list deletes nothing. A re-run of the same batch finds nothing left and changes nothing. Questions asked by the
 * sessions go with them through their foreign key; a child of a deleted session keeps its row, parentless.
 */
final readonly class FlowSessionEraser
{
    /** Deeper than a subflow chain can be (ADR-11 allows three levels). */
    private const int MAX_CHAIN_DEPTH = AutomationRunPruner::MAX_CHAIN_DEPTH;

    private const int CHUNK = 200;

    public function __construct(
        private ConnectionResolverInterface $database,
    ) {
    }

    /**
     * @param  list<string>  $sessionIds
     * @param  (Closure(ErasedSessions): void)|null  $withinTransaction  called inside the batch's transaction after the delete
     */
    public function erase(string $tenantId, array $sessionIds, ?Closure $withinTransaction = null): ErasedSessions
    {
        if ([] === $sessionIds) {
            return ErasedSessions::none();
        }

        $connection = $this->connection();

        return $connection->transaction(function () use ($connection, $tenantId, $sessionIds, $withinTransaction): ErasedSessions {
            /** @var list<string> $owned */
            $owned = $connection->table('flow_sessions')
                ->where('tenant_id', $tenantId)
                ->whereIn('id', array_values($sessionIds))
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            if ([] === $owned) {
                return ErasedSessions::none();
            }

            $mediaFileIds = $this->mediaFileIds($tenantId, $owned);

            $history  = $connection->table('flow_session_history')->where('tenant_id', $tenantId)->whereIn('session_id', $owned)->delete();
            $logs     = $connection->table('flow_logs')->whereIn('session_id', $owned)->delete();
            $sessions = $connection->table('flow_sessions')->where('tenant_id', $tenantId)->whereIn('id', $owned)->delete();

            $result = new ErasedSessions($sessions, $history, $logs, $mediaFileIds);

            if (null !== $withinTransaction) {
                $withinTransaction($result);
            }

            return $result;
        });
    }

    /**
     * The next contactless automation runs started by an event about the contact — the root runs whose trigger payload
     * names it (`flow.event.contact_id`, as `core.contact.*` and `operator_request_timed_out` carry it), with every
     * session below them. A run found is deleted whole and not found again; `$limit` counts roots.
     *
     * @return list<string>
     */
    public function contactlessRunIds(string $tenantId, string $contactId, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $connection = $this->connection();

        /** @var list<string> $roots */
        $roots = $connection->table('flow_sessions')
            ->where('tenant_id', $tenantId)
            ->where('run_kind', FlowRunKind::Automation->value)
            ->whereNull('contact_id')
            ->whereNull('parent_session_id')
            ->where('trigger_payload->flow->event->contact_id', $contactId)
            ->limit($limit)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        $all      = $roots;
        $frontier = $roots;

        for ($depth = 0; $depth <= self::MAX_CHAIN_DEPTH && [] !== $frontier; ++$depth) {
            /** @var list<string> $children */
            $children = $connection->table('flow_sessions')
                ->where('tenant_id', $tenantId)
                ->whereIn('parent_session_id', $frontier)
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            $all      = [...$all, ...$children];
            $frontier = $children;
        }

        return $all;
    }

    /**
     * The files received by input nodes in the sessions of one contact. Read before the contact is deleted, while the
     * sessions are still there: deleting it removes them with their history.
     *
     * @return list<string>
     */
    public function mediaFileIdsOfContact(string $tenantId, string $contactId): array
    {
        /** @var list<string> $sessionIds */
        $sessionIds = $this->connection()->table('flow_sessions')
            ->where('tenant_id', $tenantId)
            ->where('contact_id', $contactId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        return $this->mediaFileIds($tenantId, $sessionIds);
    }

    /**
     * @param  list<string>  $sessionIds
     *
     * @return list<string>
     */
    private function mediaFileIds(string $tenantId, array $sessionIds): array
    {
        $found      = [];
        $connection = $this->connection();

        foreach (array_chunk($sessionIds, self::CHUNK) as $chunk) {
            foreach ($connection->table('flow_sessions')->where('tenant_id', $tenantId)->whereIn('id', $chunk)->pluck('state') as $state) {
                foreach (MediaFileIdScanner::fromJson($state) as $id) {
                    $found[$id] = true;
                }
            }

            $connection->table('flow_session_history')
                ->where('tenant_id', $tenantId)
                ->whereIn('session_id', $chunk)
                ->whereNotNull('new_value')
                ->select(['id', 'new_value'])
                ->chunkById(500, function ($rows) use (&$found): void {
                    foreach ($rows as $row) {
                        foreach (MediaFileIdScanner::fromJson($row->new_value) as $id) {
                            $found[$id] = true;
                        }
                    }
                }, 'id');
        }

        return array_keys($found);
    }

    private function connection(): ConnectionInterface
    {
        // Resolved on every call: the default connection follows the tenant switch of the running job.
        return $this->database->connection();
    }
}
