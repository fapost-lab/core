<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Forms\Contracts\FormUsageInterface;
use App\Domains\Forms\DTOs\FormUsage;
use App\Domains\Forms\Models\Form;

/**
 * The flow runtime's answer to "who uses this form".
 *
 * A flow uses a form when its draft (a flow or a template, of the form's assistant) or its active published version has
 * a `form` node naming it; the active version matters on its own, since a draft may already have dropped the node a
 * published version still sends. A session uses it while it is still going — or not yet started — on any published
 * version that has such a node, whether or not it has reached the node yet: it may still send the form, or wait for
 * its answers.
 *
 * Node lists are narrowed in the database by the form id appearing anywhere in their text, then read node by node, so
 * a mention of the id in some other node's text never counts. Published versions carry no assistant, so they are read
 * across the tenant: an active version of another assistant naming the form is counted too, which only ever keeps a
 * form, never loses one. Sessions are the form's assistant's: no other assistant's session can send it.
 *
 * The check takes no lock against a publish running at the same moment: a version that starts sending a form deleted
 * in between leaves its `form` node by `error` (`form_not_found`) instead of sending.
 */
final readonly class FlowFormUsage implements FormUsageInterface
{
    public function usageOf(Form $form): FormUsage
    {
        $formId = mb_strtolower((string) $form->getKey());

        $draftFlows = FlowDraft::query()
            ->where('assistant_id', $form->assistant_id)
            ->whereRaw('LOWER(CAST(nodes AS TEXT)) LIKE ?', ['%' . $formId . '%'])
            ->get(['id', 'flow_id', 'nodes'])
            ->filter(static fn (FlowDraft $draft): bool => self::sends(is_array($draft->nodes) ? $draft->nodes : [], $formId))
            ->map(static fn (FlowDraft $draft): string => (string) $draft->flow_id)
            ->all();

        $definitions = FlowDefinition::query()
            ->whereRaw('LOWER(CAST(nodes AS TEXT)) LIKE ?', ['%' . $formId . '%'])
            ->get(['id', 'flow_id', 'nodes', 'is_active'])
            ->filter(static fn (FlowDefinition $definition): bool => self::sends(is_array($definition->nodes) ? $definition->nodes : [], $formId));

        $activeFlows = $definitions
            ->filter(static fn (FlowDefinition $definition): bool => true === $definition->is_active)
            ->map(static fn (FlowDefinition $definition): string => (string) $definition->flow_id)
            ->all();

        $definitionIds = array_values($definitions->map(static fn (FlowDefinition $definition): string => (string) $definition->getKey())->all());

        $sessions = [] === $definitionIds
            ? 0
            : FlowSession::query()
                ->where('assistant_id', $form->assistant_id)
                ->whereIn('flow_definition_id', $definitionIds)
                ->whereIn('status', [FlowSessionStatus::Pending->value, ...FlowSessionStatus::inFlightValues()])
                ->count();

        return new FormUsage(
            flows: count(array_unique([...array_values($draftFlows), ...array_values($activeFlows)])),
            sessions: $sessions,
        );
    }

    /**
     * @param  array<array-key, mixed>  $nodes
     */
    private static function sends(array $nodes, string $formId): bool
    {
        foreach ($nodes as $node) {
            if (! is_array($node) || FormNodeHandler::TYPE !== ($node['type'] ?? null)) {
                continue;
            }

            $config = is_array($node['config'] ?? null) ? $node['config'] : [];
            $id     = $config[FormNodeHandler::CONFIG_FORM_ID] ?? null;

            if (is_string($id) && mb_strtolower(mb_trim($id)) === $formId) {
                return true;
            }
        }

        return false;
    }
}
