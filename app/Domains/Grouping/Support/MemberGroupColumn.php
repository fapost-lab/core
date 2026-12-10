<?php

declare(strict_types=1);

namespace App\Domains\Grouping\Support;

use App\Domains\Grouping\Models\ContentGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A member's `content_group_id` column as a list of members reads it: the group's name beside each row, a filter by
 * group and rows gathered under their groups. Every member list (flows, templates, forms) reads it the same way, so a
 * group that is gone (the column has no foreign key) is "no group" everywhere at once.
 *
 * It takes the member's column by name and never imports the member: Grouping knows none of its members.
 */
final readonly class MemberGroupColumn
{
    /** The alias the list query selects the group's name under, and sorts by. */
    public const string NAME_ALIAS = 'group_name';

    /**
     * @param  string  $column  the member's qualified column, such as `forms.content_group_id`; it is written into raw
     *                          SQL, so only a `table.column` name is accepted
     *
     * @throws InvalidArgumentException when the column is not a qualified `table.column` name
     */
    public function __construct(
        private string $column,
    ) {
        if (1 !== preg_match('/^[a-z_][a-z0-9_]*\.[a-z_][a-z0-9_]*$/', $column)) {
            throw new InvalidArgumentException(sprintf("'%s' is not a qualified column name.", $column));
        }
    }

    /**
     * The subquery that selects the name of the member's group, for `addSelect([NAME_ALIAS => …])`; null when the
     * member has no group or its group is gone.
     *
     * @return Builder<ContentGroup>
     */
    public function nameQuery(): Builder
    {
        return ContentGroup::query()
            ->select('name')
            ->whereColumn('content_groups.id', $this->column);
    }

    /**
     * Keeps the members of one group. Anything that is not a group id is no filter at all.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     *
     * @return bool whether the filter was applied
     */
    public function filter(Builder $query, string $groupId): bool
    {
        if (! Str::isUuid($groupId)) {
            return false;
        }

        $query->where($this->column, $groupId);

        return true;
    }

    /**
     * Gathers the members of a group next to each other, groups by name, members without a group (or whose group is
     * gone) last. The list's own sort orders the members inside a group. The query must select {@see NAME_ALIAS}.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    public function orderByGroup(Builder $query): void
    {
        // An explicit CASE: where NULLs sort differs between Postgres and SQLite.
        $exists = "EXISTS (SELECT 1 FROM content_groups WHERE content_groups.id = {$this->column})";

        $query->orderByRaw("CASE WHEN {$exists} THEN 0 ELSE 1 END")
            ->orderBy(self::NAME_ALIAS)
            ->orderByRaw("CASE WHEN {$exists} THEN {$this->column} END");
    }
}
