<?php

declare(strict_types=1);

namespace App\Infrastructure\Flow;

use App\Domains\Flow\Contracts\FormSubmissionContinuationSchedulerInterface;
use App\Jobs\Flow\ContinueAfterFormSubmissionJob;

/**
 * Queues {@see ContinueAfterFormSubmissionJob} once the submission is committed.
 */
final readonly class QueuedFormSubmissionContinuationScheduler implements FormSubmissionContinuationSchedulerInterface
{
    public function schedule(string $tenantId, string $sessionId, string $nodeId, string $submissionId): void
    {
        dispatch(new ContinueAfterFormSubmissionJob($tenantId, $sessionId, $nodeId, $submissionId))->afterCommit();
    }
}
