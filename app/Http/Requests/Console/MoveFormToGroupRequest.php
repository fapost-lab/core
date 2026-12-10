<?php

declare(strict_types=1);

namespace App\Http\Requests\Console;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Forms\Services\FormAuthoringService;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Filing a form in a group, or taking it out of one, from the list. Needs `update` on the form in the route (a form of
 * another assistant is a 404).
 */
final class MoveFormToGroupRequest extends FormRequest
{
    public function authorize(FormAuthoringService $forms): bool
    {
        $user = $this->user();

        if (null === $user) {
            return false;
        }

        return $user->can('update', $forms->findForAssistant((string) $this->route('record')));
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
