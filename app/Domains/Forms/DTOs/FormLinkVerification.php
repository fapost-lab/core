<?php

declare(strict_types=1);

namespace App\Domains\Forms\DTOs;

use App\Domains\Forms\Enums\FormLinkCheck;

/**
 * The result of verifying a form link token. The claims are present only when the token is valid.
 */
final readonly class FormLinkVerification
{
    private function __construct(
        public FormLinkCheck $check,
        public ?FormLinkClaims $claims,
    ) {
    }

    public static function valid(FormLinkClaims $claims): self
    {
        return new self(FormLinkCheck::Valid, $claims);
    }

    public static function refused(FormLinkCheck $check): self
    {
        return new self($check, null);
    }

    public function isValid(): bool
    {
        return FormLinkCheck::Valid === $this->check && null !== $this->claims;
    }
}
