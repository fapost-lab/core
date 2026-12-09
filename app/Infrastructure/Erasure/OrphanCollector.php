<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure;

use App\Domains\Conversation\Contracts\ConversationEraserInterface;
use App\Domains\Flow\Retention\OrphanedFlowFinder;
use App\Domains\Flow\Retention\OrphanedSessionFinder;
use App\Domains\Flow\Retention\OrphanedSessionRule;
use App\Domains\Media\Enums\MediaSource;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\Enums\ErasureTargetKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Takes the snapshot of an orphan sweep: what earlier deletions left behind, found a batch at a time and written to
 * `data_erasure_targets` as the snapshot of an owner's erasure is, so the steps that follow erase it like any other.
 *
 * The phases run in a fixed order — threads, notifications' threads, the sessions of each rule, flows, the files of forms — and the
 * erasure's `cursor` holds `{phase, cursor}`: the batch found is written and the cursor moved in one transaction, so a
 * repeated or crashed batch only repeats an `insertOrIgnore` on the snapshot's primary key. Every id comes from a
 * finder that selects by equality or an anti-join on a primary key; an id another unfinished erasure already holds
 * stays with that erasure (it is being erased, and counting it twice would misreport both). Must run inside the
 * tenant of the erasure.
 */
final readonly class OrphanCollector
{
    private const string THREADS = 'threads';

    private const string NOTIFICATIONS = 'notifications';

    private const string FLOWS = 'flows';

    private const string FORM_FILES = 'form_files';

    private const string DONE = 'done';

    private const string SESSIONS = 'sessions:';

    /** Distinct threads scanned in one batch of the message store. */
    private const int THREAD_BATCH = 1000;

    private const int SESSION_BATCH = 200;

    private const int FLOW_BATCH = 200;

    private const int FORM_FILE_BATCH = 200;

    /**
     * A form file is stored before the `form_uploads` row that anchors it is written; only a file older than this is
     * taken for one nothing anchors, so an upload in flight is never swept.
     */
    private const int FORM_FILE_GRACE_SECONDS = 3600;

    public function __construct(
        private ConnectionResolverInterface $database,
        private ConversationEraserInterface $conversations,
        private OrphanedSessionFinder $sessions,
        private OrphanedFlowFinder $flows,
    ) {
    }

    /**
     * Collects one batch and saves the position.
     *
     * @return bool true when the whole snapshot is taken
     */
    public function collectBatch(DataErasure $erasure): bool
    {
        $phase = $this->phaseOf($erasure);

        if (self::DONE === $phase) {
            return true;
        }

        $after    = is_string($erasure->cursor['cursor'] ?? null) ? $erasure->cursor['cursor'] : null;
        $tenantId = $erasure->tenant_id;

        [$kind, $ids, $next] = $this->find($tenantId, $phase, $after);

        $ids = $this->withoutOthersTargets($erasure, $kind, $ids);

        if (ErasureTargetKind::Flow === $kind) {
            $ids = $this->withoutPendingRoots($erasure, $ids, true);
        }

        $position = null === $next
            ? ['phase' => $this->phaseAfter($phase), 'cursor' => null]
            : ['phase' => $phase, 'cursor' => $next];

        $this->connection()->transaction(function () use ($erasure, $kind, $ids, $position): void {
            foreach (array_chunk($ids, 500) as $chunk) {
                $this->connection()->table('data_erasure_targets')->insertOrIgnore(array_map(
                    static fn (string $id): array => ['erasure_id' => $erasure->getKey(), 'kind' => $kind->value, 'target_id' => $id],
                    $chunk,
                ));
            }

            $erasure->forceFill(['cursor' => $position])->save();
        });

        return self::DONE === $position['phase'];
    }

    /**
     * The snapshot's sessions that may still be erased at delete time (see {@see OrphanedSessionFinder::stillErasable()}).
     *
     * @param  list<string>  $ids
     *
     * @return list<string>
     */
    public function sessionsStillErasable(DataErasure $erasure, array $ids): array
    {
        return $this->sessions->stillErasable($erasure->tenant_id, $ids);
    }

    /**
     * Leaves a flow for a later sweep while a contactless root run of it is not in this snapshot (a run still going).
     * Erasing the flow's draft now would strip the root of the only evidence that it belongs to a deleted assistant:
     * it would turn ambiguous and never be erased. The flow's triggers are already off, so waiting costs nothing.
     *
     * At collect time `$againstSnapshot` leaves out the runs this snapshot already names; at delete time every run
     * still in the table counts, so a root that appeared or woke up after the snapshot keeps its flow too.
     *
     * @param  list<string>  $flowIds
     *
     * @return list<string>
     */
    public function withoutPendingRoots(DataErasure $erasure, array $flowIds, bool $againstSnapshot = false): array
    {
        if ([] === $flowIds) {
            return [];
        }

        $kept = [];

        foreach (array_chunk($flowIds, 500) as $chunk) {
            $rows = $this->connection()->table('flow_sessions as s')
                ->join('flow_definitions as d', 'd.id', '=', 's.flow_definition_id')
                ->where('s.tenant_id', $erasure->tenant_id)
                ->whereNull('s.parent_session_id')
                ->whereNull('s.assistant_id')
                ->whereNull('s.contact_id')
                ->whereIn('d.flow_id', $chunk)
                ->when($againstSnapshot, static fn ($query) => $query->whereNotExists(static fn ($targets) => $targets
                    ->selectRaw('1')
                    ->from('data_erasure_targets as t')
                    ->where('t.erasure_id', $erasure->getKey())
                    ->where('t.kind', ErasureTargetKind::Session->value)
                    ->whereColumn('t.target_id', 's.id')))
                ->distinct()
                ->pluck('d.flow_id');

            foreach ($rows as $flowId) {
                $kept[mb_strtolower((string) $flowId)] = true;
            }
        }

        return array_values(array_filter($flowIds, static fn (string $id): bool => ! isset($kept[mb_strtolower($id)])));
    }

    /**
     * @return list<string>
     */
    private function phases(): array
    {
        return [
            self::THREADS,
            self::NOTIFICATIONS,
            ...array_map(static fn (OrphanedSessionRule $rule): string => self::SESSIONS . $rule->value, OrphanedSessionRule::cases()),
            self::FLOWS,
            self::FORM_FILES,
        ];
    }

    private function phaseOf(DataErasure $erasure): string
    {
        $phase = $erasure->cursor['phase'] ?? null;

        if (self::DONE === $phase) {
            return self::DONE;
        }

        return is_string($phase) && in_array($phase, $this->phases(), true) ? $phase : self::THREADS;
    }

    private function phaseAfter(string $phase): string
    {
        $phases = $this->phases();
        $index  = array_search($phase, $phases, true);

        return false === $index ? self::DONE : ($phases[$index + 1] ?? self::DONE);
    }

    /**
     * @return array{0: ErasureTargetKind, 1: list<string>, 2: string|null} the kind, the ids found and the cursor to
     *                                                                         continue from (null: the phase is over)
     */
    private function find(string $tenantId, string $phase, ?string $after): array
    {
        if (self::THREADS === $phase) {
            $page = $this->conversations->orphanedThreadIds($tenantId, $after, self::THREAD_BATCH);

            return [ErasureTargetKind::Conversation, $page->ids, $page->cursor];
        }

        if (self::NOTIFICATIONS === $phase) {
            $page = $this->conversations->orphanedNotificationThreadIds(self::THREAD_BATCH, $after);

            return [ErasureTargetKind::Conversation, $page->ids, $page->cursor];
        }

        if (self::FORM_FILES === $phase) {
            $ids = $this->formFileIds($tenantId, $after);

            return [ErasureTargetKind::MediaFile, $ids, count($ids) < self::FORM_FILE_BATCH ? null : (string) end($ids)];
        }

        if (self::FLOWS === $phase) {
            $ids = $this->flows->nextFlowIds($tenantId, $after, self::FLOW_BATCH);

            return [ErasureTargetKind::Flow, $ids, count($ids) < self::FLOW_BATCH ? null : (string) end($ids)];
        }

        $batch = $this->sessions->nextIds($tenantId, OrphanedSessionRule::from(mb_substr($phase, mb_strlen(self::SESSIONS))), $after, self::SESSION_BATCH);

        return [ErasureTargetKind::Session, $batch->ids, $batch->cursor];
    }

    /**
     * The next media files of source `form` that no `form_uploads` row points to: what a deleted form, a pruned or
     * erased upload whose file delete failed left behind. An anti-join on the row's `media_file_id`, by file id; a
     * file younger than {@see FORM_FILE_GRACE_SECONDS} is left (its row may be about to be written).
     *
     * @return list<string>
     */
    private function formFileIds(string $tenantId, ?string $after): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection()->table('media_files as f')
            ->where('f.tenant_id', $tenantId)
            ->where('f.source', MediaSource::Form->value)
            ->where('f.created_at', '<', CarbonImmutable::now()->subSeconds(self::FORM_FILE_GRACE_SECONDS))
            ->when(null !== $after, static fn ($query) => $query->where('f.id', '>', $after))
            ->whereNotExists(static fn ($uploads) => $uploads
                ->selectRaw('1')
                ->from('form_uploads as u')
                ->whereColumn('u.media_file_id', 'f.id'))
            ->orderBy('f.id')
            ->limit(self::FORM_FILE_BATCH)
            ->pluck('f.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        return $ids;
    }

    /**
     * @param  list<string>  $ids
     *
     * @return list<string>
     */
    private function withoutOthersTargets(DataErasure $erasure, ErasureTargetKind $kind, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        // The other unfinished erasures, named once: the lookup then goes by the snapshot table's primary key.
        $others = DataErasure::query()
            ->where('status', '!=', ErasureStatus::Done->value)
            ->whereKeyNot($erasure->getKey())
            ->pluck('id')
            ->all();

        if ([] === $others) {
            return $ids;
        }

        $held = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->connection()->table('data_erasure_targets')
                ->whereIn('erasure_id', $others)
                ->where('kind', $kind->value)
                ->whereIn('target_id', $chunk)
                ->pluck('target_id');

            foreach ($rows as $id) {
                $held[mb_strtolower((string) $id)] = true;
            }
        }

        return array_values(array_filter($ids, static fn (string $id): bool => ! isset($held[mb_strtolower($id)])));
    }

    private function connection(): ConnectionInterface
    {
        return $this->database->connection();
    }
}
