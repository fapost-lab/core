<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Flow;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Channels\Contracts\ChannelRegistryInterface;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Contracts\ContactDeliveryChannelInterface;
use App\Domains\Flow\Contracts\MessageSenderInterface;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Registry\NodeHandlerRegistry;
use App\Domains\Flow\State\SystemStateKeys;
use App\Domains\Flow\State\SystemStateNamespacePolicy;
use App\Domains\Forms\DTOs\FormLinkBinding;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Fapost\Foundation\DTO\IncomingMessage;
use Fapost\Foundation\DTO\IncomingMessageType;
use Fapost\Foundation\DTO\NodeExecutionContext;
use Fapost\Foundation\DTO\NodeExecutionResult;
use Fapost\Foundation\DTO\NodeExecutionStatus;
use Fapost\Foundation\Flow\Enums\NodeContextRequirement;
use Fapost\Foundation\Messaging\ChannelCapabilities;
use Fapost\Foundation\Messaging\ChannelCapability;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Feature\FeatureTestCase;

/**
 * Covers {@see FormNodeHandler}: the first visit that issues the link and sends it (a Mini App button where the channel
 * opens one over https, the hosted link otherwise), the later visits that wait, time out or take the submission, and
 * the refusals. The submission path that writes `submission` into the marker is a later item; here it is seeded.
 */
