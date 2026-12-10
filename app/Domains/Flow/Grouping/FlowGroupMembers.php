<?php

declare(strict_types=1);

namespace App\Domains\Flow\Grouping;

use App\Domains\Flow\Enums\FlowKind;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Grouping\Contracts\GroupMembersInterface;

/**
 * Flow's answer to "what does this group hold": the drafts filed in it, split into flows and templates.
 *
 * One `GROUP BY` for the whole page of groups. A draft's `content_group_id` has no foreign key, so a group that no
 * longer exists is simply never asked about.
 */
final readonly class FlowGroupMembers implements GroupMembersInterface
{
    public const string FLOWS = 'flows';

    public const string TEMPLATES = 'templates';

    public function kinds(): array
    {
        return [self::FLOWS, self::TEMPLATES];
    }

    public function countByGroup(string $tenantId, array $groupIds): array
    {
        if ([] === $groupIds) {
            return [];
        }

        $rows = FlowDraft::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('content_group_id', $groupIds)
            ->groupBy('content_group_id', 'kind')
            ->selectRaw('content_group_id, kind, COUNT(*) as members')
            ->toBase()
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $kind = FlowKind::tryFrom((string) $row->kind) ?? FlowKind::Flow;

            $counts[(string) $row->content_group_id][FlowKind::Template === $kind ? self::TEMPLATES : self::FLOWS] = (int) $row->members;
        }

        return $counts;
    }
}
