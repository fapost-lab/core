<?php

declare(strict_types=1);

namespace App\Domains\Forms\DTOs;

/**
 * What a form link is bound to: the tenant, the flow session that sent the form, the node that sent it and the form
 * version the session snapshotted. The ids are plain strings: Forms does not depend on the flow runtime.
 */
final readonly class FormLinkBinding
{
    public function __construct(
        public string $tenantId,
        public string $sessionId,
        public string $nodeId,
        public int $formVersion,
    ) {
    }

    public function equals(self $other): bool
    {
        return hash_equals($this->tenantId, $other->tenantId)
            && hash_equals($this->sessionId, $other->sessionId)
            && hash_equals($this->nodeId, $other->nodeId)
            && $this->formVersion === $other->formVersion;
    }
}
