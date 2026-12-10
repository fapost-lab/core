<?php

declare(strict_types=1);

namespace App\Http\Requests\Console;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The rule of the optional `content_group_id` field, shared by every request that files a flow, a template or a form in
 * a group, so all of them accept the same groups.
 *
 * Only a group of the current assistant: the column has no foreign key to hold a record to that.
 */
final class ContentGroupRules
{
    /**
     * @return list<mixed>
     */
    public static function groupId(TenantContextInterface $tenants, CurrentAssistantInterface $assistant): array
    {
        return [
            'nullable',
            'string',
            'uuid',
            Rule::exists('content_groups', 'id')
                ->where('tenant_id', $tenants->get()->getId())
                ->where('assistant_id', (string) $assistant->get()->getKey()),
        ];
    }

    /**
     * The group a request validated with {@see self::groupId()}: null for "no group".
     */
    public static function validatedGroupId(FormRequest $request): ?string
    {
        $groupId = $request->validated('content_group_id');

        return is_string($groupId) ? $groupId : null;
    }
}
