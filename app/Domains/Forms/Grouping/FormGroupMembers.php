<?php

declare(strict_types=1);

namespace App\Domains\Forms\Grouping;

use App\Domains\Forms\Models\Form;
use App\Domains\Grouping\Contracts\GroupMembersInterface;

/**
 * Forms' answer to "what does this group hold": the forms filed in it.
 *
 * One `GROUP BY` for the whole page of groups. A form's `content_group_id` has no foreign key, so a group that no
 * longer exists is simply never asked about.
 */
final readonly class FormGroupMembers implements GroupMembersInterface
{
    public const string FORMS = 'forms';

    public function kinds(): array
    {
        return [self::FORMS];
    }

    public function countByGroup(string $tenantId, array $groupIds): array
    {
        if ([] === $groupIds) {
            return [];
        }

        $rows = Form::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('content_group_id', $groupIds)
            ->groupBy('content_group_id')
            ->selectRaw('content_group_id, COUNT(*) as members')
            ->toBase()
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) $row->content_group_id][self::FORMS] = (int) $row->members;
        }

        return $counts;
    }
}
