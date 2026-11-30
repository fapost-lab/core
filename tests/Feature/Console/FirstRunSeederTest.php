<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Assistant\Models\Assistant;
use App\Domains\Channels\Enums\ChannelTypeEnum;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\ChannelContact;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Contracts\FlowOrchestratorInterface;
use App\Domains\Flow\Contracts\MessageSenderInterface as FlowMessageSenderInterface;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Onboarding\Enums\CoreOnboardingStep;
use App\Domains\Onboarding\Services\OnboardingState;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantSwitcher;
use Database\Seeders\DemoContentSeeder;
use Database\Seeders\FirstRunSeeder;
use Fapost\Foundation\DTO\IncomingMessage;
use Fapost\Foundation\DTO\IncomingMessageType;
use Fapost\Foundation\Messaging\DeliveryResult;
use Fapost\Foundation\Messaging\MessageSenderInterface as OutboundMessageSenderInterface;
use Fapost\Foundation\Messaging\OutboundMessage;
use Fapost\Foundation\Quota\Contracts\TenantLimitsInterface;
use Fapost\Foundation\Quota\Exceptions\RecordLimitReachedException;
use RuntimeException;
use Tests\Feature\FeatureTestCase;
use Tests\Support\FakeTenantLimits;

/**
 * The first-run seed gives the tenant `platform:install` created an assistant that answers a message: its default
 * flow is published and starts for a contact who writes with no session open. The answer is checked through the
 * orchestrator and the real flow sender; only the outbound sender at the channel edge is a recorder.
 */
