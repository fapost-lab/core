<?php

declare(strict_types=1);

namespace App\Jobs\Flow;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Assistant\Models\Assistant;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Orchestration\FormSubmissionResumer;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Queue\RespectsTenantAccessMode;
use App\Domains\Tenancy\Queue\StoppedTenantAction;
use App\Domains\Tenancy\Queue\TenantAccessGatedJob;
use App\Domains\Tenancy\Services\TenantSwitcher;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Continues the session of an accepted form submission, under the session's lock ({@see FormSubmissionResumer}).
 *
 * The session's assistant is made the current one first, as for an inbound message, so the nodes after the form read
 * the assistant's own translations. A busy lock puts the job back instead of spending an attempt, as
 * {@see ContinueAfterFlowQuestionJob} does; {@see retryUntil()} bounds the wait. A job that gives up loses nothing but
 * time: the submission stays in the node's marker, the contact's next message runs the node, and a repeat of the
 * submission queues the continuation again.
 */
final class ContinueAfterFormSubmissionJob implements ShouldQueue, TenantAccessGatedJob
{
    use Dispatchable;
    use Queueable;
    use ReleasesOnBusySessionLock;

    public readonly string $queuedAt;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $sessionId,
        public readonly string $nodeId,
        public readonly string $submissionId,
    ) {
        $this->queuedAt = CarbonImmutable::now()->toIso8601String();
        $this->onQueue('flow.execution');
    }

    /**
     * An hour past the moment it was queued, plus one postponement while the tenant is stopped.
     */
    public function retryUntil(): DateTimeInterface
    {
        return CarbonImmutable::parse($this->queuedAt)
            ->addSeconds(RespectsTenantAccessMode::POSTPONE_SECONDS)
            ->addHour();
    }

    public function accessModeTenantId(): string
    {
        return $this->tenantId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RespectsTenantAccessMode(StoppedTenantAction::Postpone)];
    }

    public function handle(TenantRepositoryInterface $tenants, TenantSwitcher $switcher): void
    {
        $tenant = $tenants->findById($this->tenantId);

        if (null === $tenant) {
            return;
        }

        $this->releasingOnBusyLock(fn () => $switcher->runForTenant($tenant, function (): void {
            $assistantId = FlowSession::query()->whereKey($this->sessionId)->value('assistant_id');
            $assistant   = is_string($assistantId) ? Assistant::query()->find($assistantId) : null;

            if ($assistant instanceof Assistant) {
                app(CurrentAssistantInterface::class)->set($assistant);
            }

            // Built after the switch: the resumer's engine graph is scoped and reads the tenant's connection.
            app(FormSubmissionResumer::class)->continue($this->sessionId, $this->nodeId, $this->submissionId);
        }));
    }
}