final class FormNodeHandlerTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private const string NODE_ID = 'form-1';

    private const string MARKER = SystemStateKeys::FORM_PREFIX . '.' . self::NODE_ID;

    private MockInterface&MessageSenderInterface $sender;

    private ?string $channelType = 'telegram';

    private ChannelCapabilities $capabilities;

    private Assistant $assistant;

    private Contact $contact;

    private Form $form;

    private string $sessionId;

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = Tenant::query()->firstOrFail();
        $this->app->make(TenantContextInterface::class)->set($tenant);
        config(['tenancy.resolution' => 'host', 'tenancy.base_domain' => 'fapost.test', 'app.url' => 'https://fapost.test']);

        $this->capabilities = new ChannelCapabilities([ChannelCapability::CallbackButtons, ChannelCapability::WebAppButtons]);
        $this->assistant    = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
        $this->contact      = Contact::factory()->forTenant(self::TENANT_ID)->create();
        $this->form         = $this->app->make(FormRepository::class)->create(
            (string) $this->assistant->getKey(),
            'Signup',
            ['fields' => [['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name']]]],
        );
        $this->sessionId = $this->createSession();

        $this->sender = Mockery::mock(MessageSenderInterface::class);
        $this->sender->shouldReceive('send')->andReturnUsing(function (string $tenantId, string $contactId, string $sessionId, array $payload): string {
            $this->sent[] = $payload;

            return 'ext-' . count($this->sent);
        })->byDefault();
    }

    public function test_it_is_registered_needs_a_contact_and_may_write_its_marker(): void
    {
        $handler = $this->handler();

        $this->assertTrue($this->app->make(NodeHandlerRegistry::class)->has(FormNodeHandler::TYPE, 1));
        $this->assertSame(NodeContextRequirement::Contact, $handler->contextRequirement());
        $this->app->make(SystemStateNamespacePolicy::class)->assertWriteAllowed(FormNodeHandler::TYPE, self::MARKER);
    }

    public function test_the_node_is_built_without_an_application_key_and_only_sending_needs_one(): void
    {
        // `composer install` and an image build boot the application with no APP_KEY: `app.key` is null.
        config(['app.key' => null]);

        $this->assertInstanceOf(FormNodeHandler::class, $this->app->make(NodeHandlerRegistry::class)->resolve(FormNodeHandler::TYPE, 1));

        $result = $this->execute();

        $this->assertSame(FormNodeHandler::ERROR, $result->sourceHandle);
        $this->assertSame('link_failure', $result->metadata['error_type']);
        $this->assertSame([], $this->sent);
    }

    public function test_a_telegram_contact_gets_a_mini_app_button_whose_token_is_bound_to_the_sessions_version(): void
    {
        $result = $this->execute();

        $this->assertSame(NodeExecutionStatus::Waiting, $result->status);
        $this->assertCount(1, $this->sent);

        $payload = $this->sent[0];
        $this->assertSame('text_with_keyboard', $payload['content_type']);
        $this->assertSame('inline', $payload['keyboard_mode']);
        $this->assertSame('Please fill this in', $payload['text']);
        $this->assertSame(self::NODE_ID, $payload['node_id']);
        $this->assertSame('idem-1', $payload['idempotency_key']);
        $this->assertCount(1, $payload['buttons']);
        $this->assertSame('Open', $payload['buttons'][0]['label']);

        $url    = $payload['buttons'][0]['web_app_url'];
        $prefix = 'https://' . Tenant::query()->firstOrFail()->slug . '.fapost.test/tma/form/' . $this->form->getKey() . '?token=';
        $this->assertStringStartsWith($prefix, $url);

        $token        = urldecode(mb_substr($url, mb_strlen($prefix)));
        $verification = $this->app->make(FormLinkTokenService::class)->verify(
            $token,
            FormLinkAudience::Telegram,
            new FormLinkBinding(self::TENANT_ID, $this->sessionId, self::NODE_ID, 1),
        );
        $this->assertTrue($verification->isValid());

        $marker = $result->stateChanges[self::MARKER];
        $this->assertSame((string) $this->form->getKey(), $marker['form_id']);
        $this->assertSame(1, $marker['form_version']);
        $this->assertSame('telegram', $marker['audience']);
        $this->assertEqualsWithDelta(CarbonImmutable::now()->addSeconds(600)->getTimestamp(), CarbonImmutable::make($marker['expires_at'])?->getTimestamp(), 5);
        $this->assertStringNotContainsString($token, (string) json_encode([$result->stateChanges, $result->metadata]));
        $this->assertSame([self::NODE_ID => 'ext-1'], $result->stateChanges[SystemStateKeys::SENT_MESSAGES]);
    }

    public function test_a_channel_without_web_app_buttons_gets_the_single_use_hosted_link(): void
    {
        $this->channelType  = 'whatsapp';
        $this->capabilities = new ChannelCapabilities([ChannelCapability::CallbackButtons]);

        $result = $this->execute();

        $this->assertSame('hosted', $result->stateChanges[self::MARKER]['audience']);
        $this->assertSame('text', $this->sent[0]['content_type']);

        $prefix = 'https://' . Tenant::query()->firstOrFail()->slug . '.fapost.test/f/';
        $this->assertStringStartsWith("Please fill this in\n\n" . $prefix, $this->sent[0]['text']);

        $token = mb_substr($this->sent[0]['text'], mb_strlen("Please fill this in\n\n" . $prefix));
        $this->assertTrue($this->app->make(FormLinkTokenService::class)->verify(
            $token,
            FormLinkAudience::Hosted,
            new FormLinkBinding(self::TENANT_ID, $this->sessionId, self::NODE_ID, 1),
        )->isValid());
    }

    public function test_a_tenant_without_https_gets_the_hosted_link_even_in_telegram(): void
    {
        config(['app.url' => 'http://fapost.test']);

        $result = $this->execute();

        $this->assertSame('hosted', $result->stateChanges[self::MARKER]['audience']);
        $this->assertSame('text', $this->sent[0]['content_type']);
    }

    public function test_a_message_before_the_link_expires_keeps_the_node_waiting_and_sends_nothing(): void
    {
        $result = $this->execute(state: $this->marker(CarbonImmutable::now()->addHour()), incoming: $this->text('hello'));

        $this->assertSame(NodeExecutionStatus::Waiting, $result->status);
        $this->assertSame([], $result->stateChanges);
        $this->assertSame([], $this->sent);
    }

    public function test_a_message_after_the_link_expired_leaves_by_timeout(): void
    {
        $result = $this->execute(state: $this->marker(CarbonImmutable::now()->subSecond()), incoming: $this->text('hello'));

        $this->assertSame(NodeExecutionStatus::Executed, $result->status);
        $this->assertSame(FormNodeHandler::TIMEOUT, $result->sourceHandle);
        $this->assertSame([self::MARKER => null], $result->stateChanges);
        $this->assertSame([], $this->sent);
    }

    public function test_a_submission_is_saved_to_the_json_variable_and_leaves_by_submitted(): void
    {
        $state                                                = $this->marker(CarbonImmutable::now()->addHour());
        $state['system']['form'][self::NODE_ID]['submission'] = ['id' => 'sub-1', 'answers' => ['f_name' => 'Ann', 'f_age' => 30]];

        $result = $this->execute(
            config: ['save_to' => ['name' => 'signup', 'storage' => 'session']],
            state: $state,
        );

        $this->assertSame(FormNodeHandler::SUBMITTED, $result->sourceHandle);
        $this->assertSame(['f_name' => 'Ann', 'f_age' => 30], $result->stateChanges['flow.signup']);
        $this->assertNull($result->stateChanges[self::MARKER]);
        $this->assertSame('sub-1', $result->metadata['submission_id']);
        $this->assertArrayNotHasKey('f_name', $result->metadata);
        $this->assertSame([], $this->sent);
    }

    public function test_a_form_of_another_assistant_is_an_error_and_nothing_is_sent(): void
    {
        $theirs = $this->app->make(FormRepository::class)->create(
            (string) Assistant::factory()->create(['tenant_id' => self::TENANT_ID])->getKey(),
            'Theirs',
            ['fields' => [['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name']]]],
        );

        $result = $this->execute(config: [FormNodeHandler::CONFIG_FORM_ID => (string) $theirs->getKey()]);

        $this->assertSame(FormNodeHandler::ERROR, $result->sourceHandle);
        $this->assertSame('form_not_found', $result->metadata['error_type']);
        $this->assertSame([], $this->sent);
    }

    public function test_a_contact_without_a_channel_is_an_error(): void
    {
        $this->channelType = null;

        $result = $this->execute();

        $this->assertSame(FormNodeHandler::ERROR, $result->sourceHandle);
        $this->assertSame('send_failure', $result->metadata['error_type']);
        $this->assertSame([], $this->sent);
    }

    public function test_a_failed_send_is_an_error_and_leaves_no_marker(): void
    {
        $this->sender->shouldReceive('send')->andThrow(new RuntimeException('provider down'));

        $result = $this->execute();

        $this->assertSame(FormNodeHandler::ERROR, $result->sourceHandle);
        $this->assertSame('send_failure', $result->metadata['error_type']);
        $this->assertArrayNotHasKey(self::MARKER, $result->stateChanges);
    }

    public function test_the_config_is_validated(): void
    {
        $handler = $this->handler();

        $codes = static fn (array $config): array => array_map(
            static fn ($issue): string => $issue->code,
            $handler->validate(['config' => $config]),
        );

        $this->assertSame([], $codes([
            FormNodeHandler::CONFIG_FORM_ID => (string) Str::uuid(),
            'text'                          => ['en' => 'Fill in'],
            'button_label'                  => 'Open',
            'ttl_seconds'                   => 3600,
            'save_to'                       => ['name' => 'signup', 'storage' => 'session', 'type' => 'json'],
        ]));
        $this->assertSame(
            ['form_required', 'text_required', 'button_label_required', 'ttl_out_of_range'],
            $codes(['ttl_seconds' => 30]),
        );
        $this->assertSame(
            ['form_id_invalid', 'save_to_session_only', 'save_to_type_json'],
            $codes([
                FormNodeHandler::CONFIG_FORM_ID => 'not-a-form',
                'text'                          => 'Fill in',
                'button_label'                  => 'Open',
                'ttl_seconds'                   => 3600,
                'save_to'                       => ['name' => 'signup', 'storage' => 'contact', 'type' => 'text'],
            ]),
        );
    }

    public function test_the_profile_field_mapping_is_validated(): void
    {
        $handler = $this->handler();
        $base    = [
            FormNodeHandler::CONFIG_FORM_ID => (string) Str::uuid(),
            'text'                          => 'Fill in',
            'button_label'                  => 'Open',
            'ttl_seconds'                   => 3600,
            'save_to'                       => ['name' => 'signup', 'storage' => 'session', 'type' => 'json', 'group' => null],
        ];
        $issues = static fn (mixed $mapping): array => $handler->validate(['config' => [...$base, FormNodeHandler::CONFIG_CONTACT_MAPPING => $mapping]]);
        $codes  = static fn (mixed $mapping): array => array_map(static fn ($issue): string => $issue->code, $issues($mapping));

        $this->assertSame([], $codes(['email' => 'contact.email', 'city' => 'contact.address.city']));
        $this->assertSame([], $codes([]));
        $this->assertSame([], $codes(null));
        $this->assertSame([], $handler->validate(['config' => $base]));

        $this->assertSame(['contact_mapping_invalid'], $codes(['contact.email']));
        $this->assertSame(['contact_mapping_invalid'], $codes('email'));
        $this->assertSame(['contact_mapping_target_invalid'], $codes(['bad.key' => 'contact.email']));
        $this->assertSame(['contact_mapping_target_invalid'], $codes(['email' => 'email']));
        $this->assertSame(['contact_mapping_target_invalid'], $codes(['email' => 'contact.a.b.c']));
        $this->assertSame(['contact_mapping_target_invalid'], $codes(['email' => 'contact.']));
        $this->assertSame(['contact_mapping_target_invalid'], $codes(['email' => ['contact.email']]));

        $issue = $issues(['email' => 'contact.a.b.c', 'name' => 'contact.name'])[0];
        $this->assertSame('contact_mapping.email', $issue->field);
        $this->assertSame(['field' => 'email'], $issue->params);
        $this->assertSame(__('builder.node_issues.types.form.contact_mapping_target_invalid', ['field' => 'email'], 'en'), $issue->message);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $state
     */
    private function execute(array $config = [], array $state = [], ?IncomingMessage $incoming = null): NodeExecutionResult
    {
        return $this->handler()->execute(
            [
                'id'     => self::NODE_ID,
                'type'   => FormNodeHandler::TYPE,
                'config' => $config + [
                    FormNodeHandler::CONFIG_FORM_ID => (string) $this->form->getKey(),
                    'text'                          => ['en' => 'Please fill this in'],
                    'button_label'                  => ['en' => 'Open'],
                    'ttl_seconds'                   => 600,
                ],
            ],
            $state,
            new NodeExecutionContext(
                tenantId: self::TENANT_ID,
                contactId: (string) $this->contact->getKey(),
                sessionId: $this->sessionId,
                nodeId: self::NODE_ID,
                idempotencyKey: 'idem-1',
                platform: 'telegram',
                incoming: $incoming,
            ),
        );
    }

    private function handler(): FormNodeHandler
    {
        $delivery = Mockery::mock(ContactDeliveryChannelInterface::class);
        $delivery->shouldReceive('typeFor')->andReturnUsing(fn (): ?string => $this->channelType);

        $channels = Mockery::mock(ChannelRegistryInterface::class);
        $channels->shouldReceive('capabilities')->andReturnUsing(fn (): ChannelCapabilities => $this->capabilities);

        return $this->app->make(FormNodeHandler::class, [
            'deliveryChannel' => $delivery,
            'channels'        => $channels,
            'sender'          => $this->sender,
        ]);
    }

    /**
     * The marker of a form already sent, as the nested array the engine hands a handler.
     *
     * @return array<string, mixed>
     */
    private function marker(CarbonImmutable $expiresAt): array
    {
        return ['system' => ['form' => [self::NODE_ID => [
            'form_id'      => (string) $this->form->getKey(),
            'form_version' => 1,
            'audience'     => 'telegram',
            'expires_at'   => $expiresAt->toIso8601String(),
        ]]]];
    }

    private function text(string $text): IncomingMessage
    {
        return new IncomingMessage(
            updateId: 'u-1',
            externalUserId: '42',
            externalChatId: '42',
            text: $text,
            type: IncomingMessageType::Text,
            platform: 'telegram',
        );
    }

    private function createSession(): string
    {
        $flow = FlowDefinition::query()->create([
            'tenant_id' => self::TENANT_ID,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Form flow',
            'nodes'     => [],
            'edges'     => [],
            'is_active' => true,
        ]);

        return (string) FlowSession::query()->create([
            'tenant_id'          => self::TENANT_ID,
            'assistant_id'       => $this->assistant->getKey(),
            'contact_id'         => $this->contact->getKey(),
            'flow_definition_id' => $flow->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => self::NODE_ID,
            'state'              => [],
            'status'             => FlowSessionStatus::Active,
            'version'            => 0,
        ])->getKey();
    }
}
