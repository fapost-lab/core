<?php

declare(strict_types=1);

namespace App\Http\Requests\Console;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Flow\Enums\FlowKind;
use App\Domains\Flow\Services\FlowDraftService;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Filing a flow template in a group, or taking it out of one, from the list. Needs `update` on the template in the
 * route (a template of another assistant is a 404).
 */
final class MoveFlowTemplateToGroupRequest extends FormRequest
{
    public function authorize(FlowDraftService $drafts): bool
    {
        $user = $this->user();

        if (null === $user) {
            return false;
        }

        return $user->can('update', $drafts->findForAssistant((string) $this->route('record'), FlowKind::Template));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(TenantContextInterface $tenants, CurrentAssistantInterface $assistant): array
    {
        return ['content_group_id' => ContentGroupRules::groupId($tenants, $assistant)];
    }

    public function groupId(): ?string
    {
        $groupId = $this->validated('content_group_id');

        return is_string($groupId) ? $groupId : null;
    }
}
