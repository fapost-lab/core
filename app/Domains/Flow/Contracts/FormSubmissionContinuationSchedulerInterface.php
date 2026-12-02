<?php

declare(strict_types=1);

namespace App\Domains\Flow\Contracts;

/**
 * Queues the continuation of a session whose form submission was just recorded, once it is committed.
 *
 * The submission arrives over HTTP and is only written there, under the session's lock; the run itself — the `form`
 * node leaving by `submitted` and every node after it — goes on in a job that takes the same lock
 * ({@see \App\Domains\Flow\Orchestration\FormSubmissionResumer}).
 */
interface FormSubmissionContinuationSchedulerInterface
{
    public function schedule(string $tenantId, string $sessionId, string $nodeId, string $submissionId): void;
}
