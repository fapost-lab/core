<?php

declare(strict_types=1);

namespace App\Domains\Flow\Orchestration;

use App\Domains\Flow\Concurrency\LockScope;
use App\Domains\Flow\Contracts\FlowEngineInterface;
use App\Domains\Flow\Contracts\FlowExecutionGuardInterface;
use App\Domains\Flow\Contracts\FlowSessionRepositoryInterface;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Services\SegmentHandOff;

/**
 * Continues a session whose form submission was recorded — the receiving side of
 * {@see \App\Domains\Flow\Contracts\FormSubmissionContinuationSchedulerInterface}, and the flow's own entry point for a
 * submission: the engine runs the session's current node with no inbound message, never through `MessageRouter`.
 *
 * Under the session's lock ({@see LockScope::ofSession()}, the contact's conversation lock inbound messages take) it
 * re-reads the session and runs it only while it is still `waiting_input` at the form's node with this submission in
 * the node's marker; the node then saves the answers and leaves by `submitted`. Anything else — the contact's own
 * message ran the node first, the session timed out or was reset — is a stale continuation and a no-op, so a repeated
 * job never moves the session twice.
 */
final readonly class FormSubmissionResumer
{
    public function __construct(
        private FlowSessionRepositoryInterface $sessions,
        private FlowExecutionGuardInterface $guard,
        private FlowEngineInterface $engine,
        private SegmentHandOff $handOff,
    ) {
    }

    /**
     * Whether the session waits at the form's node with this submission recorded and not yet taken.
     */
    public static function holds(FlowSession $session, string $nodeId, string $submissionId): bool
    {
        return FlowSessionStatus::WaitingInput === $session->status
            && $nodeId === $session->current_node_id
            && data_get($session->state ?? [], FormNodeHandler::markerKey($nodeId) . '.submission.id') === $submissionId;
    }

    public function continue(string $sessionId, string $nodeId, string $submissionId): void
    {
        $session = $this->sessions->findById($sessionId);

        if (null === $session) {
            return;
        }

        $this->guard->runInScope(
            LockScope::ofSession($session),
            function () use ($session, $nodeId, $submissionId): void {
                $session->refresh();

                if (! self::holds($session, $nodeId, $submissionId)) {
                    $this->handOff->handOnIfStranded($session);

                    return;
                }

                $this->engine->runSession($session);
            },
        );
    }
}
