<?php

declare(strict_types=1);

namespace App\Http\Requests\Console;

use App\Domains\Grouping\Models\ContentGroup;
use App\Domains\Grouping\Services\ContentGroupService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The fields of a content group, for creating one (no `record` in the route, the inline form of a flow included) and for
 * changing one.
 */
final class ContentGroupRequest extends FormRequest
{
    /**
     * Changing needs `update` on the group in the route (a group of another assistant is a 404), creating needs `create`.
     */
    public function authorize(ContentGroupService $groups): bool
    {
        $user = $this->user();

        if (null === $user) {
            return false;
        }

        if (null === $this->route('record')) {
            return $user->can('create', ContentGroup::class);
        }

        return $user->can('update', $groups->findForAssistant((string) $this->route('record')));
    }

    /**
     * Names are not unique: the table has no unique index on them.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
        ];
    }
}
