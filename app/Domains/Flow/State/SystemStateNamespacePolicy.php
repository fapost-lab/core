<?php

declare(strict_types=1);

namespace App\Domains\Flow\State;

use App\Domains\Flow\Contracts\NodeHandlerRegistryInterface;
use App\Domains\Flow\Exceptions\StateNamespaceViolationException;
use Fapost\Foundation\Flow\Enums\StateNamespace;

/**
 * Runtime authority over which node types may write into which top-level
 * namespaces of {@code flow_sessions.state} (.ai/knowledge/domains/flow/RULES.md, state namespaces).
 *
 * The `system.*` and `rag.*` namespaces are guarded by explicit per-type
 * whitelists; `flow.*` and `call.*` accept writes from any handler (they hold
 * user-configured variable targets). `module.*` is read-only by contract
 * (DataAccessorInterface) and `contact.*` is a derived projection persisted
 * through ContactWriter — neither may ever appear in {@code stateChanges}.
 *
 * A Solution's namespace (named by its id) is writable only by node types the same Solution registered: the
 * owner of the node type, from the node handler registry, must equal the owner of the namespace. There is no
 * whitelist to maintain; Core's node types, and other Solutions', are refused.
 */
final class SystemStateNamespacePolicy
{
    /**
     * Node types allowed to write `system.*` keys (engine-owned markers:
     * sent-message ids, delay schedules, notify dispatch markers, input retry
     * counters, set_tag idempotency markers, the operator request a
     * request_operator node waits for, the question an ask_person node waits for, the attempt and send counters of an
     * auth_request challenge, the form a form node sent and waits for).
     */
    private const array SYSTEM_WRITERS = [
        'send_message',
        'input',
        'delay',
        'notify',
        'set_tag',
        'request_operator',
        'ask_person',
        'auth_request',
        'form',
    ];

    /**
     * Node types allowed to write `rag.*` keys.
     */
    private const array RAG_WRITERS = [
        'rag_query',
    ];

    /**
     * Namespaces open to any handler: user-configurable variable storage.
     */
    private const array OPEN_NAMESPACES = [
        StateNamespace::Flow->value,
        StateNamespace::Call->value,
    ];

    public function __construct(
        private readonly NodeHandlerRegistryInterface $nodes,
        private readonly StateNamespaceRegistry $namespaces,
    ) {
    }

    /**
     * Assert that {@code $nodeType} may write the namespaced state key.
     *
     * @throws StateNamespaceViolationException
     */
    public function assertWriteAllowed(string $nodeType, string $key): void
    {
        [$namespace] = explode('.', $key, 2);

        if (in_array($namespace, self::OPEN_NAMESPACES, true)) {
            return;
        }

        $allowed = match ($namespace) {
            StateNamespace::System->value => in_array($nodeType, self::SYSTEM_WRITERS, true),
            StateNamespace::Rag->value    => in_array($nodeType, self::RAG_WRITERS, true),
            default                       => $this->isOwnSolutionNamespace($nodeType, $namespace),
        };

        if (! $allowed) {
            throw StateNamespaceViolationException::forWrite($nodeType, $key);
        }
    }

    private function isOwnSolutionNamespace(string $nodeType, string $namespace): bool
    {
        $owner = $this->namespaces->ownerOf($namespace);

        return null !== $owner && $owner === $this->nodes->ownerOf($nodeType);
    }
}
