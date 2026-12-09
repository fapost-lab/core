<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Assistant\Services\StaffAssistantService;
use App\Domains\Flow\Contracts\FlowTriggerRepositoryInterface;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Enums\FlowTriggerType;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Flow\Models\FlowTrigger;
use App\Domains\Flow\Models\FlowWebhookEndpoint;
use App\Domains\Flow\Models\PersistentInlineButton;
use App\Domains\Flow\Services\Resolvers\MessageTriggerResolver;
use App\Domains\Grouping\Models\ContentGroup;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use Carbon\CarbonImmutable;
use Fapost\Foundation\Flow\DTO\TriggerContext;
use Illuminate\Support\Str;

/**
 * Deleting an assistant takes its flows out of service in the deleting transaction — no trigger of it fires for anyone
 * afterwards — and the erasure then deletes its drafts, versions, triggers, webhook addresses; and its content groups. The
 * neighbour assistant's flows are untouched.
 */
final class AssistantFlowErasureTest extends OwnerErasureTestCase
{
    public function test_a_deleted_assistants_flows_stop_at_once_and_are_erased_while_the_neighbours_stay(): void
    {
        $assistant = $this->assistant();
        $neighbour = $this->assistant();

        $own   = $this->flowOf($assistant, '/start');
        $other = $this->flowOf($neighbour, '/hello');

        // A version of the erased flow a neighbour's session still runs: the foreign key keeps it.
        $held = $this->version($own['draft'], 2, false);
        $this->flowSession($this->contact(), $neighbour, ['flow_definition_id' => $held->getKey(), 'flow_version' => 2]);

        // A persistent button holds its version too, but only a session keeps a version: the button of the unused
        // version goes with it, the button of the held version stays for the session still running it.
        $buttonOfUnused = $this->button($own['definition']);
        $buttonOfHeld   = $this->button((string) $held->getKey());

        $erasure = $this->deleteAndTakeErasure(fn () => $this->app->make(StaffAssistantService::class)->delete($assistant, self::TENANT_ID));

        // Stopped in the deleting transaction, before the erasure ran.
        $this->assertNull($this->resolveMessage($neighbour, '/start'), 'The deleted assistant\'s keyword must not start a flow for another assistant\'s contact.');
        $this->assertSame($other['flow_id'], $this->resolveMessage($neighbour, '/hello'));
        $this->assertSame([$other['schedule']], $this->dueScheduleIds());
        $this->assertFalse(FlowTrigger::query()->where('flow_id', $own['flow_id'])->where('is_active', true)->exists());
        $this->assertNull(FlowWebhookEndpoint::query()->find($own['endpoint']), 'The webhook address goes at once: its URL answers not found.');
        $this->assertNotNull(FlowWebhookEndpoint::query()->find($other['endpoint']));

        $done = $this->runUntilDone($erasure);

        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertSame(1, $done->counts['flows']);
        $this->assertSame(1, $done->counts['flow_versions']);

        $this->assertSame(0, FlowDraft::query()->where('flow_id', $own['flow_id'])->count());
        $this->assertSame(0, FlowTrigger::query()->where('flow_id', $own['flow_id'])->count());
        $this->assertNull(FlowDefinition::query()->find($own['definition']));
        $this->assertNotNull(FlowDefinition::query()->find($held->getKey()), 'A version a surviving session runs is kept.');
        $this->assertNull(PersistentInlineButton::query()->find($buttonOfUnused), 'The button of an erased version goes with it.');
        $this->assertNotNull(PersistentInlineButton::query()->find($buttonOfHeld), 'The button of a kept version stays for the session running it.');
        $this->assertNull(ContentGroup::query()->find($own['group']));

        $this->assertSame(1, FlowDraft::query()->where('flow_id', $other['flow_id'])->count());
        $this->assertSame(2, FlowTrigger::query()->where('flow_id', $other['flow_id'])->where('is_active', true)->count());
        $this->assertNotNull(FlowDefinition::query()->find($other['definition']));
        $this->assertNotNull(ContentGroup::query()->find($other['group']));
        $this->assertNotNull(FlowWebhookEndpoint::query()->find($other['endpoint']));
    }

