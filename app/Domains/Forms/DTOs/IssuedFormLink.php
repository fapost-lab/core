<?php

declare(strict_types=1);

namespace App\Domains\Forms\DTOs;

use Carbon\CarbonImmutable;

/**
 * A freshly issued form link token and the moment it expires, so a caller that needs the expiry (a timeout sweep)
 * does not have to read it back out of the token.
 */
final readonly class IssuedFormLink
{
    public function __construct(
        public string $token,
        public CarbonImmutable $expiresAt,
    ) {
    }
}