final class FirstRunSeederTest extends FeatureTestCase
{
    private FirstRunRecordingOutboundSender $outbound;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outbound = new FirstRunRecordingOutboundSender();
        $this->app->instance(OutboundMessageSenderInterface::class, $this->outbound);
        // The scoped flow sender may already hold the real outbound sender (the first test of a process boots it).
        $this->app->forgetInstance(FlowMessageSenderInterface::class);
    }

    public function test_the_seeded_assistant_answers_a_message_and_echoes_the_next_one(): void
    {
        $tenant = Tenant::query()->firstOrFail();

        // As provisioning leaves a new tenant: held in the setup wizard, where a person confirmed the languages.
        $this->app->make(TenantSwitcher::class)->runForTenant($tenant, function (): void {
            $this->app->make(OnboardingState::class)->start();
            $this->app->make(OnboardingState::class)->confirm(CoreOnboardingStep::Languages->value);
            $this->assertTrue($this->app->make(OnboardingState::class)->isPending());
        });

        $this->seed(FirstRunSeeder::class);

        $this->app->make(TenantSwitcher::class)->runForTenant($tenant, function () use ($tenant): void {
            $assistant = Assistant::query()->sole();

            $this->assertSame(FirstRunSeeder::ASSISTANT_NAME, $assistant->name);
            $this->assertNotNull($assistant->default_flow_id);
            $this->assertSame(1, FlowDefinition::query()->where('flow_id', $assistant->default_flow_id)->count());
            $this->assertSame(FirstRunSeeder::FLOW_NAME, FlowDraft::query()->where('flow_id', $assistant->default_flow_id)->value('name'));
            // A seeder that populates a tenant closes the wizard itself (onboarding ADR).
            $this->assertFalse($this->app->make(OnboardingState::class)->isPending());

            $contact = $this->contactOnChannelOf($assistant, (string) $tenant->id);
            $this->app->make(CurrentAssistantInterface::class)->set($assistant);
            $orchestrator = $this->app->make(FlowOrchestratorInterface::class);

            $orchestrator->handle($contact, $this->incomingText('u-1', 'hello'), (string) $assistant->getKey());
            $orchestrator->handle($contact, $this->incomingText('u-2', 'ping'), (string) $assistant->getKey());

            $this->assertSame(
                [FirstRunSeeder::GREETING, 'You wrote: ping. Write again to start over.'],
                array_map(static fn (OutboundMessage $message): ?string => $message->payload->text, $this->outbound->delivered),
            );
        });
    }

    public function test_a_tenant_that_already_has_an_assistant_is_left_as_it_is(): void
    {
        $tenant = Tenant::query()->firstOrFail();

        $this->app->make(TenantSwitcher::class)->runForTenant($tenant, function () use ($tenant): void {
            Assistant::factory()->create(['tenant_id' => (string) $tenant->id, 'name' => 'Existing']);
        });

        $this->seed(FirstRunSeeder::class);

        $this->app->make(TenantSwitcher::class)->runForTenant($tenant, function (): void {
            $this->assertSame(['Existing'], Assistant::query()->pluck('name')->all());
            $this->assertSame(0, FlowDraft::query()->count());
        });
    }

    public function test_it_refuses_a_tenant_whose_languages_nobody_confirmed_and_creates_nothing(): void
    {
        $tenant = Tenant::query()->firstOrFail();

        $this->app->make(TenantSwitcher::class)->runForTenant($tenant, function (): void {
            $this->app->make(OnboardingState::class)->start();
        });

        try {
            $this->seed(FirstRunSeeder::class);
            $this->fail('Unconfirmed languages should refuse the seed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('confirm the languages in the setup wizard', $exception->getMessage());
        }

        $this->app->make(TenantSwitcher::class)->runForTenant($tenant, function (): void {
            $this->assertSame(0, Assistant::query()->count());
            $this->assertSame(0, FlowDraft::query()->count());
            $this->assertTrue($this->app->make(OnboardingState::class)->isPending());
        });
    }

    public function test_a_run_that_fails_half_way_leaves_no_assistant_behind(): void
    {
        $this->confirmLanguages();
        $this->app->instance(TenantLimitsInterface::class, new FakeTenantLimits(['flows' => 0]));

        try {
            $this->seed(FirstRunSeeder::class);
            $this->fail('The flow limit should refuse the seed.');
        } catch (RecordLimitReachedException) {
        }

        $this->app->make(TenantSwitcher::class)->runForTenant(Tenant::query()->firstOrFail(), function (): void {
            $this->assertSame(0, Assistant::query()->count());
        });
    }

    public function test_it_refuses_an_installation_without_a_tenant(): void
    {
        Tenant::query()->delete();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('platform:install');

        $this->seed(FirstRunSeeder::class);
    }

    public function test_it_refuses_an_installation_with_several_tenants(): void
    {
        Tenant::query()->create(['slug' => 'second', 'schema_name' => 'tenant_second', 'status' => 'active', 'config' => []]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('single-tenant');

        $this->seed(FirstRunSeeder::class);
    }

    public function test_the_demo_content_seeder_works_on_a_tenant_without_an_assistant(): void
    {
        $this->seed(DemoContentSeeder::class);

        $tenant = Tenant::query()->firstOrFail();

        $this->app->make(TenantSwitcher::class)->runForTenant($tenant, function (): void {
            $this->assertSame([FirstRunSeeder::ASSISTANT_NAME], Assistant::query()->pluck('name')->all());
            $this->assertSame(1, FlowDefinition::query()->count());
        });
    }

    private function confirmLanguages(): void
    {
        $this->app->make(TenantSwitcher::class)->runForTenant(Tenant::query()->firstOrFail(), function (): void {
            $this->app->make(OnboardingState::class)->confirm(CoreOnboardingStep::Languages->value);
        });
    }

    private function contactOnChannelOf(Assistant $assistant, string $tenantId): Contact
    {
        $contact = Contact::factory()->forTenant($tenantId)->create(['external_id' => 'first-run-chat']);

        $channel = Channel::withoutEvents(fn (): Channel => Channel::factory()->create([
            'assistant_id' => $assistant->getKey(),
            'tenant_id'    => $tenantId,
            'type'         => ChannelTypeEnum::Telegram,
            'token'        => 'bot-token',
            'is_active'    => true,
        ]));

        ChannelContact::query()->create([
            'contact_id'          => $contact->getKey(),
            'channel_id'          => $channel->getKey(),
            'last_interaction_at' => now(),
        ]);

        return $contact;
    }

    private function incomingText(string $updateId, string $text): IncomingMessage
    {
        return new IncomingMessage(
            updateId: $updateId,
            externalUserId: 'first-run-user',
            externalChatId: 'first-run-chat',
            text: $text,
            type: IncomingMessageType::Text,
            platform: 'telegram',
        );
    }
}

/**
 * Records what reaches the channel edge, delivering each idempotency key once as the real sender does.
 */
final class FirstRunRecordingOutboundSender implements OutboundMessageSenderInterface
{
    /** @var list<OutboundMessage> */
    public array $delivered = [];

    /** @var array<string, true> */
    private array $seen = [];

    public function send(OutboundMessage $message): DeliveryResult
    {
        if (isset($this->seen[$message->idempotencyKey])) {
            return new DeliveryResult(sent: true, duplicate: true);
        }

        $this->seen[$message->idempotencyKey] = true;
        $this->delivered[]                    = $message;

        return new DeliveryResult(sent: true, providerMessageId: 'msg-' . count($this->delivered));
    }
}
