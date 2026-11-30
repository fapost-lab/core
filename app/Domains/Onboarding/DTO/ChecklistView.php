<?php

declare(strict_types=1);

namespace App\Domains\Onboarding\DTO;

/**
 * The onboarding checklist as one user sees it: every registered step in the wizard's order. An `accepted` step is an
 * optional one the tenant accepted with "Accept all": still open by its data, but no longer left to do.
 */
final readonly class ChecklistView
{
    /**
     * @param  list<array{key: string, required: bool, complete: bool, accepted: bool, url: string}>  $items
     */
    public function __construct(public array $items)
    {
    }

    /**
     * How many steps are still left to do: open and not accepted.
     */
    public function remaining(): int
    {
        return count(array_filter($this->items, static fn (array $item): bool => ! $item['complete'] && ! $item['accepted']));
    }
}
