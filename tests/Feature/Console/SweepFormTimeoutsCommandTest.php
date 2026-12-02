<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use Carbon\CarbonImmutable;
use Fapost\Foundation\Tenancy\Contracts\TenantAccessModeInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;
use Tests\Feature\FeatureTestCase;
use Tests\Support\FakeTenantAccessMode;

/**
 * `flow:sweep-form-timeouts` sweeps every active tenant that is not stopped through
 * {@see \App\Domains\Flow\Orchestration\FormTimeoutSweeper}; which sessions move is proven in `FormTimeoutSweeperTest`.
 */
final class SweepFormTimeoutsCommandTest extends FeatureTestCase
{
    public function test_an_expired_form_of_an_active_tenant_leaves_by_timeout(): void
    {
        $session = $this->expiredFormSession();

        $this->artisan('flow:sweep-form-timeouts')->assertExitCode(0);

        $this->assertSame(FlowSessionStatus::Ended, $session->refresh()->status);
    }

    public function test_a_stopped_tenant_is_skipped(): void
    {
        $this->app->instance(TenantAccessModeInterface::class, FakeTenantAccessMode::stopped());
        $session = $this->expiredFormSession();

        $this->artisan('flow:sweep-form-timeouts')->assertExitCode(0);

        $this->assertSame(FlowSessionStatus::WaitingInput, $session->refresh()->status);
    }

    public function test_it_is_scheduled_every_minute_without_overlapping(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(static fn (Event $event): bool => str_contains((string) $event->command, 'flow:sweep-form-timeouts'));

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(5, $event->expiresAt);
    }

    private function expiredFormSession(): FlowSession
    {
        $tenantId   = $this->app->make(TenantRepositoryInterface::class)->findAllActive()[0]->getId();
        $assistant  = Assistant::factory()->create(['tenant_id' => $tenantId, 'default_language' => 'en']);
        $contact    = Contact::factory()->forTenant($tenantId)->create();
        $definition = FlowDefinition::query()->create([
            'tenant_id' => $tenantId,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Form timeout',
            'nodes'     => [
                ['id' => 'ask', 'type' => 'form', 'version' => 1, 'config' => ['form_id' => (string) Str::uuid(), 'text' => 'Fill it in', 'button_label' => 'Open', 'ttl_seconds' => 3600]],
                ['id' => 'late', 'type' => 'end', 'version' => 1, 'config' => ['status' => 'failed']],
            ],
            'edges'     => [['id' => 'e1', 'from' => 'ask', 'to' => 'late', 'handle' => FormNodeHandler::TIMEOUT]],
            'is_active' => true,
        ]);

        return FlowSession::query()->create([
            'tenant_id'          => $tenantId,
            'assistant_id'       => $assistant->getKey(),
            'contact_id'         => $contact->getKey(),
            'flow_definition_id' => $definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => 'ask',
            'status'             => FlowSessionStatus::WaitingInput,
            'state'              => ['system' => ['form' => ['ask' => [
                'form_id'    => (string) Str::uuid(),
                'audience'   => 'hosted',
                'expires_at' => CarbonImmutable::now()->subMinutes(10)->toIso8601String(),
            ]]]],
            'version' => 1,
        ]);
    }
}
