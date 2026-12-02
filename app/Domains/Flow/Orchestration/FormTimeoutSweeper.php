<?php

declare(strict_types=1);

namespace App\Domains\Flow\Orchestration;

use App\Domains\Flow\Concurrency\LockScope;
use App\Domains\Flow\Contracts\FlowEngineInterface;
use App\Domains\Flow\Contracts\FlowExecutionGuardInterface;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Exceptions\SessionLockTimeoutException;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\State\SystemStateKeys;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Per-tenant sweep that moves a contact who never filled a form in, and never wrote again, down the `form` node's
 * `timeout` exit once the form's link has expired. A message from the contact does the same on its own
 * ({@see FormNodeHandler}); this catches the silent ones.
 *
 * A session is swept while it waits `waiting_input` on a `form` node whose snapshot in `system.form.{node}` has an
 * `expires_at` more than {@see self::GRACE_SECONDS} in the past and carries no `submission`. The sweeper writes
 * nothing itself: under the session lock ({@see LockScope::ofSession()}, the one an inbound message takes) it re-reads
 * the session and, while it still waits on the same snapshot, runs it through the engine; the node sees the expired
 * link and leaves by `timeout`. Anything else — the contact answered, a submission arrived, the node already left — is
 * a no-op, so a repeated pass never moves a session twice.
 *
 * A submission wins over the sweep. A marker holding one belongs to the submission path and is never swept, and the
 * grace period leaves a submission accepted just before the expiry, but still waiting for the session lock, the time to
 * take it first.
 *
 * A session whose lock is busy is skipped and logged; the next pass retries it. A session that fails to run is logged
 * and the pass goes on to the next; a form node runs only in a conversation, so no automation run is left without a
 * job by it. Tenant context is owned by the caller (the console command runs it per tenant).
 */
final readonly class FormTimeoutSweeper
{
    /**
     * How long after the link's expiry a silent session is swept: well past the session lock's acquisition window
     * (3 attempts, 2 seconds apart) and a queued resume behind it, so a submission accepted before the expiry is
     * never overtaken.
     */
    public const int GRACE_SECONDS = 300;

    private const int CHUNK = 200;

    public function __construct(
        private FlowExecutionGuardInterface $guard,
        private FlowEngineInterface $engine,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Sweep the current tenant connection.
     *
     * @return array{timed_out: int, skipped: int}
     */
    public function sweep(): array
    {
        $cutoff   = CarbonImmutable::now()->subSeconds(self::GRACE_SECONDS);
        $timedOut = 0;
        $skipped  = 0;

        $candidates = self::waitingOnAForm(
            FlowSession::query()->where('status', FlowSessionStatus::WaitingInput->value),
        )->lazyById(self::CHUNK);

        foreach ($candidates as $session) {
            $expiresAt = self::dueExpiry($session, $cutoff);

            if (null === $expiresAt) {
                continue;
            }

            try {
                $swept = $this->guard->runInScope(
                    LockScope::ofSession($session),
                    fn (): bool => $this->sweepSession($session, $expiresAt, $cutoff),
                );
            } catch (SessionLockTimeoutException) {
                $this->logger->info('flow.form.timeout.lock_busy', [
                    'session_id' => (string) $session->getKey(),
                ]);
                ++$skipped;

                continue;
            } catch (Throwable $exception) {
                // One session never ends the pass: whatever breaks for it must not leave every later session unswept.
                $this->logger->warning('flow.form.timeout.session_failed', [
                    'session_id' => (string) $session->getKey(),
                    'error'      => $exception->getMessage(),
                ]);
                ++$skipped;

                continue;
            }

            if ($swept) {
                ++$timedOut;
            }
        }

        return ['timed_out' => $timedOut, 'skipped' => $skipped];
    }

    /**
     * The expiry of the form snapshot the session waits on, when it is due for the sweep: the session waits
     * `waiting_input` on the node the snapshot belongs to, the snapshot carries no submission, and its link expired
     * before the cutoff. Null otherwise.
     */
    private static function dueExpiry(FlowSession $session, CarbonImmutable $cutoff): ?CarbonImmutable
    {
        $nodeId = $session->current_node_id;

        if (FlowSessionStatus::WaitingInput !== $session->status || ! is_string($nodeId) || '' === $nodeId) {
            return null;
        }

        $marker = data_get($session->state ?? [], FormNodeHandler::markerKey($nodeId));

        if (! is_array($marker) || ! is_string($marker['form_id'] ?? null) || null !== ($marker['submission'] ?? null)) {
            return null;
        }

        $raw = $marker['expires_at'] ?? null;

        if (! is_string($raw) || '' === $raw) {
            return null;
        }

        try {
            $expiresAt = CarbonImmutable::parse($raw);
        } catch (Throwable) {
            return null;
        }

        return $expiresAt->lessThan($cutoff) ? $expiresAt : null;
    }

    /**
     * Narrows the query to sessions whose current node holds a form snapshot. A form node that left clears its
     * snapshot to null rather than removing the key, so a mere `system.form` would match every session that ever
     * passed one; the expiry and the submission are checked in PHP ({@see self::dueExpiry()}).
     *
     * @param  Builder<FlowSession>  $query
     *
     * @return Builder<FlowSession>
     */
    private static function waitingOnAForm(Builder $query): Builder
    {
        return match ($query->getConnection()->getDriverName()) {
            'pgsql'  => $query->whereRaw("jsonb_typeof(state #> ARRAY['system', 'form', current_node_id::text]) = 'object'"),
            'sqlite' => $query->whereRaw("json_type(state, '$.system.form.\"' || current_node_id || '\"') = 'object'"),
            default  => $query->whereNotNull('state->' . str_replace('.', '->', SystemStateKeys::FORM_PREFIX)),
        };
    }

    /**
     * Run one session under its lock, after checking it still waits on the same expired snapshot.
     */
    private function sweepSession(FlowSession $session, CarbonImmutable $expiresAt, CarbonImmutable $cutoff): bool
    {
        try {
            $session->refresh();
        } catch (ModelNotFoundException) {
            return false; // deleted since the unlocked query
        }

        $current = self::dueExpiry($session, $cutoff);

        if (null === $current || ! $current->equalTo($expiresAt)) {
            return false;
        }

        $this->engine->runSession($session);

        return true;
    }
}
