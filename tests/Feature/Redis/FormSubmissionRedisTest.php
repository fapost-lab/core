<?php

declare(strict_types=1);

namespace Tests\Feature\Redis;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Concurrency\LockScope;
use App\Domains\Flow\Concurrency\SessionLockManager;
use App\Domains\Flow\Contracts\FlowEngineInterface;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Forms\DTOs\FormLinkBinding;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Models\FormLinkTokenUse;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use App\Jobs\Flow\ContinueAfterFormSubmissionJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\FeatureTestCase;

/**
 * The form submission path against a real Redis session lock: a submission while the contact's conversation holds
 * the lock is answered 503 and writes nothing, and the same submission sent again once the lock is free is accepted;
 * the continuation job runs the session under that lock, and a busy lock puts it back without running anything.
 */
#[Group('redis')]
final class FormSubmissionRedisTest extends FeatureTestCase
{
    use InteractsWithRedisLocks;

    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private const string NODE_ID = 'form-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->pingRedisOrFail();

        Queue::fake();
        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());

        config([
            'flow.lock.acquisition_retries' => 1,
            'flow.lock.retry_delay_ms'      => 50,
        ]);
    }

    public function test_a_submission_while_the_conversation_holds_the_lock_is_retried_and_then_accepted(): void
    {
        [$session, $token, $scope] = $this->parkedSession();

        $holder = $this->app->make(SessionLockManager::class)->acquire($scope, ttlSeconds: 30);
        $this->assertNotNull($holder);

        $this->postJson('/f/submit', ['token' => $token, 'answers' => ['f_name' => 'Jane']])
            ->assertStatus(503)
            ->assertHeader('Retry-After', '2');

        $this->assertSame(0, FormLinkTokenUse::query()->count());
        $this->assertSame($holder->token, $this->redisGet($scope->key()));

        $this->app->make(SessionLockManager::class)->release($holder);

        $this->postJson('/f/submit', ['token' => $token, 'answers' => ['f_name' => 'Jane']])
            ->assertOk()
            ->assertJsonPath('status', 'accepted');

        $this->assertSame('Jane', data_get($session->refresh()->state, 'system.form.' . self::NODE_ID . '.submission.answers.f_name'));
        $this->assertNull($this->redisGet($scope->key()), 'The lock must be gone once the submission was recorded.');
        Queue::assertPushed(ContinueAfterFormSubmissionJob::class, 1);
    }

    public function test_the_continuation_runs_the_session_under_its_lock_and_waits_while_it_is_busy(): void
    {
        [$session, $token, $scope] = $this->parkedSession();
        $this->postJson('/f/submit', ['token' => $token, 'answers' => ['f_name' => 'Jane']])->assertOk();
        $submissionId = (string) data_get($session->refresh()->state, 'system.form.' . self::NODE_ID . '.submission.id');
        $job          = new ContinueAfterFormSubmissionJob(self::TENANT_ID, (string) $session->getKey(), self::NODE_ID, $submissionId);

        $holder = $this->app->make(SessionLockManager::class)->acquire($scope, ttlSeconds: 30);
        $this->assertNotNull($holder);
        $engine = $this->createMock(FlowEngineInterface::class);
        $engine->expects($this->never())->method('runSession');
        $this->app->instance(FlowEngineInterface::class, $engine);

        $this->app->call([$job, 'handle']);

        $this->assertSame($holder->token, $this->redisGet($scope->key()));
        $this->app->make(SessionLockManager::class)->release($holder);

        // A new job gets a new scope, as a worker builds it.
        $this->app->forgetScopedInstances();
        $engine = $this->createMock(FlowEngineInterface::class);
        $engine->expects($this->once())
            ->method('runSession')
            ->with($this->callback(static fn (FlowSession $arg): bool => $arg->getKey() === $session->getKey()))
            ->willReturn($session);
        $this->app->instance(FlowEngineInterface::class, $engine);

        $this->app->call([$job, 'handle']);

        $this->assertNull($this->redisGet($scope->key()), 'The lock must be gone once the run went on.');
    }

    /**
     * A session parked at a form node with the hosted link it sent.
     *
     * @return array{0: FlowSession, 1: string, 2: LockScope}
     */
    private function parkedSession(): array
    {
        $assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID, 'default_language' => 'en']);
        $contact   = Contact::factory()->forTenant(self::TENANT_ID)->create();
        $form      = $this->app->make(FormRepository::class)->create(
            (string) $assistant->getKey(),
            'Signup',
            ['fields' => [['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name'], 'required' => true]]],
        );
        $definition = FlowDefinition::query()->create([
            'tenant_id' => self::TENANT_ID,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Form flow',
            'nodes'     => [['id' => self::NODE_ID, 'type' => 'form', 'version' => 1, 'config' => ['form_id' => (string) $form->getKey()]]],
            'edges'     => [],
            'is_active' => true,
        ]);

        $session = FlowSession::query()->create([
            'tenant_id'          => self::TENANT_ID,
            'assistant_id'       => $assistant->getKey(),
            'contact_id'         => $contact->getKey(),
            'flow_definition_id' => $definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => self::NODE_ID,
            'state'              => ['system' => ['form' => [self::NODE_ID => [
                'form_id'      => (string) $form->getKey(),
                'form_version' => 1,
                'audience'     => FormLinkAudience::Hosted->value,
                'expires_at'   => CarbonImmutable::now()->addHour()->toIso8601String(),
            ]]]],
            'status'  => FlowSessionStatus::WaitingInput,
            'version' => 1,
        ]);

        $token = $this->app->make(FormLinkTokenService::class)->issue(
            new FormLinkBinding(self::TENANT_ID, (string) $session->getKey(), self::NODE_ID, 1),
            FormLinkAudience::Hosted,
            3600,
        )->token;

        $scope = LockScope::ofSession($session);
        $this->trackLockKey($scope->key());

        return [$session, $token, $scope];
    }
}
