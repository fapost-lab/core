<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Flow;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Concurrency\LockScope;
use App\Domains\Flow\Contracts\FlowExecutionGuardInterface;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Exceptions\SessionLockTimeoutException;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Orchestration\FormTimeoutSweeper;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\ValueObjects\RuntimeTenant;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\FeatureTestCase;

/**
 * The sweep that moves a contact who never filled a form in down the `form` node's `timeout` exit, and leaves alone
 * every session a submission, a later expiry or another node owns.
 */
final class FormTimeoutSweeperTest extends FeatureTestCase
{
    private string $tenantId;

    private Assistant $assistant;

    private Contact $contact;

    private FlowDefinition $definition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantId = (string) Str::uuid();
        $this->app->make(TenantContextInterface::class)->set(new RuntimeTenant(id: $this->tenantId, schemaName: 'main'));

        $this->assistant  = Assistant::factory()->create(['tenant_id' => $this->tenantId, 'default_language' => 'en']);
        $this->contact    = Contact::factory()->forTenant($this->tenantId)->create();
        $this->definition = FlowDefinition::query()->create([
            'tenant_id' => $this->tenantId,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'form sweeper flow',
            'nodes'     => [
                ['id' => 'ask', 'type' => 'form', 'version' => 1, 'config' => ['form_id' => (string) Str::uuid(), 'text' => 'Fill it in', 'button_label' => 'Open', 'ttl_seconds' => 3600]],
                ['id' => 'other', 'type' => 'input', 'version' => 1, 'config' => ['text' => 'Your name?']],
                ['id' => 'late', 'type' => 'end', 'version' => 1, 'config' => ['status' => 'failed']],
                ['id' => 'done', 'type' => 'end', 'version' => 1, 'config' => ['status' => 'success']],
            ],
            'edges' => [
                ['id' => 'e1', 'from' => 'ask', 'to' => 'late', 'handle' => FormNodeHandler::TIMEOUT],
                ['id' => 'e2', 'from' => 'ask', 'to' => 'done', 'handle' => FormNodeHandler::SUBMITTED],
            ],
            'is_active' => true,
        ]);
    }

    public function test_a_silent_contact_whose_link_expired_leaves_by_timeout(): void
    {
        $session = $this->waitingOnForm(CarbonImmutable::now()->subMinutes(10));

        $report = $this->app->make(FormTimeoutSweeper::class)->sweep();

        $this->assertSame(['timed_out' => 1, 'skipped' => 0], $report);
        $session->refresh();
        $this->assertSame(FlowSessionStatus::Ended, $session->status);
        $this->assertSame('failed', $session->end_status);
        $this->assertNull(data_get($session->state, FormNodeHandler::markerKey('ask')));
    }

    public function test_a_second_pass_moves_nothing_again(): void
    {
        $session = $this->waitingOnForm(CarbonImmutable::now()->subMinutes(10));
        $sweeper = $this->app->make(FormTimeoutSweeper::class);

        $sweeper->sweep();
        $version = $session->refresh()->version;

        $this->assertSame(['timed_out' => 0, 'skipped' => 0], $sweeper->sweep());
        $this->assertSame($version, $session->refresh()->version);
    }

    public function test_a_link_still_open_or_within_the_grace_period_is_left_waiting(): void
    {
        $open  = $this->waitingOnForm(CarbonImmutable::now()->addHour());
        $grace = $this->waitingOnForm(CarbonImmutable::now()->subSeconds(FormTimeoutSweeper::GRACE_SECONDS - 60));

        $this->assertSame(['timed_out' => 0, 'skipped' => 0], $this->app->make(FormTimeoutSweeper::class)->sweep());

        $this->assertSame(FlowSessionStatus::WaitingInput, $open->refresh()->status);
        $this->assertSame(FlowSessionStatus::WaitingInput, $grace->refresh()->status);
    }

    public function test_a_marker_holding_a_submission_is_left_to_the_submission_path(): void
    {
        $session = $this->waitingOnForm(CarbonImmutable::now()->subMinutes(10), submission: ['id' => 'sub-1', 'answers' => ['name' => 'Ann']]);

        $this->app->make(FormTimeoutSweeper::class)->sweep();

        $session->refresh();
        $this->assertSame(FlowSessionStatus::WaitingInput, $session->status);
        $this->assertSame('ask', $session->current_node_id);
    }

    public function test_a_session_that_moved_to_another_node_is_not_touched_by_a_stale_marker(): void
    {
        $session = $this->waitingOnForm(CarbonImmutable::now()->subMinutes(10), currentNode: 'other');

        $this->app->make(FormTimeoutSweeper::class)->sweep();

        $session->refresh();
        $this->assertSame(FlowSessionStatus::WaitingInput, $session->status);
        $this->assertSame('other', $session->current_node_id);
    }

    public function test_a_busy_session_lock_skips_the_session_for_the_next_pass(): void
    {
        $session = $this->waitingOnForm(CarbonImmutable::now()->subMinutes(10));
        $this->guardRunning(static fn (LockScope $scope): never => throw new SessionLockTimeoutException($scope->key()));

        $this->assertSame(['timed_out' => 0, 'skipped' => 1], $this->app->make(FormTimeoutSweeper::class)->sweep());

        $this->assertSame(FlowSessionStatus::WaitingInput, $session->refresh()->status);
    }

    public function test_a_submission_that_takes_the_lock_first_wins_over_the_sweep(): void
    {
        $session = $this->waitingOnForm(CarbonImmutable::now()->subMinutes(10));

        // The submission path holds the lock when the sweep asks for it, and writes the answers before releasing it.
        $this->guardRunning(static function (LockScope $scope, Closure $callback) use ($session): mixed {
            $fresh = FlowSession::query()->findOrFail($session->getKey());
            $state = $fresh->state;
            data_set($state, FormNodeHandler::markerKey('ask') . '.submission', ['id' => 'sub-1', 'answers' => ['name' => 'Ann']]);
            $fresh->forceFill(['state' => $state, 'version' => $fresh->version + 1])->save();

            return $callback();
        });

        $this->assertSame(['timed_out' => 0, 'skipped' => 0], $this->app->make(FormTimeoutSweeper::class)->sweep());

        $session->refresh();
        $this->assertSame(FlowSessionStatus::WaitingInput, $session->status);
        $this->assertSame('sub-1', data_get($session->state, FormNodeHandler::markerKey('ask') . '.submission.id'));
    }

    public function test_a_session_that_fails_to_run_is_skipped_and_the_pass_goes_on(): void
    {
        $first  = $this->waitingOnForm(CarbonImmutable::now()->subMinutes(10));
        $second = $this->waitingOnForm(CarbonImmutable::now()->subMinutes(10));
        $calls  = 0;
        $this->guardRunning(static function (LockScope $scope, Closure $callback) use (&$calls): mixed {
            if (1 === ++$calls) {
                throw new RuntimeException('engine broke');
            }

            return $callback();
        });

        $this->assertSame(['timed_out' => 1, 'skipped' => 1], $this->app->make(FormTimeoutSweeper::class)->sweep());

        $this->assertSame(FlowSessionStatus::WaitingInput, $first->refresh()->status);
        $this->assertSame(FlowSessionStatus::Ended, $second->refresh()->status);
    }

    public function test_only_sessions_whose_current_node_holds_a_form_snapshot_are_read(): void
    {
        $due = $this->waitingOnForm(CarbonImmutable::now()->subMinutes(10));

        // Waits on another node, with the snapshot an earlier form node cleared to null.
        FlowSession::query()->create([
            'tenant_id'          => $this->tenantId,
            'assistant_id'       => $this->assistant->getKey(),
            'contact_id'         => $this->contact->getKey(),
            'flow_definition_id' => $this->definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => 'other',
            'status'             => FlowSessionStatus::WaitingInput,
            'state'              => ['system' => ['form' => ['ask' => null]]],
            'version'            => 1,
        ]);

        $read = [];
        FlowSession::retrieved(static function (FlowSession $session) use (&$read): void {
            $read[] = (string) $session->getKey();
        });

        $this->app->make(FormTimeoutSweeper::class)->sweep();

        $this->assertSame([(string) $due->getKey()], array_values(array_unique($read)));
    }

    /**
     * @param  Closure(LockScope, Closure): mixed  $run
     */
    private function guardRunning(Closure $run): void
    {
        $this->app->instance(FlowExecutionGuardInterface::class, new readonly class ($run) implements FlowExecutionGuardInterface {
            public function __construct(private Closure $run)
            {
            }

            public function run(string $tenantId, string $contactId, string $assistantId, Closure $callback): mixed
            {
                return $this->runInScope(new LockScope($tenantId, $contactId, $assistantId), $callback);
            }

            public function runInScope(LockScope $scope, Closure $callback): mixed
            {
                return ($this->run)($scope, $callback);
            }
        });
    }

    /**
     * @param  array<string, mixed>|null  $submission
     */
    private function waitingOnForm(CarbonImmutable $expiresAt, ?array $submission = null, string $currentNode = 'ask'): FlowSession
    {
        $marker = [
            'form_id'      => (string) Str::uuid(),
            'form_version' => 1,
            'audience'     => 'hosted',
            'expires_at'   => $expiresAt->toIso8601String(),
        ];

        if (null !== $submission) {
            $marker['submission'] = $submission;
        }

        return FlowSession::query()->create([
            'tenant_id'          => $this->tenantId,
            'assistant_id'       => $this->assistant->getKey(),
            'contact_id'         => $this->contact->getKey(),
            'flow_definition_id' => $this->definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => $currentNode,
            'status'             => FlowSessionStatus::WaitingInput,
            'state'              => ['system' => ['form' => ['ask' => $marker]]],
            'version'            => 1,
        ]);
    }
}
