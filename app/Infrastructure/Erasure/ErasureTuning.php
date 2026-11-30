<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure;

/**
 * The working sizes of the erasure job: how long a segment runs, how long it holds its lease and how big each batch is.
 * Read from `config/erasure.php` when asked for, never kept, so a test (or a worker after a config change) sees the
 * current values.
 */
final readonly class ErasureTuning
{
    public function __construct(
        public float $segmentBudgetSeconds,
        public int $leaseSeconds,
        public int $messageBatch,
        public int $threadBatch,
        public int $sessionBatch,
        public int $notificationBatch,
        public int $mediaBatch,
        public int $settleDelayMinutes,
        public int $resumeIdleMinutes,
        public int $maxAttempts,
    ) {
    }

    public static function fromConfig(): self
    {
        return new self(
            segmentBudgetSeconds: (float) config('erasure.segment_budget_seconds', 40),
            leaseSeconds: max(1, (int) config('erasure.lease_seconds', 75)),
            messageBatch: max(1, (int) config('erasure.message_batch', 1000)),
            threadBatch: max(1, (int) config('erasure.thread_batch', 100)),
            sessionBatch: max(1, (int) config('erasure.session_batch', 200)),
            notificationBatch: max(1, (int) config('erasure.notification_batch', 100)),
            mediaBatch: max(1, (int) config('erasure.media_batch', 100)),
            settleDelayMinutes: max(0, (int) config('erasure.settle_delay_minutes', 10)),
            resumeIdleMinutes: max(1, (int) config('erasure.resume_idle_minutes', 15)),
            maxAttempts: max(1, (int) config('erasure.max_attempts', 10)),
        );
    }
}
