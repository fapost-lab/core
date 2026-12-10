<?php

declare(strict_types=1);

namespace App\Http\Requests\Console;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Forms\Models\Form;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A new form, named from the console's list; its fields are made in the builder's schema editor it opens into.
 */
final class StoreFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Form::class) ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(TenantContextInterface $tenants, CurrentAssistantInterface $assistant): array
    {
        // The table has no unique index on the name, so two forms may share one, as segments may.
        return [
            'name'             => ['required', 'string', 'max:255'],
            'content_group_id' => ContentGroupRules::groupId($tenants, $assistant),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['name' => mb_strtolower((string) __('forms.fields.name'))];
    }

    public function formName(): string
    {
        return mb_trim((string) $this->validated('name'));
    }

    public function groupId(): ?string
    {
        $groupId = $this->validated('content_group_id');

        return is_string($groupId) ? $groupId : null;
    }
}
