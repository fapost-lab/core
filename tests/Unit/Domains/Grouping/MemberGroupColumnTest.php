<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Grouping;

use App\Domains\Grouping\Support\MemberGroupColumn;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MemberGroupColumnTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function unsafeColumns(): array
    {
        return [
            'unqualified' => ['content_group_id'],
            'injected'    => ['forms.content_group_id) OR (1=1'],
            'quoted'      => ['"forms"."content_group_id"'],
            'three-part'  => ['public.forms.content_group_id'],
        ];
    }
    public function test_a_qualified_column_is_accepted(): void
    {
        $this->expectNotToPerformAssertions();

        new MemberGroupColumn('flow_drafts.content_group_id');
    }

    /**
     * The column is written into raw SQL, so anything but a plain `table.column` name is refused.
     */
    #[DataProvider('unsafeColumns')]
    public function test_anything_but_a_qualified_column_is_refused(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MemberGroupColumn($column);
    }
}
