<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Grouping;

use App\Domains\Grouping\Contracts\GroupMembersInterface;
use App\Domains\Grouping\Services\GroupMembers;
use LogicException;
use PHPUnit\Framework\TestCase;

final class GroupMembersTest extends TestCase
{
    public function test_the_answers_of_every_source_are_added_up_per_group(): void
    {
        $registry = new GroupMembers([
            $this->source(['flows', 'templates'], ['g1' => ['flows' => 2, 'templates' => 1], 'g2' => ['flows' => 1]]),
            $this->source(['forms'], ['g1' => ['forms' => 4]]),
        ]);

        $counts = $registry->countFor('t', ['g1', 'g2', 'g3']);

        $this->assertSame(['g1', 'g2', 'g3'], array_keys($counts));
        $this->assertSame(7, $counts['g1']->total());
        $this->assertSame(2, $counts['g1']->of('flows'));
        $this->assertSame(1, $counts['g1']->of('templates'));
        $this->assertSame(4, $counts['g1']->of('forms'));
        $this->assertSame(1, $counts['g2']->total());
        $this->assertSame(0, $counts['g2']->of('forms'));
    }

    public function test_a_group_nobody_files_anything_in_is_empty(): void
    {
        $counts = (new GroupMembers([$this->source(['flows'], ['other' => ['flows' => 3]])]))->countFor('t', ['g1']);

        $this->assertTrue($counts['g1']->isEmpty());
        $this->assertSame(0, $counts['g1']->total());
    }

    public function test_zero_counts_and_groups_that_were_not_asked_about_are_ignored(): void
    {
        $counts = (new GroupMembers([$this->source(['flows'], ['g1' => ['flows' => 0], 'stray' => ['flows' => 5]])]))->countFor('t', ['g1']);

        $this->assertSame(['g1'], array_keys($counts));
        $this->assertTrue($counts['g1']->isEmpty());
    }

    public function test_an_empty_list_of_groups_asks_nobody(): void
    {
        $source = new class () implements GroupMembersInterface {
            public int $asked = 0;

            public function kinds(): array
            {
                return ['flows'];
            }

            public function countByGroup(string $tenantId, array $groupIds): array
            {
                ++$this->asked;

                return [];
            }
        };

        $this->assertSame([], (new GroupMembers([$source]))->countFor('t', []));
        $this->assertSame(0, $source->asked);
    }

    public function test_a_kind_claimed_by_two_sources_stops_the_question_and_names_both(): void
    {
        $first  = $this->source(['flows', 'templates'], []);
        $second = $this->otherSource(['forms', 'flows'], []);

        try {
            (new GroupMembers([$first, $second]))->countFor('t', ['g1']);
            $this->fail('A kind claimed twice must not be counted.');
        } catch (LogicException $e) {
            $this->assertStringContainsString("'flows'", $e->getMessage());
            $this->assertStringContainsString($first::class, $e->getMessage());
            $this->assertStringContainsString($second::class, $e->getMessage());
        }
    }

    public function test_a_count_under_a_kind_the_source_did_not_declare_stops_the_question(): void
    {
        $registry = new GroupMembers([
            $this->source(['flows'], []),
            $this->otherSource(['forms'], ['g1' => ['forms' => 1, 'flows' => 2]]),
        ]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("counted kind 'flows', which it does not declare");

        $registry->countFor('t', ['g1']);
    }

    /**
     * @param  list<string>  $kinds
     * @param  array<string, array<string, int>>  $answer
     */
    private function source(array $kinds, array $answer): GroupMembersInterface
    {
        return new readonly class ($kinds, $answer) implements GroupMembersInterface {
            /**
             * @param  list<string>  $kinds
             * @param  array<string, array<string, int>>  $answer
             */
            public function __construct(private array $kinds, private array $answer)
            {
            }

            public function kinds(): array
            {
                return $this->kinds;
            }

            public function countByGroup(string $tenantId, array $groupIds): array
            {
                return $this->answer;
            }
        };
    }

    /**
     * A source of a class of its own, for the cases where two sources must be told apart by class.
     *
     * @param  list<string>  $kinds
     * @param  array<string, array<string, int>>  $answer
     */
    private function otherSource(array $kinds, array $answer): GroupMembersInterface
    {
        return new readonly class ($kinds, $answer) implements GroupMembersInterface {
            /**
             * @param  list<string>  $kinds
             * @param  array<string, array<string, int>>  $answer
             */
            public function __construct(private array $kinds, private array $answer)
            {
            }

            public function kinds(): array
            {
                return $this->kinds;
            }

            public function countByGroup(string $tenantId, array $groupIds): array
            {
                return $this->answer;
            }
        };
    }
}