    public function test_a_scheduled_run_of_the_deleted_assistant_not_started_yet_is_cancelled(): void
    {
        $assistant = $this->assistant();
        $neighbour = $this->assistant();
        $pending   = $this->flowSession(null, $assistant, ['status' => FlowSessionStatus::Pending]);
        $kept      = $this->flowSession(null, $neighbour, ['status' => FlowSessionStatus::Pending]);

        $this->deleteAndTakeErasure(fn () => $this->app->make(StaffAssistantService::class)->delete($assistant, self::TENANT_ID));

        $this->assertSame(FlowSessionStatus::Cancelled, $pending->fresh()?->status);
        $this->assertSame($pending->version + 1, $pending->fresh()?->version);
        $this->assertSame(FlowSessionStatus::Pending, $kept->fresh()?->status);
    }

    /**
     * A published flow of the assistant with a message trigger, a due schedule, a webhook address and a group.
     *
     * @return array{flow_id: string, draft: FlowDraft, definition: string, schedule: string, endpoint: string, group: string}
     */
    private function flowOf(Assistant $assistant, string $keyword): array
    {
        $group = ContentGroup::query()->create([
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $assistant->getKey(),
            'name'         => 'Group',
        ]);

        $draft = FlowDraft::factory()->create([
            'tenant_id'        => self::TENANT_ID,
            'assistant_id'     => $assistant->getKey(),
            'content_group_id' => $group->getKey(),
        ]);

        $definition = $this->version($draft, 1, true);

        $this->trigger($draft, FlowTriggerType::Message, ['keywords' => [$keyword], 'phrases' => []]);
        $schedule = $this->trigger($draft, FlowTriggerType::Schedule, ['cron' => '0 9 * * *', 'timezone' => 'UTC'], CarbonImmutable::now()->subMinute());
        $webhook  = mb_strtolower(Str::ulid()->toRfc4122());

        $endpoint = new FlowWebhookEndpoint();
        $endpoint->forceFill([
            'tenant_id'  => self::TENANT_ID,
            'flow_id'    => $draft->flow_id,
            'trigger_id' => $webhook,
            'token'      => Str::random(64),
        ])->save();

        return [
            'flow_id'    => (string) $draft->flow_id,
            'draft'      => $draft,
            'definition' => (string) $definition->getKey(),
            'schedule'   => $schedule,
            'endpoint'   => (string) $endpoint->getKey(),
            'group'      => (string) $group->getKey(),
        ];
    }

    private function button(string $definitionId): string
    {
        return (string) PersistentInlineButton::query()->create([
            'tenant_id'           => self::TENANT_ID,
            'contact_id'          => $this->contact()->getKey(),
            'external_message_id' => 'm-1',
            'original_session_id' => (string) Str::ulid(),
            'flow_definition_id'  => $definitionId,
            'node_id'             => 'send',
            'button_id'           => (string) Str::uuid(),
        ])->getKey();
    }

    private function version(FlowDraft $draft, int $version, bool $active): FlowDefinition
    {
        return FlowDefinition::query()->create([
            'tenant_id' => self::TENANT_ID,
            'flow_id'   => $draft->flow_id,
            'version'   => $version,
            'name'      => 'Flow',
            'nodes'     => [['id' => 'end', 'type' => 'end', 'version' => 1, 'config' => ['status' => 'success']]],
            'edges'     => [],
            'is_active' => $active,
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function trigger(FlowDraft $draft, FlowTriggerType $type, array $config, ?CarbonImmutable $nextRunAt = null): string
    {
        $trigger = new FlowTrigger();
        $trigger->forceFill([
            'id'           => mb_strtolower(Str::ulid()->toRfc4122()),
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $draft->assistant_id,
            'flow_id'      => $draft->flow_id,
            'type'         => $type,
            'is_active'    => true,
            'priority'     => 100,
            'config'       => $config,
            'next_run_at'  => $nextRunAt,
        ])->save();

        return (string) $trigger->getKey();
    }

    private function resolveMessage(Assistant $assistant, string $text): ?string
    {
        return $this->app->make(MessageTriggerResolver::class)->resolve(new TriggerContext(
            type: FlowTriggerType::Message->value,
            tenantId: self::TENANT_ID,
            assistantId: (string) $assistant->getKey(),
            payload: ['text' => $text],
        ))?->flowId;
    }

    /**
     * @return list<string>
     */
    private function dueScheduleIds(): array
    {
        $ids = [];

        foreach ($this->app->make(FlowTriggerRepositoryInterface::class)->dueSchedules(self::TENANT_ID, CarbonImmutable::now(), 10) as $trigger) {
            $ids[] = (string) $trigger->getKey();
        }

        return $ids;
    }
}
