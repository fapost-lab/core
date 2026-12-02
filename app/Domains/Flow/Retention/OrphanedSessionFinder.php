<?php

declare(strict_types=1);

namespace App\Domains\Flow\Retention;

use App\Domains\Flow\Enums\FlowRunKind;
use App\Domains\Flow\Enums\FlowSessionStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

/**
 * Finds the sessions a deleted owner left behind before its deletion erased them (see {@see OrphanedSessionRule}).
 * Writes nothing; the sessions it names are erased by {@see FlowSessionEraser}.
 *
 * Rules apply to root sessions only (`parent_session_id IS NULL`): a child inherits its parent's assistant, so a
 * child whose flow belongs to a deleted assistant under a live or ambiguous root must never be picked on its own. A
 * child is erased only through its root, with the whole chain, to the depth of {@see AutomationRunPruner::MAX_CHAIN_DEPTH}.
 *
 * A root is left for a later run while it or a session below it is not in a final status and was updated within the
 * last day: a schedule of a deleted assistant may still be running it, and erasing a run in the middle of a segment
 * is not safe. One idle for a day is erased (a wait for input that nobody can answer). A contactless root with no
 * assistant that is not provably a deleted assistant's (its flow has no draft, or the draft's assistant is alive) is
 * ambiguous: it is never named, only counted.
 */
