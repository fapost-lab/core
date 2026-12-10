<?php

declare(strict_types=1);

namespace App\Http\Requests\Console;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The fields of a new flow template: a name, an optional group and an optional description. A template has no
 * visibility or logging of its own; the graph belongs to the builder.
 */
final class FlowTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', FlowDraft::class) ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(TenantContextInterface $tenants, CurrentAssistantInterface $assistant): array
    {
        return [
            'name'             => ['required', 'string', 'max:255'],
            'content_group_id' => ContentGroupRules::groupId($tenants, $assistant),
            'description'      => ['nullable', 'string', 'max:65535'],
        ];
    }

    /**
     * @return array{name: string, content_group_id: string|null, description: string|null}
     */
    public function fields(): array
    {
        /** @var array{name: string, content_group_id?: string|null, description?: string|null} $data */
        $data = $this->validated();

        return [
            'name'             => $data['name'],
            'content_group_id' => $data['content_group_id'] ?? null,
            'description'      => $data['description'] ?? null,
        ];
    }
}
