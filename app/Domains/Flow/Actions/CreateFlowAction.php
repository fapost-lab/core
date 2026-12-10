<?php

declare(strict_types=1);

namespace App\Domains\Flow\Actions;

use App\Domains\Flow\Enums\EndStatus;
use App\Domains\Flow\Enums\FlowKind;
use App\Domains\Flow\Expression\Engines\TemplateEngine;
use App\Domains\Flow\Handlers\EndNodeHandler;
use App\Domains\Flow\Handlers\TemplateOutputNodeHandler;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Services\RecordLimitWatch;
use Fapost\Foundation\Quota\Contracts\RecordQuotaInterface;
use Fapost\Foundation\Quota\Exceptions\RecordLimitReachedException;
use Illuminate\Support\Str;

/**
 * Creates a new flow draft seeded with a terminal `end` node (status=success), or a template (`kind`)
 * seeded with one output.
 * Authors always need a terminal — seeding it removes the empty-canvas state
 * and gives the builder a real, selectable End node to configure instead of a
 * decorative placeholder. A caller that already has a graph (the load-test seed) passes `nodes`
 * and `edges` instead.
 */
final readonly class CreateFlowAction
{
    public function __construct(
        private TenantContextInterface $tenantContext,
        private RecordQuotaInterface $recordQuota,
        private RecordLimitWatch $limitWatch,
    ) {
    }

    /**
     * This is the only place a flow is created: the current tenant's flow limit is checked here.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws RecordLimitReachedException when the tenant is at its flow limit
     */
    public function execute(array $data): FlowDraft
    {
        $countBefore = FlowDraft::countForLimit();

        $this->recordQuota->assertCanCreate(FlowDraft::LIMIT_KEY, $countBefore);

        $kind = $data['kind'] ?? FlowKind::Flow;
        $kind = $kind instanceof FlowKind ? $kind : FlowKind::from((string) $kind);

        $draft = FlowDraft::create([
            'tenant_id'         => $this->tenantContext->get()->id,
            'flow_id'           => (string)Str::uuid(),
            'kind'              => $kind,
            'assistant_id'      => $data['assistant_id'],
            'content_group_id'  => $data['content_group_id'] ?? null,
            'name'              => $data['name'],
            'description'       => $data['description'] ?? null,
            'is_public'         => $data['is_public'] ?? true,
            'logging_enabled'   => $data['logging_enabled'] ?? false,
            'expression_engine' => $data['expression_engine'] ?? TemplateEngine::ID,
            'is_active'         => true,
            'nodes'             => $data['nodes'] ?? [$this->seedNode($kind)],
            'edges'             => $data['edges'] ?? [],
        ]);

        $this->limitWatch->afterSaved(FlowDraft::LIMIT_KEY, $countBefore);

        return $draft;
    }

    /**
     * A flow starts with an `end` node; a template with one output, its first named exit.
     *
     * @return array<string, mixed>
     */
    private function seedNode(FlowKind $kind): array
    {
        if (FlowKind::Template === $kind) {
            return [
                'id'      => Str::lower((string)Str::ulid()),
                'type'    => TemplateOutputNodeHandler::TYPE,
                'version' => 1,
                'config'  => [
                    TemplateOutputNodeHandler::CONFIG_NAME  => 'done',
                    TemplateOutputNodeHandler::CONFIG_LABEL => 'Done',
                ],
            ];
        }

        return [
            'id'      => Str::lower((string)Str::ulid()),
            'type'    => EndNodeHandler::TYPE,
            'version' => 1,
            'config'  => ['status' => EndStatus::Success->value],
        ];
    }
}
