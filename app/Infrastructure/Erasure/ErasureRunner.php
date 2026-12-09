<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure;

use App\Domains\Conversation\Contracts\ConversationEraserInterface;
use App\Domains\Conversation\DTO\ErasedMessages;
use App\Domains\Flow\Retention\AssistantFlowEraser;
use App\Domains\Flow\Retention\ErasedFlows;
use App\Domains\Flow\Retention\ErasedSessions;
use App\Domains\Flow\Retention\FlowSessionEraser;
use App\Domains\Grouping\Retention\ContentGroupEraser;
use App\Domains\Media\Contracts\MediaServiceInterface;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaFile;
use App\Domains\Media\Models\MediaFileReference;
use App\Infrastructure\Erasure\Enums\ErasureOwnerType;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\Enums\ErasureStep;
use App\Infrastructure\Erasure\Enums\ErasureTargetKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Leads one erasure through its steps, a segment at a time. Must run inside the erasure's tenant (the caller switched
 * to it): the snapshot, the transcript and the media are in the tenant's schema.
 *
 * A segment takes the erasure's lease, runs batches until its budget is spent (at least one, so a segment always
 * moves), saves its position after each batch and gives the lease back. Every batch deletes "what is still there" by
 * the snapshot's ids or the owner's id, so repeating a batch deletes nothing and a crashed segment is continued by the
 * next from the saved `step` and `cursor`. The numbers a batch removed are added to `counts` in the batch's own
 * transaction, and the media files it found are added to the snapshot in the same transaction, so neither is lost
 * nor counted twice.
 *
 * An orphan sweep (owner type `orphans`) begins with `collect`, which takes its snapshot in batches; the other steps
 * are the same. Steps run in the order of {@see self::stepsOf()}; after the last one the erasure settles (waits, then repeats the
 * transcript and media steps once more to catch a late writer) and is done. Nothing here logs a name, a number or a
 * text: ids and counts only.
 */
final class ErasureRunner
{
    /** Flows a batch: each takes its versions, triggers and buttons with it. */
    private const int FLOW_BATCH = 20;

    public function __construct(
        private readonly ConnectionResolverInterface $database,
        private readonly ConversationEraserInterface $conversations,
        private readonly FlowSessionEraser $sessions,
        private readonly AssistantFlowEraser $flows,
        private readonly ContentGroupEraser $groups,
        private readonly MediaServiceInterface $media,
        private readonly LoggerInterface $logger,
        private readonly ErasureTuning $tuning,
        private readonly OrphanCollector $collector,
    ) {
    }

    /**
     * @param  bool  $waitForSettle  false on the sync connection, where a delayed continuation runs at once and
     *                               waiting for `settle_after` would queue itself forever: the closing pass then runs
     *                               without the wait (nothing else can be writing while a sync process works)
     */
    public function runSegment(string $erasureId, bool $waitForSettle = true): SegmentOutcome
    {
        $erasure = DataErasure::query()->find($erasureId);

        if (null === $erasure || ErasureStatus::Done === $erasure->status || ! $this->acquireLease($erasure)) {
            return SegmentOutcome::stop();
        }

        try {
            return $this->lead($erasure->refresh(), $waitForSettle);
        } finally {
            DataErasure::query()->whereKey($erasureId)->update(['lease_until' => null]);
        }
    }