final readonly class OrphanedSessionFinder
{
    private const int MAX_CHAIN_DEPTH = AutomationRunPruner::MAX_CHAIN_DEPTH;

    private const int COUNT_BATCH = 200;

    /** How long a run that is not in a final status must have been idle to be erased, in hours. */
    private const int IDLE_HOURS = 24;

    public function __construct(
        private ConnectionResolverInterface $database,
    ) {
    }

    /**
     * The next roots of a rule after `$after` (by id), `$limit` of them scanned, with their descendants.
     */
    public function nextIds(string $tenantId, OrphanedSessionRule $rule, ?string $after, int $limit): OrphanedSessionBatch
    {
        if ($limit < 1) {
            return new OrphanedSessionBatch([], [], 0, null);
        }

        $query = $this->candidates($tenantId, $rule)->orderBy('s.id')->limit($limit);

        if (null !== $after && '' !== $after) {
            $query->where('s.id', '>', $after);
        }

        $candidates = $query->get(['s.id', 's.status', 's.updated_at', 's.trigger_payload'])->all();
        $cursor     = count($candidates) < $limit ? null : mb_strtolower((string) end($candidates)->id);

        if (OrphanedSessionRule::DeletedContactRun === $rule) {
            $candidates = $this->ofMissingContacts($candidates);
        }

        $chains     = $this->chains($tenantId, $candidates);
        $ids        = [];
        $rootIds    = [];
        $unfinished = 0;
        $cutoff     = CarbonImmutable::now()->subHours(self::IDLE_HOURS);

        foreach ($chains as $chain) {
            if ($this->stillRunning($chain, $cutoff)) {
                ++$unfinished;

                continue;
            }

            $rootIds[] = $chain[0]['id'];

            foreach ($chain as $member) {
                $ids[] = $member['id'];
            }
        }

        return new OrphanedSessionBatch($ids, $rootIds, $unfinished, $cursor);
    }

    /**
     * What a sweep would erase, walked in batches; a root matched by two rules is counted once.
     */
    public function count(string $tenantId): OrphanedSessionCounts
    {
        $seen        = [];
        $roots       = [];
        $descendants = 0;
        $skipped     = 0;
        $history     = 0;
        $logs        = 0;

        foreach (OrphanedSessionRule::cases() as $rule) {
            $roots[$rule->value] = 0;
            $after               = null;

            do {
                $batch = $this->nextIds($tenantId, $rule, $after, self::COUNT_BATCH);
                $after = $batch->cursor;
                $skipped += $batch->notFinished;
                $fresh    = array_values(array_filter($batch->ids, static fn (string $id): bool => ! isset($seen[$id])));
                $newRoots = array_filter($batch->rootIds, static fn (string $id): bool => ! isset($seen[$id]));

                if ([] === $fresh) {
                    continue;
                }

                foreach ($fresh as $id) {
                    $seen[$id] = true;
                }

                $roots[$rule->value] += count($newRoots);
                $descendants += count($fresh) - count($newRoots);

                foreach (array_chunk($fresh, self::COUNT_BATCH) as $chunk) {
                    $history += $this->connection()->table('flow_session_history')->where('tenant_id', $tenantId)->whereIn('session_id', $chunk)->count();
                    $logs += $this->connection()->table('flow_logs')->whereIn('session_id', $chunk)->count();
                }
            } while (null !== $after);
        }

        return new OrphanedSessionCounts(
            $roots[OrphanedSessionRule::Contact->value],
            $roots[OrphanedSessionRule::DeletedFlow->value],
            $roots[OrphanedSessionRule::DeletedContactRun->value],
            $descendants,
            $history,
            $logs,
            $this->countAmbiguous($tenantId),
            $skipped,
        );
    }

    /**
     * Of the sessions a snapshot names, the ones that may be erased now, checked again at delete time: not claimed by
     * a segment (`segment_id` null), in a final status or idle for a day, with no session below them (whatever the
     * snapshot says) that is not the same. A session left out is picked up by a later sweep.
     *
     * @param  list<string>  $ids
     *
     * @return list<string>
     */
    public function stillErasable(string $tenantId, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $cutoff = CarbonImmutable::now()->subHours(self::IDLE_HOURS);
        $rows   = [];

        foreach (array_chunk($ids, self::COUNT_BATCH) as $chunk) {
            foreach ($this->connection()->table('flow_sessions')->where('tenant_id', $tenantId)->whereIn('id', $chunk)->get(['id', 'status', 'segment_id', 'updated_at']) as $row) {
                $rows[mb_strtolower((string) $row->id)] = $row;
            }
        }

        $bad      = [];
        $originOf = [];
        $frontier = [];

        foreach ($rows as $id => $row) {
            $originOf[$id] = $id;
            $frontier[]    = $id;

            if (! $this->settled($row, $cutoff)) {
                $bad[$id] = true;
            }
        }

        for ($depth = 0; $depth <= self::MAX_CHAIN_DEPTH && [] !== $frontier; ++$depth) {
            $next = [];

            foreach (array_chunk($frontier, self::COUNT_BATCH) as $chunk) {
                $children = $this->connection()->table('flow_sessions')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('parent_session_id', $chunk)
                    ->get(['id', 'parent_session_id', 'status', 'segment_id', 'updated_at']);

                foreach ($children as $child) {
                    $id     = mb_strtolower((string) $child->id);
                    $origin = $originOf[mb_strtolower((string) $child->parent_session_id)];

                    $originOf[$id] = $origin;
                    $next[]        = $id;

                    if (! $this->settled($child, $cutoff)) {
                        $bad[$origin] = true;
                    }
                }
            }

            $frontier = $next;
        }

        return array_values(array_filter($ids, static fn (string $id): bool => isset($rows[mb_strtolower($id)]) && ! isset($bad[mb_strtolower($id)])));
    }

    /**
     * Contactless root sessions with no assistant that are not provably a deleted assistant's: their flow has no draft,
     * or its draft names an assistant that is alive. Never erased.
     */
    public function countAmbiguous(string $tenantId): int
    {
        return $this->contactlessWithoutAssistant($tenantId)
            ->whereNotExists(fn (QueryBuilder $drafts): QueryBuilder => $this->draftOfDeletedAssistant($tenantId, $drafts))
            ->count();
    }

    private function settled(object $row, CarbonImmutable $cutoff): bool
    {
        if (null !== $row->segment_id) {
            return false;
        }

        if (in_array((string) $row->status, FlowSessionStatus::terminalValues(), true)) {
            return true;
        }

        return null !== $row->updated_at && CarbonImmutable::parse((string) $row->updated_at)->lessThanOrEqualTo($cutoff);
    }

    /**
     * The roots of a rule, matched by equality, `NOT EXISTS` on a primary key or (for a run about a contact) the
     * presence of the contact id in the payload, which {@see self::ofMissingContacts()} then checks.
     */
    private function candidates(string $tenantId, OrphanedSessionRule $rule): QueryBuilder
    {
        $query = $this->connection()->table('flow_sessions as s')
            ->where('s.tenant_id', $tenantId)
            ->whereNull('s.parent_session_id');

        return match ($rule) {
            OrphanedSessionRule::Contact => $query
                ->whereNull('s.assistant_id')
                ->whereNotNull('s.contact_id'),
            OrphanedSessionRule::DeletedFlow => $query
                ->whereNull('s.assistant_id')
                ->whereNull('s.contact_id')
                ->whereExists(fn (QueryBuilder $drafts): QueryBuilder => $this->draftOfDeletedAssistant($tenantId, $drafts)),
            OrphanedSessionRule::DeletedContactRun => $query
                ->where('s.run_kind', FlowRunKind::Automation->value)
                ->whereNull('s.contact_id')
                ->whereNotNull('s.trigger_payload->flow->event->contact_id'),
        };
    }

    private function contactlessWithoutAssistant(string $tenantId): QueryBuilder
    {
        return $this->connection()->table('flow_sessions as s')
            ->where('s.tenant_id', $tenantId)
            ->whereNull('s.parent_session_id')
            ->whereNull('s.assistant_id')
            ->whereNull('s.contact_id');
    }

    /**
     * Narrows a subquery to the draft of the outer session's flow when that draft's assistant has no row.
     */
    private function draftOfDeletedAssistant(string $tenantId, QueryBuilder $drafts): QueryBuilder
    {
        return $drafts
            ->selectRaw('1')
            ->from('flow_definitions as d')
            ->join('flow_drafts as f', 'f.flow_id', '=', 'd.flow_id')
            ->whereColumn('d.id', 's.flow_definition_id')
            ->where('f.tenant_id', $tenantId)
            ->whereNotExists(static fn (QueryBuilder $assistants): QueryBuilder => $assistants
                ->selectRaw('1')
                ->from('assistants as a')
                ->whereColumn('a.id', 'f.assistant_id'));
    }

    /**
     * Keeps the runs whose payload names a contact that has no row. A contact id that is not an id is kept out.
     *
     * @param  list<object>  $candidates
     *
     * @return list<object>
     */
    private function ofMissingContacts(array $candidates): array
    {
        $named = [];

        foreach ($candidates as $candidate) {
            $payload = is_string($candidate->trigger_payload) ? json_decode($candidate->trigger_payload, true) : null;
            $contact = is_array($payload) ? ($payload['flow']['event']['contact_id'] ?? null) : null;

            if (is_string($contact) && Str::isUuid($contact)) {
                $named[(string) $candidate->id] = mb_strtolower($contact);
            }
        }

        if ([] === $named) {
            return [];
        }

        $existing = $this->connection()->table('contacts')
            ->whereIn('id', array_values(array_unique($named)))
            ->pluck('id')
            ->map(static fn (mixed $id): string => mb_strtolower((string) $id))
            ->all();

        return array_values(array_filter(
            $candidates,
            static fn (object $candidate): bool => isset($named[(string) $candidate->id]) && ! in_array($named[(string) $candidate->id], $existing, true),
        ));
    }

    /**
     * Every root with the sessions below it (status and last update of each, for the check that it has finished).
     *
     * @param  list<object>  $roots
     *
     * @return list<list<array{id: string, status: string, updated_at: string|null}>>
     */
    private function chains(string $tenantId, array $roots): array
    {
        $chains   = [];
        $rootOf   = [];
        $frontier = [];

        foreach ($roots as $root) {
            $id          = mb_strtolower((string) $root->id);
            $chains[$id] = [['id' => $id, 'status' => (string) $root->status, 'updated_at' => null === $root->updated_at ? null : (string) $root->updated_at]];
            $rootOf[$id] = $id;
            $frontier[]  = $id;
        }

        for ($depth = 0; $depth <= self::MAX_CHAIN_DEPTH && [] !== $frontier; ++$depth) {
            $next = [];

            foreach (array_chunk($frontier, self::COUNT_BATCH) as $chunk) {
                $children = $this->connection()->table('flow_sessions')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('parent_session_id', $chunk)
                    ->get(['id', 'parent_session_id', 'status', 'updated_at']);

                foreach ($children as $child) {
                    $id   = mb_strtolower((string) $child->id);
                    $root = $rootOf[mb_strtolower((string) $child->parent_session_id)];

                    $rootOf[$id]     = $root;
                    $chains[$root][] = ['id' => $id, 'status' => (string) $child->status, 'updated_at' => null === $child->updated_at ? null : (string) $child->updated_at];
                    $next[]          = $id;
                }
            }

            $frontier = $next;
        }

        return array_values($chains);
    }

    /**
     * Whether a member of the chain is not in a final status and was updated after the cutoff.
     *
     * @param  list<array{id: string, status: string, updated_at: string|null}>  $chain
     */
    private function stillRunning(array $chain, CarbonImmutable $cutoff): bool
    {
        foreach ($chain as $member) {
            if (in_array($member['status'], FlowSessionStatus::terminalValues(), true)) {
                continue;
            }

            if (null === $member['updated_at'] || CarbonImmutable::parse($member['updated_at'])->greaterThan($cutoff)) {
                return true;
            }
        }

        return false;
    }

    private function connection(): ConnectionInterface
    {
        // Resolved on every call: the default connection follows the tenant switch of the running job.
        return $this->database->connection();
    }
}
