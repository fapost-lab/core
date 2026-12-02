<?php

declare(strict_types=1);

namespace Tests\Feature\Forms;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Concurrency\LockScope;
use App\Domains\Flow\Contracts\FlowExecutionGuardInterface;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Exceptions\SessionLockTimeoutException;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Orchestration\FormSubmissionResumer;
use App\Domains\Flow\State\SystemStateKeys;
use App\Domains\Forms\DTOs\FormLinkBinding;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormLinkTokenUse;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use App\Jobs\Flow\ContinueAfterFormSubmissionJob;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FeatureTestCase;
use Tests\Support\TelegramInitDataSigner;

/**
 * The form submission path: the Mini App's `POST tma/api/forms/{form}/submit` and the hosted page's `POST f/submit`.
 *
 * A session parked `waiting_input` at a `form` node is seeded with the marker the node writes; a submission records
 * `submission` in that marker under the session's lock and queues the continuation, which runs the node out by
 * `submitted` exactly once.
 */
final class FormSubmissionEndpointsTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private const string NODE_ID = 'form-1';

    private const string BOT_TOKEN = '123456:feature-bot-token';

    private const string MARKER = SystemStateKeys::FORM_PREFIX . '.' . self::NODE_ID;

    private Assistant $assistant;

    private Contact $contact;

    private Form $form;

    private FlowSession $session;

    /** @var list<string> */
    private array $lockedScopes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());

        $this->assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID, 'default_language' => 'en']);
        $this->contact   = Contact::factory()->forTenant(self::TENANT_ID)->create(['external_id' => '42']);
        $this->form      = $this->app->make(FormRepository::class)->create(
            (string) $this->assistant->getKey(),
            'Signup',
            ['fields' => [
                ['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name'], 'required' => true],
                ['id' => 'f_age', 'type' => 'number', 'label' => ['en' => 'Age']],
            ]],
        );

        $this->recordLocks();
    }

    public function test_a_hosted_submission_is_recorded_under_the_contacts_lock_and_its_continuation_queued(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);

        $response = $this->hosted($token, ['f_name' => 'Jane', 'f_age' => '31', 'extra' => 'dropped']);

        $tokenId = $this->tokenId($token, FormLinkAudience::Hosted);
        $response->assertOk()->assertExactJson(['status' => 'accepted', 'submission_id' => $tokenId]);

        $this->session->refresh();
        $this->assertSame(FlowSessionStatus::WaitingInput, $this->session->status);
        $this->assertSame($tokenId, data_get($this->session->state, self::MARKER . '.submission.id'));
        $this->assertEquals(['f_name' => 'Jane', 'f_age' => 31], data_get($this->session->state, self::MARKER . '.submission.answers'));
        $this->assertSame(1, FormLinkTokenUse::query()->count());
        $this->assertSame([(new LockScope(self::TENANT_ID, (string) $this->contact->getKey(), (string) $this->assistant->getKey()))->key()], $this->lockedScopes);

        Queue::assertPushed(ContinueAfterFormSubmissionJob::class, fn (ContinueAfterFormSubmissionJob $job): bool => $job->sessionId === (string) $this->session->getKey()
            && self::NODE_ID === $job->nodeId
            && $job->submissionId === $tokenId
            && 'flow.execution' === $job->queue);
    }

    public function test_the_continuation_runs_the_node_out_by_submitted_once_and_saves_the_answers(): void
    {
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);

        // The queue is sync here: the continuation runs once the submission is committed.
        $this->hosted($token, ['f_name' => 'Jane'])->assertOk();

        $this->session->refresh();
        $this->assertSame(FlowSessionStatus::Ended, $this->session->status);
        $this->assertSame('Jane', data_get($this->session->state, 'flow.answers.f_name'));
        $this->assertNull(data_get($this->session->state, self::MARKER));
        $version = $this->session->version;

        // A repeat — double submit, a network retry — is answered the same and moves nothing.
        $this->hosted($token, ['f_name' => 'Jane'])->assertOk()->assertJsonPath('status', 'accepted');
        // A stale continuation is a no-op.
        $this->app->make(FormSubmissionResumer::class)->continue((string) $this->session->getKey(), self::NODE_ID, $this->tokenId($token, FormLinkAudience::Hosted));

        $this->assertSame($version, $this->session->refresh()->version);
        $this->assertSame(FlowSessionStatus::Ended, $this->session->status);
    }

    public function test_a_second_submission_of_one_link_with_other_answers_changes_nothing(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Telegram);
        $token = $this->token(FormLinkAudience::Telegram);

        $this->telegram($token, ['f_name' => 'Jane'])->assertOk();
        $this->telegram($token, ['f_name' => 'Mallory'])->assertOk()->assertJsonPath('status', 'accepted');

        $this->assertSame('Jane', data_get($this->session->refresh()->state, self::MARKER . '.submission.answers.f_name'));
        $this->assertSame(1, FormLinkTokenUse::query()->count());
        // A submission recorded and not yet taken gets its continuation queued again, which takes it once.
        Queue::assertPushed(ContinueAfterFormSubmissionJob::class, 2);
    }

    public function test_invalid_answers_get_messages_per_field_and_burn_no_link(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);

        $response = $this->hosted($token, ['f_age' => 'not a number']);

        $response->assertUnprocessable()->assertJsonPath('status', 'invalid');
        $this->assertNotEmpty($response->json('errors.f_name'));
        $this->assertNotEmpty($response->json('errors.f_age'));
        $this->assertSame(0, FormLinkTokenUse::query()->count());
        $this->assertNull(data_get($this->session->refresh()->state, self::MARKER . '.submission'));
        Queue::assertNothingPushed();

        $this->hosted($token, ['f_name' => 'Jane'])->assertOk();
    }

    public function test_a_mini_app_submission_must_come_from_the_sessions_contact_on_its_assistants_bot(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Telegram);
        $token = $this->token(FormLinkAudience::Telegram);

        $this->contact->forceFill(['external_id' => '777'])->save();
        $this->telegram($token, ['f_name' => 'Jane'])->assertForbidden();

        $this->contact->forceFill(['external_id' => '42'])->save();
        $this->createChannel(['token' => '999:other-bot']);
        $this->telegram($token, ['f_name' => 'Jane'], '999:other-bot')->assertForbidden();

        $this->assertSame(0, FormLinkTokenUse::query()->count());
        $this->telegram($token, ['f_name' => 'Jane'])->assertOk();
    }

    public function test_a_mini_app_submission_for_another_form_or_with_a_hosted_link_is_not_found(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Telegram);

        $this->telegram($this->token(FormLinkAudience::Telegram), ['f_name' => 'Jane'], formId: (string) Str::uuid())->assertNotFound();
        $this->telegram($this->token(FormLinkAudience::Hosted), ['f_name' => 'Jane'])->assertNotFound();
        $this->hosted($this->token(FormLinkAudience::Telegram), ['f_name' => 'Jane'])->assertNotFound();
        $this->hosted('v1.garbage.token', ['f_name' => 'Jane'])->assertNotFound();

        Queue::assertNothingPushed();
    }

    public function test_an_expired_link_is_gone_and_a_session_that_moved_on_is_a_conflict(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted, 60);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));
        $this->hosted($token, ['f_name' => 'Jane'])->assertStatus(410)->assertJsonPath('status', 'expired');
        CarbonImmutable::setTestNow();

        $fresh = $this->token(FormLinkAudience::Hosted);
        $this->session->forceFill(['status' => FlowSessionStatus::Completed])->save();
        $this->hosted($fresh, ['f_name' => 'Jane'])->assertConflict()->assertJsonPath('status', 'closed');

        $this->assertSame(0, FormLinkTokenUse::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_busy_session_asks_for_a_retry(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Hosted);
        $this->app->instance(FlowExecutionGuardInterface::class, new class () implements FlowExecutionGuardInterface {
            public function run(string $tenantId, string $contactId, string $assistantId, Closure $callback): mixed
            {
                throw new SessionLockTimeoutException('busy');
            }

            public function runInScope(LockScope $scope, Closure $callback): mixed
            {
                throw new SessionLockTimeoutException($scope->key());
            }
        });

        $this->hosted($this->token(FormLinkAudience::Hosted), ['f_name' => 'Jane'])
            ->assertStatus(503)
            ->assertHeader('Retry-After', '2');

        $this->assertSame(0, FormLinkTokenUse::query()->count());
    }

    public function test_a_malformed_body_is_refused_before_the_submission_path(): void
    {
        $this->postJson('/f/submit', ['answers' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors(['token', 'answers']);

        // A plain form post, as a page without scripts would send, gets the same JSON and no redirect.
        $this->post('/f/submit', ['answers' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors(['token']);
    }

    public function test_a_signed_link_of_another_tenant_session_or_version_moves_nothing(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Hosted);
        $tokens = $this->app->make(FormLinkTokenService::class);
        $issue  = static fn (string $tenantId, string $sessionId, string $nodeId, int $version): string => $tokens
            ->issue(new FormLinkBinding($tenantId, $sessionId, $nodeId, $version), FormLinkAudience::Hosted, 3600)->token;
        $sessionId = (string) $this->session->getKey();

        // Another tenant, though it names this session.
        $this->hosted($issue('00000000-0000-0000-0000-000000000002', $sessionId, self::NODE_ID, 1), ['f_name' => 'Jane'])->assertNotFound();
        // A session that does not exist here.
        $this->hosted($issue(self::TENANT_ID, (string) Str::uuid(), self::NODE_ID, 1), ['f_name' => 'Jane'])->assertNotFound();
        // This session and node, another form version than the one the session sent.
        $this->hosted($issue(self::TENANT_ID, $sessionId, self::NODE_ID, 2), ['f_name' => 'Jane'])->assertNotFound();
        // A node the session no longer waits at: an old link.
        $this->hosted($issue(self::TENANT_ID, $sessionId, 'form-0', 1), ['f_name' => 'Jane'])->assertConflict();

        $this->assertSame(0, FormLinkTokenUse::query()->count());
        $this->assertNull(data_get($this->session->refresh()->state, self::MARKER . '.submission'));
        Queue::assertNothingPushed();
    }

    /**
     * Parks the session `waiting_input` at the form node with the marker the node writes when it sends the link.
     */
    private function park(FormLinkAudience $audience): void
    {
        $definition = FlowDefinition::query()->create([
            'tenant_id' => self::TENANT_ID,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Form flow',
            'nodes'     => [
                ['id' => self::NODE_ID, 'type' => 'form', 'version' => 1, 'config' => [
                    'form_id'      => (string) $this->form->getKey(),
                    'text'         => 'Fill it in',
                    'button_label' => 'Open',
                    'ttl_seconds'  => 3600,
                    'save_to'      => ['name' => 'answers', 'storage' => 'session'],
                ]],
                ['id' => 'done', 'type' => 'end', 'version' => 1, 'config' => ['status' => 'success']],
            ],
            'edges'     => [['id' => 'e1', 'from' => self::NODE_ID, 'to' => 'done', 'handle' => 'submitted']],
            'is_active' => true,
        ]);

        $this->session = FlowSession::query()->create([
            'tenant_id'          => self::TENANT_ID,
            'assistant_id'       => $this->assistant->getKey(),
            'contact_id'         => $this->contact->getKey(),
            'flow_definition_id' => $definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => self::NODE_ID,
            'state'              => ['system' => ['form' => [self::NODE_ID => [
                'form_id'      => (string) $this->form->getKey(),
                'form_version' => 1,
                'audience'     => $audience->value,
                'expires_at'   => CarbonImmutable::now()->addHour()->toIso8601String(),
            ]]]],
            'status'  => FlowSessionStatus::WaitingInput,
            'version' => 1,
        ]);

        $this->createChannel(['token' => self::BOT_TOKEN, 'assistant_id' => $this->assistant->getKey()]);
    }

    private function token(FormLinkAudience $audience, int $ttlSeconds = 3600): string
    {
        return $this->app->make(FormLinkTokenService::class)->issue(
            new FormLinkBinding(self::TENANT_ID, (string) $this->session->getKey(), self::NODE_ID, 1),
            $audience,
            $ttlSeconds,
        )->token;
    }

    private function tokenId(string $token, FormLinkAudience $audience): string
    {
        return (string) $this->app->make(FormLinkTokenService::class)->inspect($token, $audience)->claims?->tokenId;
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function hosted(string $token, array $answers): TestResponse
    {
        return $this->postJson('/f/submit', ['token' => $token, 'answers' => $answers]);
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function telegram(string $token, array $answers, ?string $botToken = null, ?string $formId = null): TestResponse
    {
        return $this->postJson(
            '/tma/api/forms/' . ($formId ?? (string) $this->form->getKey()) . '/submit',
            ['token' => $token, 'answers' => $answers],
            ['X-Telegram-Init-Data' => TelegramInitDataSigner::freshFor($botToken ?? self::BOT_TOKEN)],
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createChannel(array $attributes): Channel
    {
        return Channel::withoutEvents(fn (): Channel => Channel::factory()->create($attributes));
    }

    /**
     * Records the scope of every lock the submission path takes, and runs the callback.
     */
    private function recordLocks(): void
    {
        $scopes = &$this->lockedScopes;

        $this->app->instance(FlowExecutionGuardInterface::class, new class ($scopes) implements FlowExecutionGuardInterface {
            /** @param  list<string>  $scopes */
            public function __construct(private array &$scopes)
            {
            }

            public function run(string $tenantId, string $contactId, string $assistantId, Closure $callback): mixed
            {
                return $this->runInScope(new LockScope($tenantId, $contactId, $assistantId), $callback);
            }

            public function runInScope(LockScope $scope, Closure $callback): mixed
            {
                $this->scopes[] = $scope->key();

                return $callback();
            }
        });
    }
}