    private function acquireLease(DataErasure $erasure): bool
    {
        $now = CarbonImmutable::now();

        return 1 === DataErasure::query()
            ->whereKey($erasure->getKey())
            ->whereIn('status', array_map(static fn (ErasureStatus $status): string => $status->value, [...ErasureStatus::unfinished(), ErasureStatus::Failed]))
            ->where(static fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<', $now))
            ->update(['lease_until' => $now->addSeconds($this->tuning->leaseSeconds)]);
    }

    private function lead(DataErasure $erasure, bool $waitForSettle): SegmentOutcome
    {
        $deadline = microtime(true) + $this->tuning->segmentBudgetSeconds;

        if (ErasureStatus::Pending === $erasure->status) {
            $erasure->forceFill(['status' => ErasureStatus::Running])->save();
        }

        if (ErasureStatus::Failed === $erasure->status) {
            // A failure in the closing pass goes on in the closing pass, not from the first step.
            $erasure->forceFill(['status' => null === $erasure->settle_after ? ErasureStatus::Running : ErasureStatus::Settling])->save();
        }

        if (ErasureStatus::Settling === $erasure->status && ErasureStep::Settle->value === $erasure->step) {
            $due = $erasure->settle_after;

            if ($waitForSettle && null !== $due && $due->isFuture()) {
                return SegmentOutcome::continueAfter((int) CarbonImmutable::now()->diffInSeconds($due, true) + 1);
            }

            $this->moveTo($erasure, $this->stepsOf($erasure, true)[0]);
        }

        if (null === $erasure->step) {
            $this->moveTo($erasure, $this->stepsOf($erasure, false)[0]);
        }

        $batches = 0;

        while (true) {
            $step = ErasureStep::from((string) $erasure->step);

            if (ErasureStep::Settle === $step) {
                return $this->settle($erasure);
            }

            if (! $this->runStep($erasure, $step, $deadline, $batches)) {
                $this->logSegment($erasure);

                return SegmentOutcome::continueNow();
            }

            $next = $this->nextStep($erasure, $step);

            if (null === $next) {
                $this->finish($erasure);

                return SegmentOutcome::stop();
            }

            $this->moveTo($erasure, $next);
        }
    }

    /**
     * The closing pass waits `settle_after` and then repeats the transcript and media steps once.
     */
    private function settle(DataErasure $erasure): SegmentOutcome
    {
        $delay = $this->tuning->settleDelayMinutes;

        $erasure->forceFill([
            'status'       => ErasureStatus::Settling,
            'settle_after' => CarbonImmutable::now()->addMinutes($delay),
            'cursor'       => null,
        ])->save();

        $this->logSegment($erasure);

        return SegmentOutcome::continueAfter($delay * 60);
    }

    /**
     * @return list<ErasureStep>
     */
    private function stepsOf(DataErasure $erasure, bool $settlingPass): array
    {
        if ($settlingPass) {
            return ErasureOwnerType::Contact === $erasure->owner_type
                ? [ErasureStep::Messages, ErasureStep::ContactlessRuns, ErasureStep::Media]
                : [ErasureStep::Messages, ErasureStep::Media];
        }

        return match ($erasure->owner_type) {
            ErasureOwnerType::Contact   => [ErasureStep::Messages, ErasureStep::ContactlessRuns, ErasureStep::Notifications, ErasureStep::Media, ErasureStep::Settle],
            ErasureOwnerType::Assistant => [ErasureStep::Messages, ErasureStep::Sessions, ErasureStep::Flows, ErasureStep::Notifications, ErasureStep::Media, ErasureStep::Settle],
            ErasureOwnerType::Channel   => [ErasureStep::Messages, ErasureStep::Notifications, ErasureStep::Media, ErasureStep::Settle],
            ErasureOwnerType::Orphans   => [ErasureStep::Collect, ErasureStep::Messages, ErasureStep::Sessions, ErasureStep::Flows, ErasureStep::Notifications, ErasureStep::Media, ErasureStep::Settle],
        };
    }

    /**
     * @return ErasureStep|null null when the closing pass has run its last step
     */
    private function nextStep(DataErasure $erasure, ErasureStep $current): ?ErasureStep
    {
        $steps = $this->stepsOf($erasure, ErasureStatus::Settling === $erasure->status);
        $index = array_search($current, $steps, true);

        return false === $index ? null : ($steps[$index + 1] ?? null);
    }

    private function moveTo(DataErasure $erasure, ErasureStep $step): void
    {
        $erasure->forceFill(['step' => $step->value, 'cursor' => null])->save();
    }

    /**
     * Runs the batches of one step.
     *
     * @return bool true when the step is complete, false when the budget (or a held lock) ended the segment first
     */
    private function runStep(DataErasure $erasure, ErasureStep $step, float $deadline, int &$batches): bool
    {
        return match ($step) {
            ErasureStep::Collect         => $this->collect($erasure, $deadline, $batches),
            ErasureStep::Messages        => $this->eraseMessages($erasure, $deadline, $batches),
            ErasureStep::Sessions        => $this->eraseSessions($erasure, $deadline, $batches),
            ErasureStep::Flows           => $this->eraseFlows($erasure, $deadline, $batches),
            ErasureStep::ContactlessRuns => $this->eraseContactlessRuns($erasure, $deadline, $batches),
            ErasureStep::Notifications   => $this->eraseNotifications($erasure, $deadline, $batches),
            ErasureStep::Media           => $this->eraseMedia($erasure, $deadline, $batches),
            ErasureStep::Settle          => true,
        };
    }

    /**
     * Whether another batch may start: the first of a segment always may, so a segment moves even with no budget.
     */
    private function mayStartBatch(float $deadline, int &$batches): bool
    {
        if ($batches > 0 && microtime(true) >= $deadline) {
            return false;
        }

        ++$batches;

        return true;
    }

    /**
     * An orphan sweep's snapshot, a batch at a time ({@see OrphanCollector}); the other steps then erase what it holds.
     */
    private function collect(DataErasure $erasure, float $deadline, int &$batches): bool
    {
        while ($this->mayStartBatch($deadline, $batches)) {
            if ($this->collector->collectBatch($erasure)) {
                return true;
            }
        }

        return false;
    }

    private function eraseMessages(DataErasure $erasure, float $deadline, int &$batches): bool
    {
        $tenantId = $erasure->tenant_id;

        if (ErasureOwnerType::Contact === $erasure->owner_type) {
            while ($this->mayStartBatch($deadline, $batches)) {
                $result = $this->conversations->deleteContactMessages(
                    $tenantId,
                    $erasure->owner_id,
                    $this->tuning->messageBatch,
                    fn (ErasedMessages $erased) => $this->recordMessages($erasure, $erased),
                );

                if ($result->lockTimedOut) {
                    return false;
                }

                if (0 === $result->deleted) {
                    return true;
                }
            }

            return false;
        }

        while (true) {
            $offset  = $this->offset($erasure);
            $threads = $this->targetIds($erasure, ErasureTargetKind::Conversation, $offset, $this->tuning->threadBatch);

            if ([] === $threads) {
                return true;
            }

            do {
                if (! $this->mayStartBatch($deadline, $batches)) {
                    return false;
                }

                $result = $this->conversations->deleteThreadMessages(
                    $tenantId,
                    $threads,
                    $this->tuning->messageBatch,
                    fn (ErasedMessages $erased) => $this->recordMessages($erasure, $erased),
                );

                if ($result->lockTimedOut) {
                    return false;
                }
            } while ($result->deleted > 0);

            $this->saveCursor($erasure, $offset + count($threads));
        }
    }

    private function recordMessages(DataErasure $erasure, ErasedMessages $erased): void
    {
        $this->addTargets($erasure, ErasureTargetKind::MediaFile, $erased->mediaFileIds);
        $this->addCounts($erasure, ['messages' => $erased->deleted]);
    }

    private function eraseSessions(DataErasure $erasure, float $deadline, int &$batches): bool
    {
        while (true) {
            $offset = $this->offset($erasure);
            $ids    = $this->targetIds($erasure, ErasureTargetKind::Session, $offset, $this->tuning->sessionBatch);

            if ([] === $ids) {
                return true;
            }

            if (! $this->mayStartBatch($deadline, $batches)) {
                return false;
            }

            $erasable = $ids;

            if (ErasureOwnerType::Orphans === $erasure->owner_type) {
                // Checked again now: a run that woke up since the snapshot is not deleted mid-segment; a later sweep gets it.
                $erasable = $this->collector->sessionsStillErasable($erasure, $ids);
            }

            $this->sessions->erase(
                $erasure->tenant_id,
                $erasable,
                fn (ErasedSessions $erased) => $this->recordSessions($erasure, $erased),
            );

            if (count($erasable) < count($ids)) {
                $this->addCounts($erasure, ['not_finished_skipped' => count($ids) - count($erasable)]);
            }

            $this->saveCursor($erasure, $offset + count($ids));
        }
    }

    /**
     * A deleted assistant's flows, after its sessions (a published version a session points at cannot go), and then
     * its content groups (Grouping). A version some other session still holds stays and is logged by count.
     */
    private function eraseFlows(DataErasure $erasure, float $deadline, int &$batches): bool
    {
        while (true) {
            $offset = $this->offset($erasure);
            $ids    = $this->targetIds($erasure, ErasureTargetKind::Flow, $offset, self::FLOW_BATCH);

            if ([] === $ids) {
                if (ErasureOwnerType::Orphans === $erasure->owner_type) {
                    $this->groups->eraseOrphans($erasure->tenant_id);
                } else {
                    $this->groups->eraseForAssistant($erasure->tenant_id, $erasure->owner_id);
                }

                return true;
            }

            if (! $this->mayStartBatch($deadline, $batches)) {
                return false;
            }

            $this->database->connection()->transaction(function () use ($erasure, $ids): void {
                if (ErasureOwnerType::Orphans === $erasure->owner_type) {
                    // A contactless root that appeared or woke up after the snapshot keeps its flow for the next sweep.
                    $ids = $this->collector->withoutPendingRoots($erasure, $ids);
                }

                $erased = $this->flows->erase($erasure->tenant_id, $ids);

                $this->addCounts($erasure, ['flows' => $erased->drafts, 'flow_versions' => $erased->definitions]);
                $this->logKeptVersions($erasure, $erased);
            });

            $this->saveCursor($erasure, $offset + count($ids));
        }
    }

    private function logKeptVersions(DataErasure $erasure, ErasedFlows $erased): void
    {
        if (0 === $erased->definitionsKept) {
            return;
        }

        $this->logger->warning('erasure.flow_versions_kept', [
            'tenant_id'  => $erasure->tenant_id,
            'erasure_id' => $erasure->getKey(),
            'kept'       => $erased->definitionsKept,
        ]);
    }

    private function eraseContactlessRuns(DataErasure $erasure, float $deadline, int &$batches): bool
    {
        while (true) {
            $ids = $this->sessions->contactlessRunIds($erasure->tenant_id, $erasure->owner_id, $this->tuning->sessionBatch);

            if ([] === $ids) {
                return true;
            }

            if (! $this->mayStartBatch($deadline, $batches)) {
                return false;
            }

            $erased = $this->sessions->erase(
                $erasure->tenant_id,
                $ids,
                fn (ErasedSessions $erased) => $this->recordSessions($erasure, $erased),
            );

            if (0 === $erased->sessions) {
                return true;
            }
        }
    }

    private function recordSessions(DataErasure $erasure, ErasedSessions $erased): void
    {
        $this->addTargets($erasure, ErasureTargetKind::MediaFile, $erased->mediaFileIds);
        $this->addCounts($erasure, [
            'sessions' => $erased->sessions,
            'history'  => $erased->history,
            'logs'     => $erased->logs,
        ]);
    }

    private function eraseNotifications(DataErasure $erasure, float $deadline, int &$batches): bool
    {
        while (true) {
            $offset  = $this->offset($erasure);
            $threads = $this->targetIds($erasure, ErasureTargetKind::Conversation, $offset, $this->tuning->notificationBatch);

            if ([] === $threads) {
                return true;
            }

            if (! $this->mayStartBatch($deadline, $batches)) {
                return false;
            }

            $this->database->connection()->transaction(function () use ($erasure, $threads): void {
                $this->addCounts($erasure, ['notifications' => $this->conversations->deleteThreadNotifications($threads)]);
            });

            $this->saveCursor($erasure, $offset + count($threads));
        }
    }

    /**
     * Deletes the files the snapshot found that the erasure may delete: received from a contact, in a message, by an
     * input node or for a form's file field, and used by nothing else. A file an operator uploaded or a flow refers to is never touched.
     */
    private function eraseMedia(DataErasure $erasure, float $deadline, int &$batches): bool
    {
        while (true) {
            $offset = $this->offset($erasure);
            $ids    = $this->targetIds($erasure, ErasureTargetKind::MediaFile, $offset, $this->tuning->mediaBatch);

            if ([] === $ids) {
                return true;
            }

            if (! $this->mayStartBatch($deadline, $batches)) {
                return false;
            }

            $referenced = [
                ...MediaFileReference::query()->whereIn('media_file_id', $ids)->pluck('media_file_id')->all(),
                ...$this->namedByContacts($erasure, $ids),
                ...$this->anchoredByFormUploads($erasure, $ids),
            ];

            $files = MediaFile::query()
                ->withTrashed()
                ->where('tenant_id', $erasure->tenant_id)
                ->whereIn('id', $ids)
                ->whereIn('source', [MediaSource::Conversation->value, MediaSource::InputNode->value, MediaSource::Form->value])
                ->get();

            foreach ($files as $file) {
                if (in_array($file->getKey(), $referenced, true)) {
                    continue;
                }

                try {
                    $this->deleteFileAndCount($erasure, $file);
                } catch (Throwable $exception) {
                    $this->logger->warning('erasure.media_file_failed', [
                        'tenant_id'     => $erasure->tenant_id,
                        'erasure_id'    => $erasure->getKey(),
                        'media_file_id' => $file->getKey(),
                        'exception'     => $exception::class,
                    ]);
                }
            }

            $this->saveCursor($erasure, $offset + count($ids));
        }
    }

    /**
     * Deletes one file and counts it in the same transaction: a batch killed midway neither loses the files it
     * already deleted from the count nor counts them again when it is repeated (a deleted file is not found again).
     */
    private function deleteFileAndCount(DataErasure $erasure, MediaFile $file): void
    {
        $this->database->connection()->transaction(function () use ($erasure, $file): void {
            $this->media->forceDelete($file);
            $this->addCounts($erasure, ['media_files' => 1]);
        });
    }

    /**
     * The ids among `$ids` that a surviving `form_uploads` row anchors: a form file lives as long as that row, so a
     * channel's or a thread's erasure (whose transcript entry lists the file) keeps it. A contact's or an assistant's
     * erasure has already taken the rows with their contact or form (cascade) before this step, so it deletes them.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function anchoredByFormUploads(DataErasure $erasure, array $ids): array
    {
        return $this->connection()->table('form_uploads')
            ->where('tenant_id', $erasure->tenant_id)
            ->whereIn('media_file_id', $ids)
            ->pluck('media_file_id')
            ->map(static fn ($id): string => (string) $id)
            ->all();
    }

    /**
     * The ids among `$ids` that a surviving contact still names in its attributes (an input node's file kept in a
     * contact variable): such a file stays with that contact and goes with the contact's own erasure. ULID-like ids
     * are unique, so a text match on the attributes is exact enough; one query per batch.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function namedByContacts(DataErasure $erasure, array $ids): array
    {
        $column = 'pgsql' === $this->connection()->getDriverName() ? 'attributes::text' : 'attributes';
        $kept   = [];

        $texts = $this->connection()->table('contacts')
            ->where('tenant_id', $erasure->tenant_id)
            ->where(static function ($query) use ($ids, $column): void {
                foreach ($ids as $id) {
                    $query->orWhereRaw($column . ' like ?', ['%' . $id . '%']);
                }
            })
            ->selectRaw($column . ' as text')
            ->pluck('text');

        foreach ($texts as $text) {
            foreach ($ids as $id) {
                if (str_contains(mb_strtolower((string) $text), mb_strtolower($id))) {
                    $kept[] = $id;
                }
            }
        }

        return array_values(array_unique($kept));
    }

    private function finish(DataErasure $erasure): void
    {
        $this->database->connection()->transaction(function () use ($erasure): void {
            $this->database->connection()->table('data_erasure_targets')->where('erasure_id', $erasure->getKey())->delete();

            $erasure->forceFill([
                'status'       => ErasureStatus::Done,
                'step'         => null,
                'cursor'       => null,
                'settle_after' => null,
                'last_error'   => null,
                'finished_at'  => CarbonImmutable::now(),
            ])->save();
        });

        $this->logger->info('erasure.done', [
            'tenant_id'  => $erasure->tenant_id,
            'erasure_id' => $erasure->getKey(),
            'owner_type' => $erasure->owner_type->value,
            'owner_id'   => $erasure->owner_id,
            'counts'     => $erasure->counts ?? [],
        ]);
    }

    private function logSegment(DataErasure $erasure): void
    {
        $this->logger->info('erasure.segment', [
            'tenant_id'  => $erasure->tenant_id,
            'erasure_id' => $erasure->getKey(),
            'owner_type' => $erasure->owner_type->value,
            'status'     => $erasure->status->value,
            'step'       => $erasure->step,
            'counts'     => $erasure->counts ?? [],
        ]);
    }

    private function offset(DataErasure $erasure): int
    {
        return max(0, (int) ($erasure->cursor['offset'] ?? 0));
    }

    private function saveCursor(DataErasure $erasure, int $offset): void
    {
        $erasure->forceFill(['cursor' => ['offset' => $offset]])->save();
    }

    /**
     * The next ids of one kind in the snapshot, in a stable order.
     *
     * @return list<string>
     */
    private function targetIds(DataErasure $erasure, ErasureTargetKind $kind, int $offset, int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection()->table('data_erasure_targets')
            ->where('erasure_id', $erasure->getKey())
            ->where('kind', $kind->value)
            ->orderBy('target_id')
            ->offset($offset)
            ->limit($limit)
            ->pluck('target_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        return $ids;
    }

    /**
     * @param  list<string>  $ids
     */
    private function addTargets(DataErasure $erasure, ErasureTargetKind $kind, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->connection()->table('data_erasure_targets')->insertOrIgnore(array_map(
                static fn (string $id): array => ['erasure_id' => $erasure->getKey(), 'kind' => $kind->value, 'target_id' => $id],
                $chunk,
            ));
        }
    }

    /**
     * Adds to the erasure's counters and saves them: called inside the transaction of the batch that removed the rows.
     *
     * @param  array<string, int>  $by
     */
    private function addCounts(DataErasure $erasure, array $by): void
    {
        $counts = $erasure->counts ?? [];

        foreach ($by as $key => $number) {
            $counts[$key] = (int) ($counts[$key] ?? 0) + $number;
        }

        $erasure->forceFill(['counts' => $counts])->save();
    }

    private function connection(): ConnectionInterface
    {
        return $this->database->connection();
    }
}
