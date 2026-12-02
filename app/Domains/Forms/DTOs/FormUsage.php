<?php

declare(strict_types=1);

namespace App\Domains\Forms\DTOs;

/**
 * How many flows and live sessions use a form: flows whose draft or active published version has a node sending it,
 * and sessions still going that sent it and wait for its answers.
 */
final readonly class FormUsage
{
    public function __construct(
        public int $flows = 0,
        public int $sessions = 0,
    ) {
    }

    public function isUsed(): bool
    {
        return $this->flows > 0 || $this->sessions > 0;
    }
}
