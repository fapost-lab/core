<?php

declare(strict_types=1);

namespace App\Domains\Forms\DTOs;

use App\Domains\Forms\Enums\FormLinkAudience;
use Carbon\CarbonImmutable;

/**
 * What a verified form link token says: its own id (the single-use key), its binding, its audience and when it
 * expires.
 */
final readonly class FormLinkClaims
{
    public function __construct(
        public string $tokenId,
        public FormLinkBinding $binding,
        public FormLinkAudience $audience,
        public CarbonImmutable $expiresAt,
    ) {
    }
}
